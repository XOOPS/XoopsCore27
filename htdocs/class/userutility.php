<?php
/**
 *  Xoops Form Class Elements
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             kernel
 * @since               2.3.0
 * @author              Taiwen Jiang <phppp@users.sourceforge.net>
 */

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

/**
 * XoopsUserUtility
 *
 * @package Kernel
 * @author  Taiwen Jiang <phppp@users.sourceforge.net>
 */
class XoopsUserUtility
{
    /**
     * One snapshot of the remember-me signing key, shared by the token's
     * fingerprint claim and its signature.
     *
     * The stored key is read once; the returned key object holds those bytes in
     * memory, so handing it to both rememberFingerprint() and
     * \Xmf\Jwt\TokenFactory::build() guarantees the two never see different
     * bytes, whatever happens to the key file between them.
     *
     * XMF writes the key as a SHA-512 hex digest. Stored contents that are not
     * 64 or more lowercase hex characters (a zero-byte file, which reads as the
     * predictable key "1", or a cut-off one, which is a ParseError) are
     * damaged: no valid token can have been signed with them, so the key is
     * replaced once and an E_USER_NOTICE says so. Deleting the key file
     * likewise revokes every remember-me cookie; a new key is created on next
     * use.
     *
     * When no usable bytes can be read (the key could not be created, the file
     * is unreadable, the read throws, or a damaged key could not be replaced)
     * an E_USER_WARNING is raised and null is returned, and the caller must
     * issue nothing: a fingerprint keyed with '' would be an offline verifier
     * for a legacy unsalted hash. This runs during login and session restore,
     * so neither the read nor the report of its failure may throw.
     *
     * @param \Xmf\Key\KeyAbstract|null $stored the stored key; null reads the
     *                                          site's 'rememberme' key file
     * @return \Xmf\Key\KeyAbstract|null null when no signing bytes are available
     */
    public static function rememberKey(?\Xmf\Key\KeyAbstract $stored = null): ?\Xmf\Key\KeyAbstract
    {
        if (null === $stored) {
            // Creating the key file can warn with a full filesystem path.
            set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
            try {
                $stored = \Xmf\Jwt\KeyFactory::build('rememberme', self::rememberKeyStorage());
            } catch (\Throwable $e) {
                $stored = $e;
            } finally {
                restore_error_handler();
            }
            if ($stored instanceof \Throwable) {
                self::warnRememberKey(self::describeRememberKeyFailure($stored));

                return null;
            }
        }

        $signing = self::readRememberSigning($stored);
        if (false === $signing) {
            set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
            try {
                $stored->kill();
                $stored->create();
            } catch (\Throwable $e) {
                // The second read below reports the outcome.
            } finally {
                restore_error_handler();
            }
            $signing = self::readRememberSigning($stored);
            if (is_string($signing)) {
                self::warnRememberKey('the stored key was damaged and has been replaced', E_USER_NOTICE);
            }
        }
        if (!is_string($signing)) {
            self::warnRememberKey(match (true) {
                $signing instanceof \Throwable => self::describeRememberKeyFailure($signing),
                false === $signing             => 'the stored key is damaged and could not be replaced',
                default                        => 'no signing bytes in key storage',
            });

            return null;
        }
        $snapshot = new \Xmf\Key\ArrayStorage();
        $snapshot->save('rememberme', $signing);

        return new \Xmf\Key\Basic($snapshot, 'rememberme');
    }

