<?php
/*
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 */

declare(strict_types=1);

namespace modulespm;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PM pages that list or show a member's mail are never page-cached.
 *
 * The page cache is keyed on the address and the visitor's groups, not on the
 * visitor, so a cached readpmsg.php?start=N would show one member's message to
 * every other member of the same groups. The pages cannot run without a
 * database and a session, so this checks their source.
 *
 * @category  Xoops
 * @package   Pm
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2.0 or later (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 */
#[CoversNothing]
class PmPageCacheTest extends TestCase
{
    #[Test]
    public function theReadPageTurnsTheModuleCacheOffBeforeTheHeader(): void
    {
        $source = (string) file_get_contents(XOOPS_ROOT_PATH . '/modules/pm/readpmsg.php');
        $off    = strpos($source, "\$GLOBALS['xoopsConfig']['module_cache'][\$GLOBALS['xoopsModule']->getVar('mid')] = 0;");
        $header = strpos($source, "include \$GLOBALS['xoops']->path('header.php');");

        self::assertNotFalse($off, 'readpmsg.php must turn the module cache off');
        self::assertNotFalse($header);
        self::assertLessThan($header, $off, 'the cache must be turned off before header.php reads it');
    }

    #[Test]
    public function theListPageTurnsTheModuleCacheOffBeforeTheHeader(): void
    {
        $source = (string) file_get_contents(XOOPS_ROOT_PATH . '/modules/pm/viewpmsg.php');
        $off    = strpos($source, "\$xoopsConfig['module_cache']  = 0;");
        $header = strpos($source, "include \$GLOBALS['xoops']->path('header.php');");

        self::assertNotFalse($off, 'viewpmsg.php must turn the module cache off');
        self::assertNotFalse($header);
        self::assertLessThan($header, $off, 'the cache must be turned off before header.php reads it');
    }
}
