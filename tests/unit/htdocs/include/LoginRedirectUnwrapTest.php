<?php
/**
 * Tests for xoops_unwrapLoginRedirect()
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package   core
 * @since     2.7.5
 */
declare(strict_types=1);

namespace Tests\Unit\Include;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Unit\System\SourceFileTestTrait;

require_once XOOPS_ROOT_PATH . '/include/file_safety.php';
require_once dirname(__DIR__) . '/modules/system/SourceFileTestTrait.php';

/**
 * A sign-in link that carries the current page as xoops_redirect wraps the
 * sign-in form's own address when it is shown on the form, one layer per
 * visit. The cases marked "xoops.org" are taken from that site's access and
 * error logs of 2026-12-05, as Request::getUrl() hands them over (decoded once).
 *
 * @category  XoopsTest
 * @package   XoopsCore27
 * @author    XOOPS Development Team
 * @copyright 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 or later (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 */
final class LoginRedirectUnwrapTest extends TestCase
{
    use SourceFileTestTrait;

    /** @return array<string, array{string, string, string}> redirect, base URL, expected */
    public static function cases(): array
    {
        $base = 'http://localhost';

        return [
            'empty'                                     => ['', $base, ''],
            'plain target'                              => ['/modules/newbb/viewtopic.php?post_id=1', $base, '/modules/newbb/viewtopic.php?post_id=1'],
            'xoops.org: profile form wrapping a topic'  => ['/modules/profile/user.php?xoops_redirect=/modules/newbb/viewtopic.php?post_id=241828', $base, '/modules/newbb/viewtopic.php?post_id=241828'],
            'core form wrapping a topic'                => ['/user.php?xoops_redirect=/modules/newbb/viewtopic.php?post_id=1', $base, '/modules/newbb/viewtopic.php?post_id=1'],
            'xoops.org: 16 profile forms deep'          => [str_repeat('/modules/profile/user.php?xoops_redirect=', 16) . '/modules/newbb/viewtopic.php?post_id=147178', $base, '/modules/newbb/viewtopic.php?post_id=147178'],
            'xoops.org: theme link, absolute form'      => ['https://xoops.org/modules/profile/user.php?xoops_redirect=/index.php', 'https://xoops.org', '/index.php'],
            'xoops.org: percent-encoded target'         => ['/modules/profile/user.php?xoops_redirect=%2Fmodules%2Fnewbb%2Fviewtopic.php%3Fpost_id%3D349483', $base, '/modules/newbb/viewtopic.php?post_id=349483'],
            'encoded chain, one layer per wrapper'      => ['/user.php?xoops_redirect=%2Fmodules%2Fprofile%2Fuser.php%3Fxoops_redirect%3D%252Findex.php', $base, '/index.php'],
            'escaped ampersand before the target'       => ['/user.php?op=main&amp;xoops_redirect=%2Findex.php', $base, '/index.php'],
            'percent-escaped ampersand entity'          => ['/user.php?op=main&amp%3Bamp%3Bxoops_redirect=%2Findex.php', $base, '/index.php'],
            'explicit op=main is the form'              => ['/user.php?op=main&xoops_redirect=%2Findex.php', $base, '/index.php'],
            // A form without a target of its own is where the visitor was: checklogin.php
            // sends an empty sign-in back to user.php?xoops_redirect=%2Fuser.php.
            'core form without a target'                => ['/user.php', $base, '/user.php'],
            'form with an empty target'                 => ['/user.php?xoops_redirect=', $base, '/user.php?xoops_redirect='],
            'xoops.org: split query, no inner target'   => ['/modules/profile/user.php?start=270', $base, '/modules/profile/user.php?start=270'],
            'innermost form without a target is kept'   => ['/modules/profile/user.php?xoops_redirect=/user.php', $base, '/user.php'],
            'other user.php operation is a page'        => ['/user.php?op=2fa_manage&xoops_redirect=%2Findex.php', $base, '/user.php?op=2fa_manage&xoops_redirect=%2Findex.php'],
            'edituser.php is a page'                    => ['/edituser.php?xoops_redirect=/index.php', $base, '/edituser.php?xoops_redirect=/index.php'],
            'another module user.php is a page'         => ['/modules/news/user.php?xoops_redirect=/index.php', $base, '/modules/news/user.php?xoops_redirect=/index.php'],
            'profile admin user.php is a page'          => ['/modules/profile/admin/user.php?xoops_redirect=/index.php', $base, '/modules/profile/admin/user.php?xoops_redirect=/index.php'],
            'array target is not unwrapped'             => ['/user.php?xoops_redirect[]=/index.php', $base, '/user.php?xoops_redirect[]=/index.php'],
            // Each inner target is cleaned as Request::getUrl() cleans the outer one.
            'space before an inner form'                => ['/user.php?xoops_redirect=%20%2Fuser.php%3Fxoops_redirect%3D%2Findex.php', $base, '/index.php'],
            'protocol-relative inner target'            => ['/user.php?xoops_redirect=%2F%2Fevil.example%2F', $base, '/user.php?xoops_redirect=%2F%2Fevil.example%2F'],
            'off-site absolute form is not this form'   => ['https://elsewhere.example/user.php?xoops_redirect=%2Fsearch.php', $base, 'https://elsewhere.example/user.php?xoops_redirect=%2Fsearch.php'],
            'other port is not this form'               => ['http://localhost:8080/user.php?xoops_redirect=%2Fsearch.php', $base, 'http://localhost:8080/user.php?xoops_redirect=%2Fsearch.php'],
            'last target wins, as PHP reads a query'    => ['/user.php?xoops_redirect=%2Ffirst.php&xoops_redirect=%2Fsecond.php', $base, '/second.php'],
            'explicit empty op is not the form'         => ['/user.php?op=&xoops_redirect=%2Findex.php', $base, '/user.php?op=&xoops_redirect=%2Findex.php'],
            'subdirectory install'                      => ['/xoops/user.php?xoops_redirect=/xoops/modules/profile/user.php?xoops_redirect=/xoops/index.php', 'http://localhost/xoops', '/xoops/index.php'],
            'subdirectory install, base-relative form'  => ['/user.php?xoops_redirect=/index.php', 'http://localhost/xoops', '/index.php'],
        ];
    }