    /**
     * File storage for the remember-me key that keeps OPcache copies of it in step with the file.
     *
     * The key is read by including its file, so OPcache can hold a copy that
     * no longer matches the file: the damaged key a repair just replaced, or a
     * key another request deleted. Without timestamp validation that copy
     * would be served until the cache is reset. A written or deleted key file
     * is dropped from OPcache, and a read that does not yield a well-formed
     * key is repeated once from the file itself, so a repair never acts on a
     * cached copy of a file that is fine on disk. (With timestamp validation
     * off, a key file changed by hand still needs an OPcache reset, as every
     * PHP file does.)
     *
     * @param string|null $storagePath  folder of the key files, XOOPS_VAR_PATH/data by default
     * @param string|null $systemSecret file name prefix unique to this site, derived by XMF by default
     * @return \Xmf\Key\FileStorage
     */
    public static function rememberKeyStorage(?string $storagePath = null, ?string $systemSecret = null): \Xmf\Key\FileStorage
    {
        return new class ($storagePath, $systemSecret, self::isRememberKeyBytes(...)) extends \Xmf\Key\FileStorage {
            /**
             * @param string|null $storagePath  folder of the key files
             * @param string|null $systemSecret file name prefix unique to this site
             * @param \Closure    $wellFormed   tells a well-formed key from a damaged one
             */
            public function __construct(?string $storagePath, ?string $systemSecret, private \Closure $wellFormed)
            {
                parent::__construct($storagePath, $systemSecret);
            }

            /**
             * @param string $name key name
             * @return mixed the stored key, or false when the file cannot be read
             * @throws \ParseError when the file itself is cut off
             */
            public function fetch($name)
            {
                try {
                    $data = parent::fetch($name);
                } catch (\ParseError $e) {
                    $data = null;
                }
                if (($this->wellFormed)($data)) {
                    return $data;
                }
                $this->dropCachedCopy($name);

                return parent::fetch($name);
            }

            /**
             * @param string $name key name
             * @param string $data key data
             * @return bool true when the key was saved
             */
            public function save($name, $data)
            {
                $saved = parent::save($name, $data);
                $this->dropCachedCopy($name);

                return $saved;
            }

            /**
             * Dropped first: with opcache.enable_file_override, exists() would
             * still find a deleted file that OPcache holds, and create() would
             * then skip writing a new key.
             *
             * @param string $name key name
             * @return bool true when the key was deleted
             */
            public function delete($name)
            {
                $this->dropCachedCopy($name);

                return parent::delete($name);
            }

            /**
             * @param string $name key name
             * @return void
             */
            private function dropCachedCopy($name): void
            {
                if (function_exists('opcache_invalidate')) {
                    opcache_invalidate($this->fileName($name), true);
                }
            }
        };
    }

    /**
     * Read the signing bytes of a stored key and classify the result.
     *
     * The include behind file storage can warn with a full filesystem path,
     * and a file that lost its opening PHP tag would print the key into the
     * page instead of returning it, so both are contained here.
     *
     * @param \Xmf\Key\KeyAbstract $stored the key to read
     * @return string|false|\Throwable|null the signing bytes; false when the
     *                                      stored contents are damaged; the
     *                                      error when the read failed; null
     *                                      when no bytes could be read
     */
    private static function readRememberSigning(\Xmf\Key\KeyAbstract $stored): string|false|\Throwable|null
    {
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
        $level = ob_get_level();
        ob_start();
        try {
            $signing = $stored->getSigning();
        } catch (\ParseError $e) {
            $signing = false;
        } catch (\Throwable $e) {
            $signing = $e;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            restore_error_handler();
        }
        if ($signing instanceof \Throwable || false === $signing) {
            return $signing;
        }
        if ('' === $signing || null === $signing) {
            return null;
        }

        return self::isRememberKeyBytes($signing) ? $signing : false;
    }

    /**
     * Whether stored key bytes have the form XMF writes: a hex digest, 64 or
     * more lowercase hex characters.
     *
     * @param mixed $bytes what the key storage returned
     * @return bool
     */
    private static function isRememberKeyBytes(mixed $bytes): bool
    {
        return is_string($bytes) && 1 === preg_match('/^[0-9a-f]{64,}$/D', $bytes);
    }

    /**
     * Describe a key storage failure by class and location only: the message
     * can carry a filesystem path.
     *
     * @param \Throwable $failure what was thrown
     * @return string
     */
    private static function describeRememberKeyFailure(\Throwable $failure): string
    {
        return sprintf('%s at %s:%d', get_class($failure), basename($failure->getFile()), $failure->getLine());
    }

