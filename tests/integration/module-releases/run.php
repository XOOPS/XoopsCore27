<?php
/**
 * Module release comparison and cache isolation checks.
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @category  Tests
 * @package   class
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 */

declare(strict_types=1);

define('XOOPS_ROOT_PATH', dirname(__DIR__, 3) . '/htdocs');
define('XOOPS_PATH', XOOPS_ROOT_PATH . '/xoops_lib');
define('XOOPS_TRUST_PATH', XOOPS_PATH);
define('XOOPS_URL', 'http://localhost');

$fixture = sys_get_temp_dir() . '/xoops-module-releases-' . bin2hex(random_bytes(8));
define('XOOPS_VAR_PATH', $fixture);
if (!mkdir($fixture . '/caches/xoops_cache', 0700, true)) {
    throw new RuntimeException('Could not create the cache fixture.');
}

try {
    require XOOPS_ROOT_PATH . '/class/xoopsload.php';
    require XOOPS_ROOT_PATH . '/kernel/object.php';
    require XOOPS_ROOT_PATH . '/kernel/module.php';
    require XOOPS_ROOT_PATH . '/modules/system/class/maintenance.php';
    require XOOPS_ROOT_PATH . '/modules/system/class/ModuleReleases.php';

    $module = new class extends XoopsModule {
        public function getVar($key, $format = 's')
        {
            return $this->vars[$key]['value'];
        }
    };
    $module->setVar('dirname', 'newbb');
    $module->setVar('version', '5.1.0');
    $module->setInfo('version', '5.1.0');
    $module->setInfo('module_status', 'RC-1');
    if ('unchecked' !== SystemModuleReleases::forModule($module)['state']) {
        throw new RuntimeException('An empty cache should show that the release has not been checked.');
    }

    $beta = [
        'tag_name' => '5.1.0-Beta.6', 'prerelease' => true,
        'draft' => false, 'published_at' => '2024-10-01T00:00:00Z',
    ];
    $stable = [
        'tag_name' => '5.00_FINAL', 'prerelease' => false,
        'draft' => false, 'published_at' => '2024-09-01T00:00:00Z',
    ];
    $urls = [];
    $result = SystemModuleReleases::forModule($module, true, static function (string $url) use ($beta, $stable, &$urls) {
        $urls[] = $url;

        return ['status' => 200, 'body' => json_encode(
            str_ends_with($url, '/latest') ? $stable : array_fill(0, 30, $beta),
            JSON_THROW_ON_ERROR,
        )];
    });
    if (count($urls) !== 2 || !str_ends_with($urls[1], '/latest')) {
        throw new RuntimeException('The stable release outside the first page was never requested.');
    }
    if ('5.1.0-Beta.6' !== ($result['tag'] ?? null) || true === ($result['newer'] ?? null)) {
        throw new RuntimeException('A published beta should be shown behind the locally installed RC.');
    }

    XoopsLoad::load('XoopsCache');
    // Some modules use this maintenance operation when leaving their admin pages.
    $maintenance = (new ReflectionClass(SystemMaintenance::class))->newInstanceWithoutConstructor();
    if (!XoopsCache::write('ordinary_fixture', 'cached', 60) || !$maintenance->CleanCache([3])
        || false !== XoopsCache::read('ordinary_fixture')) {
        throw new RuntimeException('The ordinary cache cleanup failed.');
    }
    if ($result !== SystemModuleReleases::forModule($module)) {
        throw new RuntimeException('The GitHub release was lost when the ordinary cache was cleared.');
    }

    $module->setInfo('module_status', 'Beta 7');
    if ($result !== SystemModuleReleases::forModule($module)) {
        throw new RuntimeException('The space-separated Beta 7 status should still use prereleases.');
    }

    $result = SystemModuleReleases::forModule($module, true, static function () use ($module, $result, $beta, $stable) {
        $calls = 0;
        $snapshot = SystemModuleReleases::forModule($module, true, static function () use (&$calls) {
            ++$calls;

            return ['status' => 503, 'body' => ''];
        });
        if (0 !== $calls || $result !== $snapshot) {
            throw new RuntimeException('An overlapping refresh interrupted the current refresh.');
        }

        return ['status' => 200, 'body' => json_encode([$stable, $beta], JSON_THROW_ON_ERROR)];
    });
    if ('5.1.0-Beta.6' !== ($result['tag'] ?? null) || ($result['stale'] ?? false)) {
        throw new RuntimeException('The active refresh did not finish normally.');
    }

    $failed = SystemModuleReleases::forModule($module, true, static fn (): array => ['status' => 503, 'body' => '']);
    if ('5.1.0-Beta.6' !== ($failed['tag'] ?? null) || true !== ($failed['stale'] ?? null)
        || $failed !== SystemModuleReleases::forModule($module)) {
        throw new RuntimeException('A failed refresh did not preserve and mark the previous published release.');
    }

    $snapshotFiles = glob($fixture . '/caches/module_releases/*.json');
    if (false === $snapshotFiles || 1 !== count($snapshotFiles)) {
        throw new RuntimeException('Expected a single release snapshot.');
    }
    $path = $snapshotFiles[0];
    $snapshot = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $snapshot['expires'] = time() - 1;
    unset($snapshot['stale']);
    if (false === file_put_contents($path, json_encode($snapshot, JSON_THROW_ON_ERROR))) {
        throw new RuntimeException('Could not expire the fixture snapshot.');
    }
    if ('unchecked' !== SystemModuleReleases::forModule($module)['state']) {
        throw new RuntimeException('An expired snapshot should be unchecked until a refresh is attempted.');
    }
    $expired = SystemModuleReleases::forModule($module, true, static fn (): array => ['status' => 503, 'body' => '']);
    if ($failed !== $expired || $expired !== SystemModuleReleases::forModule($module)) {
        throw new RuntimeException('A failed refresh erased the last successful result after its TTL expired.');
    }

    $module->setInfo('module_status', ['Beta 7']);
    set_error_handler(static function (int $severity, string $message): bool {
        throw new ErrorException($message, 0, $severity);
    }, E_WARNING);
    try {
        if ('5.00_FINAL' !== (SystemModuleReleases::forModule($module)['tag'] ?? null)) {
            throw new RuntimeException('A non-string module status changed release channels.');
        }
    } finally {
        restore_error_handler();
    }

    $module->setVar('version', '4.99.0');
    $result = SystemModuleReleases::forModule($module);
    if ('5.00_FINAL' !== ($result['tag'] ?? null) || true !== ($result['newer'] ?? null)) {
        throw new RuntimeException('A stable local version should get the newer stable release.');
    }
    echo "PASS: module release comparison and cache isolation\n";
} finally {
    foreach (['xoops_cache', 'module_releases'] as $name) {
        $path = $fixture . '/caches/' . $name;
        if (is_dir($path)) {
            foreach (new FilesystemIterator($path) as $file) {
                if ($file->isFile()) {
                    unlink($file->getPathname());
                }
            }
            rmdir($path);
        }
    }
    rmdir($fixture . '/caches');
    rmdir($fixture);
}
