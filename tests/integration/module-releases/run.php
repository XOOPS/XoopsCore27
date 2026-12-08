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

    $cacheKey = 'system_module_releases_' . hash('sha256', 'XoopsModules25x/newbb');
    // Seed a successful GitHub result without making a network request.
    (new ReflectionMethod(SystemModuleReleases::class, 'writeCache'))->invoke(null, $cacheKey, [
        ['tag' => '5.1.0-Beta.6', 'prerelease' => true],
        ['tag' => '5.00_FINAL', 'prerelease' => false],
    ]);
    $result = SystemModuleReleases::forModule($module);
    if ('5.1.0-Beta.6' !== ($result['tag'] ?? null) || true === ($result['newer'] ?? null)) {
        throw new RuntimeException('A published beta should be shown behind the locally installed RC.');
    }

    // Some modules use this maintenance operation when leaving their admin pages.
    $maintenance = (new ReflectionClass(SystemMaintenance::class))->newInstanceWithoutConstructor();
    if (!XoopsCache::write('ordinary_fixture', 'cached', 60) || !$maintenance->CleanCache([3])
        || false !== XoopsCache::read('ordinary_fixture')) {
        throw new RuntimeException('The ordinary cache cleanup failed.');
    }
    if ($result !== SystemModuleReleases::forModule($module)) {
        throw new RuntimeException('The GitHub release was lost when the ordinary cache was cleared.');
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