    /**
     * Report a remember-me key problem without letting the report itself fail.
     *
     * A module or an error-screen provider may install an error handler that
     * converts warnings into an ErrorException. Such an exception would end
     * the login or restore the report was meant to explain, so the report is
     * contained the way modules/system/preloads/core.php contains its
     * online-tracking report.
     *
     * @param string $detail what happened; must not carry a message or full path
     * @param int    $level  E_USER_WARNING, or E_USER_NOTICE for a replaced key
     * @return void
     */
    private static function warnRememberKey(string $detail, int $level = E_USER_WARNING): void
    {
        try {
            trigger_error('Remember-me signing key: ' . $detail, $level);
        } catch (\Throwable $ignored) {
            // The caller already handles the outcome.
        }
    }

    /**
     * Fingerprint of the stored password hash, carried in the remember-me token.
     *
     * Any change to the persisted hash (a password change through any path, the
     * rehash on login, a directory sync that writes a new hash) changes the value
     * and so revokes every token issued before it. It is keyed with the token's
     * own signing key because the token payload is readable by the client, and an
     * unkeyed digest of a legacy unsalted hash would be an offline verifier.
     *
     * @param XoopsUser $user       the account the token is issued for
     * @param string    $signingKey rememberKey()->getSigning()
     * @return string 64 lowercase hex characters
     */
    public static function rememberFingerprint(XoopsUser $user, string $signingKey): string
    {
        // 'n' returns the stored value as is; the default format HTML-escapes.
        return hash_hmac('sha256', 'xoops-remember-pfp:' . (string) $user->getVar('pass', 'n'), $signingKey);
    }

    /**
     * The name of the remember-me cookie, or '' when the feature is disabled.
     *
     * @return string
     */
    public static function rememberCookieName(): string
    {
        $name = $GLOBALS['xoopsConfig']['usercookie'] ?? '';

        // The login forms and the sign-in treat any falsy setting, '0' included, as off.
        return (is_string($name) && '' !== $name && '0' !== $name) ? $name : '';
    }

    /**
     * Verify and decode a remember-me token without letting a malformed one end the request.
     *
     * firebase/php-jwt reads header fields before it checks the signature, and
     * some malformed headers raise a TypeError the XMF reader does not catch.
     * Such a token is simply not a credential.
     *
     * @param \Xmf\Key\KeyAbstract $key   snapshot from rememberKey()
     * @param mixed                $token raw cookie value
     * @return object|false the verified claims, or false
     */
    public static function readRememberClaims(\Xmf\Key\KeyAbstract $key, mixed $token): object|false
    {
        if (!is_string($token) || '' === $token) {
            return false;
        }
        try {
            $claims = \Xmf\Jwt\TokenReader::fromString($key, $token);
        } catch (\Throwable $e) {
            // Refused without a report: a report could itself throw under a strict error handler.
            return false;
        }

        return is_object($claims) ? $claims : false;
    }

    /**
     * The account a remember-me cookie may sign in, before any session is touched.
     *
     * The token's signature and expiry are checked by the JWT reader. Then it
     * must carry an integer uid and exp, as the issuer writes them, and a
     * fingerprint matching the account's current password hash, and the
     * account must exist and be active. A token issued before a password
     * change, for a deactivated account, or with a malformed claim is refused.
     * Its factor generation is returned for the caller's factor check; a
     * token issued before that claim existed carries ''.
     *
     * @param mixed                     $token         raw cookie value
     * @param XoopsMemberHandler        $memberHandler loads the claimed account with getUser()
     * @param \Xmf\Key\KeyAbstract|null $stored        key to verify with; null reads the site's key
     * @return array{user: XoopsUser, fgen: string}|false|null the account and its
     *         token's factor generation; false when the cookie is refused and
     *         should be removed; null when no signing key is available right
     *         now, so the cookie is kept for a later request
     */
    public static function rememberedUser(mixed $token, object $memberHandler, ?\Xmf\Key\KeyAbstract $stored = null): array|false|null
    {
        if (!is_string($token) || '' === $token) {
            return false;
        }
        $key = self::rememberKey($stored);
        if (null === $key) {
            return null;
        }
        $claims = self::readRememberClaims($key, $token);
        if (false === $claims
            || !isset($claims->uid, $claims->exp, $claims->pfp)
            || !is_int($claims->uid) || $claims->uid < 1 || !is_int($claims->exp) || !is_string($claims->pfp)
        ) {
            return false;
        }
        // Absent on tokens issued before the claim existed; when present, a string.
        $fgen = property_exists($claims, 'fgen') ? $claims->fgen : '';
        if (!is_string($fgen)) {
            return false;
        }
        try {
            $user = $memberHandler->getUser($claims->uid);
        } catch (\Throwable $e) {
            // The account cannot be read right now: the cookie waits for a later request.
            return null;
        }
        if (!($user instanceof XoopsUser) || (int) $user->getVar('uid') !== $claims->uid || !$user->isActive()
            || !hash_equals(self::rememberFingerprint($user, $key->getSigning()), $claims->pfp)
        ) {
            return false;
        }

        return ['user' => $user, 'fgen' => $fgen];
    }

