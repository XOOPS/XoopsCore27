<?php
/**
 * Fetch and cache published GitHub module releases.
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @category  System
 * @package   system
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 */

declare(strict_types=1);

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

/**
 * GitHub release checks for modules with a registered source repository.
 */
final class SystemModuleReleases
{
    private const REPOSITORIES = [
        'newbb' => 'XoopsModules25x/newbb',
        'xwhoops' => 'XoopsModules27x/xwhoops',
    ];

    private const CACHE_TTL = 86400;

    /**
     * Get a module's last release check or check its registered GitHub repository.
     *
     * @param XoopsModule $module Installed module and its local release metadata.
     * @param bool $refresh Whether to request a new snapshot.
     * @param callable|null $request Optional transport returning a status and response body.
     * @return array<string, bool|string>|null Display data, or null for an unlisted module.
     * @throws \Throwable If loading the installed module metadata fails.
     */
    public static function forModule(XoopsModule $module, bool $refresh = false, ?callable $request = null): ?array
    {
        $repository = self::REPOSITORIES[(string) $module->getVar('dirname', 'n')] ?? null;
        if (null === $repository) {
            return null;
        }

        $installed = self::normalizeVersion((string) $module->getVar('version', 'n'));
        $manifestVersion = $module->getInfo('version');
        $local = is_scalar($manifestVersion) ? self::normalizeVersion((string) $manifestVersion) : null;
        $status = $module->getInfo('module_status');
        if (is_string($status) && null !== $installed && $installed === $local && !str_contains($installed, '-')) {
            $installed = self::normalizeVersion($local . '-' . $status) ?? $installed;
        }

        $directory = XOOPS_VAR_PATH . '/caches/module_releases';
        $cachePath = $directory . '/' . hash('sha256', XOOPS_URL . '|' . $repository) . '.json';
        $snapshot = $refresh
            ? self::refresh($cachePath, $repository, $request ?? static fn (string $url): ?array => self::request($url))
            : self::readSnapshot($cachePath);
        if (null === $snapshot) {
            return ['state' => 'unchecked'];
        }
        if (!isset($snapshot['releases'])) {
            return ['state' => 'unavailable'];
        }

        $allowPrerelease = null !== $installed && str_contains($installed, '-');
        $tag = $snapshot['releases'][$allowPrerelease ? 'latest' : 'stable'] ?? '';
        $version = is_string($tag) ? self::normalizeVersion($tag) : null;
        $stale = true === ($snapshot['stale'] ?? false);
        if (null === $version) {
            return ['state' => 'no_release', 'stale' => $stale];
        }

        return [
            'state' => 'release',
            'tag' => $tag,
            'url' => 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode($tag),
            'prerelease' => str_contains($version, '-'),
            'newer' => null !== $installed && version_compare($version, $installed, '>'),
            'stale' => $stale,
        ];
    }

    private static function normalizeVersion(string $version): ?string
    {
        if (!preg_match(
            '/^v?(\d{1,6})\.(\d{1,6})(?:\.(\d{1,6}))?(?:[._ -]*(alpha|beta|rc|final|stable)[._ -]*(\d{0,6}))?$/iD',
            trim($version),
            $parts,
        )) {
            return null;
        }

        $base = sprintf('%d.%d.%d', $parts[1], $parts[2], $parts[3] ?? 0);
        $status = strtolower($parts[4] ?? '');
        if (in_array($status, ['alpha', 'beta', 'rc'], true)) {
            return $base . '-' . $status . (int) ($parts[5] ?? 0);
        }

        return $base;
    }

