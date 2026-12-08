<?php
/**
 * Composer release checks for the control panel
 *
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 */

use Composer\Semver\VersionParser;

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

final class ComposerUpdates
{
    private const CACHE_KEY = 'system_composer_updates';
    private const METADATA_URL = 'https://repo.packagist.org/p2/';

    /**
     * @param list<array{name: string, version: string}> $packages
     * @return array{complete: bool, updates: array<string, string>}|null
     */
    public static function cached(array $packages): ?array
    {
        // A missing or damaged entry should leave the panel ready for another check.
        $entry = @XoopsCache::read(self::CACHE_KEY);
        if (!is_array($entry) || ($entry['installed'] ?? null) !== self::fingerprint($packages)
            || !in_array($entry['complete'] ?? null, ['0', '1'], true) || !is_array($entry['updates'] ?? null)) {
            return null;
        }

        return ['complete' => '1' === $entry['complete'], 'updates' => $entry['updates']];
    }

    /**
     * Runs only in the release-check request. Cache successful checks for a day
     * and incomplete checks for an hour so an outage does not cause repeated requests.
     *
     * @param list<array{name: string, version: string}> $packages
     * @param callable(string): (string|false)|null $fetch
     * @return array{complete: bool, updates: array<string, string>}
     */
    public static function refresh(array $packages, ?callable $fetch = null): array
    {
        $cached = self::cached($packages);
        if (null !== $cached) {
            return $cached;
        }

        $fetch ??= self::fetch(...);
        $parser = new VersionParser();
        $deadline = microtime(true) + 12;
        $result = ['complete' => [] !== $packages, 'updates' => []];
        foreach ($packages as ['name' => $name, 'version' => $version]) {
            if (microtime(true) >= $deadline) {
                $result['complete'] = false;
                break;
            }
            if (!preg_match('#\A[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*\z#', $name)) {
                $result['complete'] = false;
                continue;
            }
            $releases = self::releases($name, $fetch);
            if (null === $releases) {
                $result['complete'] = false;
                continue;
            }
            $latest = self::latestOnLine($parser, $version, $releases);
            if (null !== $latest) {
                $result['updates'][$name] = $latest;
            }
        }

        @XoopsCache::write(self::CACHE_KEY, [
            'installed' => self::fingerprint($packages),
            // The file cache reads scalar array values back as strings.
            'complete' => $result['complete'] ? '1' : '0',
            'updates' => $result['updates'],
        ], $result['complete'] ? 86400 : 3600);

        return $result;
    }

    private static function fingerprint(array $packages): string
    {
        $versions = array_column($packages, 'version', 'name');
        ksort($versions);

        return hash('sha256', serialize($versions));
    }

    private static function releases(string $name, callable $fetch): ?array
    {
        try {
            $body = $fetch(self::METADATA_URL . $name . '.json');
            $data = is_string($body) ? json_decode($body, true, 64, JSON_THROW_ON_ERROR) : null;
            $releases = $data['packages'][$name] ?? null;
            if (!is_array($releases) || !array_is_list($releases)) {
                return null;
            }
            foreach ($releases as $release) {
                if (!is_string($release['version'] ?? null) || '' === $release['version']) {
                    return null;
                }
            }

            return $releases;
        } catch (\Exception $e) {
            return null;
        }
    }

    private static function latestOnLine(VersionParser $parser, string $installed, array $releases): ?string
    {
        try {
            $current = $parser->normalize($installed);
        } catch (\UnexpectedValueException $e) {
            return null;
        }
        if (!preg_match('/\A(\d+)\.(\d+)\./', $current, $parts)) {
            return null;
        }

        // Before 1.0, a new minor release can break callers.
        $line = '0' === $parts[1] ? '0.' . $parts[2] . '.' : $parts[1] . '.';
        $latest = null;
        foreach ($releases as $release) {
            $version = $release['version'] ?? null;
            if (!is_string($version) || strlen($version) > 64
                || !preg_match('/\Av?\d{1,5}(?:\.\d+){0,3}(?:\+[0-9a-z.-]+)?\z/i', $version)) {
                continue;
            }
            $normalized = $parser->normalize($version);
            if (str_starts_with($normalized, $line) && version_compare($normalized, $current, '>')) {
                $current = $normalized;
                $latest = $version;
            }
        }

        return $latest;
    }

    private static function fetch(string $url): string|false
    {
        XoopsLoad::load('xoopshttpget');
        $http = new XoopsHttpGet($url);
        $http->setTimeouts(1, 2);

        return @$http->fetch();
    }
}