    /**
     * Remove the remember-me cookie from the browser.
     *
     * The cookie is issued on path '/' for XOOPS_COOKIE_DOMAIN; both that and
     * the host-only variant are removed, with the Secure flag it was issued
     * with (a browser ignores a deletion of a __Secure- cookie without it).
     * Does nothing when the feature is disabled: setcookie() rejects an empty
     * name.
     *
     * @return void
     */
    public static function clearRememberCookie(): void
    {
        $name = self::rememberCookieName();
        if ('' === $name) {
            return;
        }
        $secure = (XOOPS_PROT === 'https://');
        xoops_setcookie($name, null, time() - 3600, '/', XOOPS_COOKIE_DOMAIN, $secure, true);
        xoops_setcookie($name, null, time() - 3600, '/', '', $secure, true);
    }

    /**
     * Fingerprint of the stored password hash, kept in the server-side session.
     *
     * include/common.php ends a session whose stored fingerprint no longer
     * matches the account, so a password change through any path (recovery,
     * profile, administrator, directory sync) signs out the sessions that were
     * established with the old password. Unkeyed: the value never leaves the
     * server.
     *
     * @param XoopsUser $user the account the session belongs to
     * @return string 64 lowercase hex characters
     */
    public static function sessionFingerprint(XoopsUser $user): string
    {
        return hash('sha256', 'xoops-session-pfp:' . (string) $user->getVar('pass', 'n'));
    }

    /**
     * Re-stamp the current session after its own account's password changed.
     *
     * Keeps the browser that made the change signed in while every other
     * session of the account ends on its next request. Does nothing when the
     * changed account is not the one signed in here.
     *
     * @param XoopsUser $user the account whose password was just saved
     * @return void
     */
    public static function refreshSessionFingerprint(XoopsUser $user): void
    {
        if (isset($_SESSION['xoopsUserId']) && (int) $_SESSION['xoopsUserId'] === (int) $user->getVar('uid')) {
            $_SESSION['xoopsUserPfp'] = self::sessionFingerprint($user);
        }
    }

    /**
     * XoopsUserUtility::sendWelcome
     *
     * @param mixed $user
     *
     * @return bool
     */
    public static function sendWelcome($user)
    {
        global $xoopsConfigUser, $xoopsConfig;

        if (empty($xoopsConfigUser)) {
            /** @var XoopsConfigHandler $config_handler */
            $config_handler  = xoops_getHandler('config');
            $xoopsConfigUser = $config_handler->getConfigsByCat(XOOPS_CONF_USER);
        }
        if (empty($xoopsConfigUser['welcome_type'])) {
            return true;
        }

        if (!empty($user) && !is_object($user)) {
            /** @var XoopsMemberHandler $member_handler */
            $member_handler = xoops_getHandler('member');
            $user           = $member_handler->getUser($user);
        }
        if (!is_object($user)) {
            return false;
        }

        xoops_loadLanguage('user');
        $xoopsMailer = xoops_getMailer();
        if ($xoopsConfigUser['welcome_type'] == 1 || $xoopsConfigUser['welcome_type'] == 3) {
            $xoopsMailer->useMail();
        }
        if ($xoopsConfigUser['welcome_type'] == 2 || $xoopsConfigUser['welcome_type'] == 3) {
            $xoopsMailer->usePM();
        }
        $xoopsMailer->setTemplate('welcome.tpl');
        $xoopsMailer->setSubject(sprintf(_US_WELCOME_SUBJECT, $xoopsConfig['sitename']));
        $xoopsMailer->setToUsers($user);
        if ($xoopsConfigUser['reg_dispdsclmr'] && $xoopsConfigUser['reg_disclaimer']) {
            $xoopsMailer->assign('TERMSOFUSE', $xoopsConfigUser['reg_disclaimer']);
        } else {
            $xoopsMailer->assign('TERMSOFUSE', '');
        }

        return $xoopsMailer->send();
    }

