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

namespace xoopsclass;

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A site's language/<lang>/phpmailer.php translates PHPMailer's messages.
 * Since PHPMailer 7 the message table is static, so the mailer sets it there.
 *
 * @category  Test
 * @package   Tests
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 or later (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 */
final class XoopsMultiMailerLanguageTest extends TestCase
{
    private const LANGUAGE = 'xoopsmailertest';

    private string $dir;

    /** @var array<string, mixed>|null */
    private ?array $savedConfig;

    protected function setUp(): void
    {
        require_once XOOPS_ROOT_PATH . '/class/mail/xoopsmultimailer.php';
        $this->dir = XOOPS_ROOT_PATH . '/language/' . self::LANGUAGE;
        self::assertDirectoryDoesNotExist($this->dir, 'A language folder of that name already exists');
        mkdir($this->dir);
        file_put_contents($this->dir . '/phpmailer.php', "<?php\n\$PHPMAILER_LANG = ['authenticate' => 'Translated: authentication failed'];\n");
        $this->savedConfig = $GLOBALS['xoopsConfig'] ?? null;
        $GLOBALS['xoopsConfig']['language'] = self::LANGUAGE;
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/phpmailer.php');
        @rmdir($this->dir);
        if ($this->savedConfig === null) {
            unset($GLOBALS['xoopsConfig']);
        } else {
            $GLOBALS['xoopsConfig'] = $this->savedConfig;
        }
        PHPMailer::setLanguage('en');
    }

    #[Test]
    public function theSiteTranslationReachesPhpMailersMessages(): void
    {
        $mailer = new \XoopsMultiMailer();

        $messages = (new ReflectionProperty(PHPMailer::class, 'language'))->getValue();
        self::assertSame('Translated: authentication failed', $messages['authenticate'] ?? null);
        self::assertArrayNotHasKey('language', get_object_vars($mailer), 'The translation was stored on the instance, where PHPMailer 7 never reads it');
    }
}
