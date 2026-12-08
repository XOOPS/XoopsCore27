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

    /** @return array<string, bool|string>|null */
    public static function forModule(XoopsModule $module, bool $refresh = false): ?array
    {
        $dirname = (string) $module->getVar('dirname', 'n');
        $repository = self::REPOSITORIES[$dirname] ?? null;
        if (null === $repository) {
            return null;
        }

        $installed = self::normalizeVersion((string) $module->getVar('version', 'n'));
        $local = self::normalizeVersion((string) $module->getInfo('version'));
        if (null !== $installed && $installed === $local && !str_contains($installed, '-')) {
            $installed = self::normalizeVersion($local . '-' . $module->getInfo('module_status')) ?? $installed;
        }

        $cacheKey = 'system_module_releases_' . hash('sha256', $repository);
        $releases = self::readCache($cacheKey);
        $refreshFailed = false;
        if ($refresh) {
            $current = self::fetchReleases($repository);
            if (null !== $current) {
                $releases = $current;
                self::writeCache($cacheKey, $releases);
            } else {
                $refreshFailed = true;
            }
        }
        if (null === $releases) {
            return ['state' => $refreshFailed ? 'unavailable' : 'unchecked'];
        }

        $allowPrerelease = null !== $installed && str_contains($installed, '-');
        $bestTag = '';
        $bestVersion = '0.0.0';
        $bestPrerelease = false;
        foreach ($releases as $release) {
            if (!is_array($release) || !is_string($release['tag'] ?? null)
                || !is_bool($release['prerelease'] ?? null) || (!$allowPrerelease && $release['prerelease'])) {
                continue;
            }
            $normalized = self::normalizeVersion($release['tag']);
            if (null !== $normalized && ('' === $bestTag || version_compare($normalized, $bestVersion, '>'))) {
                $bestTag = $release['tag'];
                $bestVersion = $normalized;
                $bestPrerelease = $release['prerelease'];
            }
        }

        if ('' === $bestTag) {
            return ['state' => 'no_release', 'stale' => $refreshFailed];
        }

        return [
            'state' => 'release',
            'tag' => $bestTag,
            'url' => 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode($bestTag),
            'prerelease' => $bestPrerelease,
            'newer' => null !== $installed && version_compare($bestVersion, $installed, '>'),
            'stale' => $refreshFailed,
        ];
    }

    private static function normalizeVersion(string $version): ?string
    {
        if (!preg_match(
            '/^v?(\d{1,6})\.(\d{1,6})(?:\.(\d{1,6}))?(?:[._-]*(alpha|beta|rc|final|stable)[._-]*(\d{0,6}))?$/iD',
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

    /** @return array<int, mixed>|null */
    private static function readCache(string $key): ?array
    {
        try {
            $cached = self::releaseCache()?->read($key);
        } catch (\Throwable $error) {
            return null;
        }

        $releases = is_string($cached) ? json_decode($cached, true) : null;

        return is_array($releases) && array_is_list($releases) ? $releases : null;
    }

    /** @param array<int, array{tag: string, prerelease: bool}> $releases */
    private static function writeCache(string $key, array $releases): void
    {
        try {
            $written = self::releaseCache()?->write($key, json_encode($releases, JSON_THROW_ON_ERROR), self::CACHE_TTL);
        } catch (\Throwable $error) {
            $written = false;
        }
        if (!$written) {
            XoopsLogger::getInstance()->log('warning', 'Could not cache the module release check.');
        }
    }

    private static function releaseCache(): ?XoopsCacheFile
    {
        XoopsLoad::load('XoopsCache');
        require_once XOOPS_ROOT_PATH . '/class/cache/file.php';

        // NewBB's legacy admin cleanup clears the shared xoops_cache directory.
        $cache = new XoopsCacheFile();

        return $cache->init([
            'path' => XOOPS_VAR_PATH . '/caches/module_releases',
            'prefix' => 'xoops_' . substr(md5(XOOPS_URL), 0, 8) . '_',
            'lock' => true,
        ]) ? $cache : null;
    }

    /** @return array<int, array{tag: string, prerelease: bool}>|null */
    private static function fetchReleases(string $repository): ?array
    {
        if (!extension_loaded('curl')) {
            return null;
        }
        // The repository comes from the fixed catalog. The client never follows redirects.
        $request = curl_init('https://api.github.com/repos/' . $repository . '/releases?per_page=30');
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
        ]) || false === curl_exec($request) || 200 !== curl_getinfo($request, CURLINFO_RESPONSE_CODE)) {
            return null;
        }

        $response = json_decode($body, true);
        if (!is_array($response) || !array_is_list($response)) {
            return null;
        }

        $releases = [];
        foreach ($response as $release) {
            if (is_array($release) && false === ($release['draft'] ?? null)
                && is_string($release['tag_name'] ?? null) && is_bool($release['prerelease'] ?? null)
                && null !== self::normalizeVersion($release['tag_name'])) {
                $releases[] = ['tag' => $release['tag_name'], 'prerelease' => $release['prerelease']];
            }
        }

        return $releases;
    }
}