    /**
     * Say why a new password cannot be stored.
     *
     * password_hash() throws on a NUL byte, so every page that stores a
     * password chosen in a form asks here first and reports the answer the way
     * it reports its other errors. Sign-in and directory synchronisation do not
     * call this: they test the NUL byte themselves and take no further rule.
     *
     * @param string $password the password as typed
     * @return string an error message, or an empty string when the password can be stored
     */
    public static function passwordProblem(string $password): string
    {
        if (str_contains($password, "\0")) {
            // A page may not have loaded language/<lang>/user.php, and a translation may predate the constant.
            return defined('_US_PWDBADCHAR') ? _US_PWDBADCHAR : 'The password contains a character that cannot be used.';
        }

        return '';
    }

    /**
     * $uname, $email, $pass = null, $vpass = null
     */
    /**
     * XoopsUserUtility::validate
     *
     * @return bool|string
     */
    public static function validate()
    {
        global $xoopsUser;

        $args     = func_get_args();
        $args_num = func_num_args();

        $user  = null;
        $uname = null;
        $email = null;
        $pass  = null;
        $vpass = null;

        switch ($args_num) {
            case 1:
                $user = $args[0];
                break;
            case 2:
                [$uname, $email] = $args;
                break;
            case 3:
                [$user, $pass, $vpass] = $args;
                break;
            case 4:
                [$uname, $email, $pass, $vpass] = $args;
                break;
            default:
                return false;
        }
        if (is_object($user)) {
            $uname = $user->getVar('uname', 'n');
            $email = $user->getVar('email', 'n');
        }
        /** @var XoopsConfigHandler $config_handler */
        $config_handler  = xoops_getHandler('config');
        $xoopsConfigUser = $config_handler->getConfigsByCat(XOOPS_CONF_USER);

        xoops_loadLanguage('user');
        $myts = \MyTextSanitizer::getInstance();

        $xoopsUser_isAdmin = is_object($xoopsUser) && $xoopsUser->isAdmin();
        $stop              = '';
        // Invalid email address
        if (!checkEmail($email)) {
            $stop .= _US_INVALIDMAIL . '<br>';
        }
        if (strrpos($email, ' ') > 0) {
            $stop .= _US_EMAILNOSPACES . '<br>';
        }
        // Check forbidden email address if current operator is not an administrator
        if (!$xoopsUser_isAdmin) {
            foreach ($xoopsConfigUser['bad_emails'] as $be) {
                if (!empty($be) && preg_match('/' . $be . '/i', $email)) {
                    $stop .= _US_INVALIDMAIL . '<br>';
                    break;
                }
            }
        }
        $uname = xoops_trim($uname);
        switch ($xoopsConfigUser['uname_test_level']) {
            case 0:
                // strict
                $restriction = '/[^a-zA-Z0-9\_\-]/';
                break;
            case 1:
                // medium
                $restriction = '/[^a-zA-Z0-9\_\-\<\>\,\.\$\%\#\@\!\\\'\']/';
                break;
            case 2:
                // loose
                $restriction = '/[\000-\040]/';
                break;
        }
        if (empty($uname) || preg_match($restriction, $uname)) {
            $stop .= _US_INVALIDNICKNAME . '<br>';
        }
        // Check uname settings if current operator is not an administrator
        if (!$xoopsUser_isAdmin) {
            if (strlen($uname) > $xoopsConfigUser['maxuname']) {
                $stop .= sprintf(_US_NICKNAMETOOLONG, $xoopsConfigUser['maxuname']) . '<br>';
            }
            if (strlen($uname) < $xoopsConfigUser['minuname']) {
                $stop .= sprintf(_US_NICKNAMETOOSHORT, $xoopsConfigUser['minuname']) . '<br>';
            }
            foreach ($xoopsConfigUser['bad_unames'] as $bu) {
                if (!empty($bu) && preg_match('/' . $bu . '/i', $uname)) {
                    $stop .= _US_NAMERESERVED . '<br>';
                    break;
                }
            }
            /**
             * if (strrpos($uname, ' ') > 0) {
             * $stop .= _US_NICKNAMENOSPACES . '<br>';
             * }
             */
        }
        /** @var XoopsMySQLDatabase $xoopsDB */
        $xoopsDB = XoopsDatabaseFactory::getDatabaseConnection();
        // Check if uname/email already exists if the user is a new one
        $uid    = is_object($user) ? $user->getVar('uid') : 0;
        $sql    = 'SELECT COUNT(*) FROM `' . $xoopsDB->prefix('users') . '` WHERE `uname` = ' . $xoopsDB->quote($uname) . (($uid > 0) ? " AND `uid` <> {$uid}" : '');
        $result = $xoopsDB->query($sql);
        if (!$xoopsDB->isResultSet($result)) {
            throw new \RuntimeException(
                \sprintf(_DB_QUERY_ERROR, $sql) . $xoopsDB->error(),
                E_USER_ERROR,
            );
        }
        [$count] = $xoopsDB->fetchRow($result);
        if ((int) $count > 0) {
            $stop .= _US_NICKNAMETAKEN . '<br>';
        }
        $sql    = 'SELECT COUNT(*) FROM `' . $xoopsDB->prefix('users') . '` WHERE `email` = ' . $xoopsDB->quote($email) . (($uid > 0) ? " AND `uid` <> {$uid}" : '');
        $result = $xoopsDB->query($sql);
        if (!$xoopsDB->isResultSet($result)) {
            throw new \RuntimeException(
                \sprintf(_DB_QUERY_ERROR, $sql) . $xoopsDB->error(),
                E_USER_ERROR,
            );
        }
        [$count] = $xoopsDB->fetchRow($result);
        if ((int) $count > 0) {
            $stop .= _US_EMAILTAKEN . '<br>';
        }
        // If password is not set, skip password validation
        if ($pass === null && $vpass === null) {
            return $stop;
        }

        if (!isset($pass) || $pass == '' || !isset($vpass) || $vpass == '') {
            $stop .= _US_ENTERPWD . '<br>';
        }
        if (isset($pass) && ($pass !== $vpass)) {
            $stop .= _US_PASSNOTSAME . '<br>';
        } elseif (($pass != '') && (strlen($pass) < $xoopsConfigUser['minpass'])) {
            $stop .= sprintf(_US_PWDTOOSHORT, $xoopsConfigUser['minpass']) . '<br>';
        } elseif ($pass !== '' && $pass !== null && $uname !== null && mb_strtolower($pass, 'UTF-8') === mb_strtolower($uname, 'UTF-8')) {
            $stop .= _US_PWDEQUALSUNAME . '<br>';
        }
        if (is_string($pass) && '' !== ($problem = self::passwordProblem($pass))) {
            $stop .= $problem . '<br>';
        }

        return $stop;
    }