    /**
     * Serialize refreshes per repository while normal page loads read the last complete snapshot.
     *
     * @return array<string, mixed>|null
     */
    private static function refresh(string $path, string $repository, callable $request): ?array
    {
        // NewBB's legacy admin cleanup clears the shared xoops_cache directory.
        $directory = dirname($path);
        if (!is_dir($directory) && !self::fileOperation(static fn (): bool => mkdir($directory, 0700)) && !is_dir($directory)) {
            self::warnCacheFailure();

            return ['expires' => time()];
        }

        // Keep the lock file in place so all concurrent requests lock the same file.
        $lock = self::fileOperation(static fn () => fopen($path . '.lock', 'c'));
        if (false === $lock) {
            self::warnCacheFailure();

            return self::failedSnapshot($path);
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return self::readSnapshot($path);
            }

            try {
                $releases = self::fetchReleases($repository, $request);
            } catch (\Throwable $error) {
                $releases = null;
            }
            $snapshot = null === $releases
                ? self::failedSnapshot($path)
                : ['expires' => time() + self::CACHE_TTL, 'releases' => $releases];
            if (!self::writeSnapshot($path, $snapshot)) {
                self::warnCacheFailure();
            }

            return $snapshot;
        } finally {
            fclose($lock);
        }
    }

    /** @return array<string, mixed> */
    private static function failedSnapshot(string $path): array
    {
        $snapshot = self::readSnapshot($path, true) ?? ['expires' => time() + 300];
        $snapshot['stale'] = true;

        return $snapshot;
    }

    /** @return array<string, mixed>|null */
    private static function readSnapshot(string $path, bool $includeExpired = false): ?array
    {
        $body = is_file($path) ? self::fileOperation(static fn (): string|false => file_get_contents($path)) : false;
        $snapshot = is_string($body) ? json_decode($body, true) : null;
        $expires = $snapshot['expires'] ?? null;

        if (!is_int($expires)) {
            return null;
        }
        if ($expires > time() || (isset($snapshot['releases']) && ($includeExpired || ($snapshot['stale'] ?? false) === true))) {
            return $snapshot;
        }

        return null;
    }

    /** @param array<string, mixed> $snapshot */
    private static function writeSnapshot(string $path, array $snapshot): bool
    {
        $body = json_encode($snapshot);
        if (false === $body) {
            return false;
        }

        $temp = self::fileOperation(static fn (): string|false => tempnam(dirname($path), 'xor'));
        if (false === $temp) {
            return false;
        }
        try {
            return realpath(dirname($temp)) === realpath(dirname($path))
                && strlen($body) === self::fileOperation(static fn (): int|false => file_put_contents($temp, $body))
                && self::fileOperation(static fn (): bool => rename($temp, $path));
        } finally {
            if (is_file($temp) && !self::fileOperation(static fn (): bool => unlink($temp))) {
                self::warnCacheFailure();
            }
        }
    }

    /**
     * Return native filesystem failure values without exposing path warnings in admin views.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function fileOperation(callable $operation): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function warnCacheFailure(): void
    {
        trigger_error('Could not cache the module release check.', E_USER_WARNING);
    }

    /** @return array{latest: string, stable: string}|null */
    private static function fetchReleases(string $repository, callable $request): ?array
    {
        $base = 'https://api.github.com/repos/' . $repository . '/releases';
        $response = $request($base . '?per_page=30');
        $entries = 200 === ($response['status'] ?? null) ? json_decode($response['body']) : null;
        if (!is_array($entries)) {
            return null;
        }

        $releases = self::selectReleases($entries);
        if ('' === $releases['stable']) {
            // An active prerelease series can push the last stable release off page one.
            $response = $request($base . '/latest');
            if (404 === ($response['status'] ?? null)) {
                return $releases;
            }
            $stable = 200 === ($response['status'] ?? null) ? json_decode($response['body']) : null;
            if (!($stable instanceof \stdClass)) {
                return null;
            }
            $entries[] = $stable;
            $releases = self::selectReleases($entries);
        }

        return $releases;
    }

    /**
     * Select by publication time. A version comparison is only used for the update indicator.
     *
     * @param array<int, mixed> $entries GitHub release objects.
     * @return array{latest: string, stable: string}
     */
    private static function selectReleases(array $entries): array
    {
        $latest = $stable = '';
        $latestDate = $stableDate = '';
        foreach ($entries as $release) {
            if (!($release instanceof \stdClass) || false !== ($release->draft ?? null)
                || !is_string($release->tag_name ?? null) || !is_bool($release->prerelease ?? null)
                || !is_string($release->published_at ?? null)
                || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $release->published_at)) {
                continue;
            }
            $version = self::normalizeVersion($release->tag_name);
            // An unlabelled GitHub prerelease cannot be compared safely with the stable version.
            if (null === $version || $release->prerelease !== str_contains($version, '-')) {
                continue;
            }
            if ($release->published_at > $latestDate) {
                $latestDate = $release->published_at;
                $latest = $release->tag_name;
            }
            if (!$release->prerelease && $release->published_at > $stableDate) {
                $stableDate = $release->published_at;
                $stable = $release->tag_name;
            }
        }

        return ['latest' => $latest, 'stable' => $stable];
    }

    /** @return array{status: int, body: string}|null */
    private static function request(string $url): ?array
    {
        if (!extension_loaded('curl')) {
            return null;
        }
        // The URL uses the fixed catalog and the client never follows redirects.
        $request = curl_init($url);
        if (false === $request) {
            return null;
        }
        $body = '';
        if (!curl_setopt_array($request, [
            CURLOPT_USERAGENT => 'XOOPS-Module-Releases/1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]) || false === curl_exec($request)) {
            return null;
        }

        return ['status' => (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE), 'body' => $body];
    }
}