    #[Test]
    #[DataProvider('cases')]
    public function stripsEverySignInFormThatWrapsATarget(string $redirect, string $baseUrl, string $expected): void
    {
        self::assertSame($expected, xoops_unwrapLoginRedirect($redirect, $baseUrl));
    }

    #[Test]
    public function defaultsToTheSiteUrl(): void
    {
        self::assertSame('/index.php', xoops_unwrapLoginRedirect('/user.php?xoops_redirect=/index.php'));
    }

    /**
     * The form redirects to itself carrying the result; the next request reads
     * it back through Request::getUrl() and must find nothing left to unwrap,
     * or the visitor would be redirected a second time.
     */
    #[Test]
    public function theRedirectedTargetNeedsNoSecondRedirect(): void
    {
        foreach (self::cases() as $name => [$redirect, $baseUrl]) {
            $once     = xoops_unwrapLoginRedirect($redirect, $baseUrl);
            $readBack = (string) \Xmf\FilterInput::clean(rawurldecode(rawurlencode($once)), 'WEBURL');
            if ($once === $redirect) {
                continue; // nothing was unwrapped, so nothing is redirected
            }
            self::assertSame($once, $readBack, "$name: the target changes when read back");
            self::assertSame($once, xoops_unwrapLoginRedirect($readBack, $baseUrl), "$name: a second redirect would follow");
        }
    }

    #[Test]
    public function aPaddedQueryIsUnwrappedWithoutAWarning(): void
    {
        // More pairs than max_input_vars allows: parse_str() would warn and drop the target.
        $padding = implode('&', array_map(static fn (int $i): string => "p$i=1", range(1, (int) ini_get('max_input_vars') + 10)));
        self::assertSame('/index.php', xoops_unwrapLoginRedirect('/user.php?' . $padding . '&xoops_redirect=%2Findex.php', 'http://localhost'));
    }

    /** @return array<string, array{string, string}> source file, its own form URL */
    public static function signInForms(): array
    {
        return [
            'core'    => ['htdocs/user.php', "XOOPS_URL . '/user.php?xoops_redirect='"],
            'profile' => ['htdocs/modules/profile/user.php', "XOOPS_URL . '/modules/profile/user.php?xoops_redirect='"],
        ];
    }

    #[Test]
    #[DataProvider('signInForms')]
    public function theFormRedirectsAWrappedTargetBeforeRenderingItself(string $file, string $formUrl): void
    {
        $this->loadSourceFile($file);
        $unwrap = strpos($this->sourceContent, 'xoops_unwrapLoginRedirect(');
        $form   = strpos($this->sourceContent, $formUrl);
        $header = strpos($this->sourceContent, "header.php');");
        self::assertNotFalse($unwrap, "$file does not unwrap its target");
        self::assertNotFalse($form, "$file does not redirect to its own form");
        self::assertNotFalse($header, "$file renders no page");
        self::assertLessThan($header, $unwrap, "$file renders before it unwraps");
    }
}