    /**
     * Get client IP
     *
     * Adapted from PMA_getIp() [phpmyadmin project]
     *
     * @param  bool $asString requiring integer or dotted string
     * @return mixed string or integer value for the IP
     */
    public static function getIP($asString = false)
    {
        // Gets the proxy ip sent by the user
        $proxy_ip = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $proxy_ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED'])) {
            $proxy_ip = $_SERVER['HTTP_X_FORWARDED'];
        } elseif (!empty($_SERVER['HTTP_FORWARDED_FOR'])) {
            $proxy_ip = $_SERVER['HTTP_FORWARDED_FOR'];
        } elseif (!empty($_SERVER['HTTP_FORWARDED'])) {
            $proxy_ip = $_SERVER['HTTP_FORWARDED'];
        } elseif (!empty($_SERVER['HTTP_VIA'])) {
            $proxy_ip = $_SERVER['HTTP_VIA'];
        } elseif (!empty($_SERVER['HTTP_X_COMING_FROM'])) {
            $proxy_ip = $_SERVER['HTTP_X_COMING_FROM'];
        } elseif (!empty($_SERVER['HTTP_COMING_FROM'])) {
            $proxy_ip = $_SERVER['HTTP_COMING_FROM'];
        }
        if (!empty($proxy_ip)) {
            $ip = new \Xmf\IPAddress($proxy_ip);
            if (false === $ip->asReadable()) {
                $ip = \Xmf\IPAddress::fromRequest();
            }
        } else {
            $ip = \Xmf\IPAddress::fromRequest();
        }

        // this really should return $ip->asBinary() instead of ip2long, but for IPv6, this will
        // return false when the ip2long() fails. Callers are not expecting binary strings.
        $the_IP = $asString ? $ip->asReadable() : ip2long($ip->asReadable());

        return $the_IP;
    }

    /**
     * XoopsUserUtility::getUnameFromIds()
     *
     * @param  mixed $uid
     * @param  mixed $usereal
     * @param  mixed $linked
     * @return array
     */
    public static function getUnameFromIds($uid, $usereal = false, $linked = false)
    {
        if (!is_array($uid)) {
            $uid = [$uid];
        }
        $userid = array_map('intval', array_filter($uid));

        $myts  = \MyTextSanitizer::getInstance();
        $users = [];
        if (count($userid) > 0) {
            /** @var XoopsMySQLDatabase $xoopsDB */
            $xoopsDB = XoopsDatabaseFactory::getDatabaseConnection();
            $sql     = 'SELECT uid, uname, name FROM ' . $xoopsDB->prefix('users') . ' WHERE level > 0 AND uid IN(' . implode(',', array_unique($userid)) . ')';
            $result = $xoopsDB->query($sql);
            if (!$xoopsDB->isResultSet($result)) {
                return $users;
            }

            while (false !== ($row = $xoopsDB->fetchArray($result))) {
                $uid = $row['uid'];
                if ($usereal && $row['name']) {
                    $users[$uid] = $myts->htmlSpecialChars($row['name']);
                } else {
                    $users[$uid] = $myts->htmlSpecialChars($row['uname']);
                }
                if ($linked) {
                    $users[$uid] = '<a href="' . XOOPS_URL . '/userinfo.php?uid=' . $uid . '" title="' . $users[$uid] . '">' . $users[$uid] . '</a>';
                }
            }
        }
        if (in_array(0, $users, true)) {
            $users[0] = $myts->htmlSpecialChars($GLOBALS['xoopsConfig']['anonymous']);
        }

        return $users;
    }

    /**
     * XoopsUserUtility::getUnameFromId()
     *
     * @param  mixed $userid
     * @param  mixed $usereal
     * @param  mixed $linked
     * @return string
     */
    public static function getUnameFromId($userid, $usereal = false, $linked = false)
    {
        $myts     = \MyTextSanitizer::getInstance();
        $userid   = (int) $userid;
        $username = '';
        if ($userid > 0) {
            /** @var XoopsMemberHandler $member_handler */
            $member_handler = xoops_getHandler('member');
            $user           = $member_handler->getUser($userid);
            if (is_object($user)) {
                if ($usereal && $user->getVar('name')) {
                    $username = $user->getVar('name');
                } else {
                    $username = $user->getVar('uname');
                }
                if (!empty($linked)) {
                    $username = '<a href="' . XOOPS_URL . '/userinfo.php?uid=' . $userid . '" title="' . $username . '">' . $username . '</a>';
                }
            }
        }
        if (empty($username)) {
            $username = $myts->htmlSpecialChars($GLOBALS['xoopsConfig']['anonymous']);
        }

        return $username;
    }
}
