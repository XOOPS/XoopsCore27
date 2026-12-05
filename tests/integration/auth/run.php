<?php
/**
 * Sign-in and sign-out over HTTP against an installed, seeded site
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @category  Tests
 * @package   core
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 * @since     2.7.5
 */
/** Account sign-in, "remember me" restore and sign-out flows, using only explicitly disposable database settings. */
declare(strict_types=1);

if (!getenv('XOOPS_2FA_TEST_DATABASE')) {
    echo "SKIP: set XOOPS_2FA_TEST_DATABASE to an explicitly disposable database.\n";
    exit(0);
}
require dirname(__DIR__) . '/site/InstalledSite.php';

/**
 * @throws RuntimeException when the condition is false
 */
function authCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * The account a jar's session is signed in as, or null for a visitor.
 */
function authUid(InstalledSite $site, array $jar): ?int
{
    $session = $site->session($jar);

    return isset($session['xoopsUserId']) ? (int) $session['xoopsUserId'] : null;
}

/**
 * Posts the seeded administrator's credentials to a login route.
 *
 * @param string $path the route the login form posts to
 */
function authSignIn(InstalledSite $site, array &$jar, bool $remember, string $path = '/user.php'): array
{
    $post = ['op' => 'login', 'uname' => 'smokeadmin', 'pass' => 'test-password-only'];
    if ($remember) {
        $post['rememberme'] = 'On';
    }

    return $site->request($path, $jar, $post);
}

/**
 * A redirect or form target as a path on the site, relative to the page it came from.
 *
 * @throws RuntimeException for a target on another host
 */
function authResolve(InstalledSite $site, string $from, string $target): string
{
    if (str_starts_with($target, $site->url . '/')) {
        return substr($target, strlen($site->url));
    }
    authCheck(preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $target) !== 1, 'Redirect or form target leaves the site: ' . $target);
    if (str_starts_with($target, '/')) {
        return $target;
    }
    // An empty target is the page itself; a query-only one replaces its query.
    if ($target === '' || str_starts_with($target, '?')) {
        return (string) parse_url($from, PHP_URL_PATH) . $target;
    }
    $directory = rtrim(dirname((string) parse_url($from, PHP_URL_PATH)), '/\\');
    while (str_starts_with($target, './')) {
        $target = substr($target, 2);
    }

    return $directory . '/' . $target;
}

/**
 * The first POST form on a page that carries a security token: its action and the fields a browser submits.
 *
 * @return array{action:string, fields:array<string,string>}|null
 */
function authTokenForm(array $page): ?array
{
    foreach (InstalledSite::parse($page['body'])->getElementsByTagName('form') as $form) {
        if (strtolower($form->getAttribute('method')) !== 'post') {
            continue;
        }
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if ($name !== '' && in_array(strtolower($input->getAttribute('type')), ['hidden', 'submit', 'text', 'password', ''], true)) {
                $fields[$name] = $input->getAttribute('value');
            }
        }
        foreach (array_keys($fields) as $name) {
            if (str_starts_with($name, 'XOOPS_TOKEN')) {
                return ['action' => $form->getAttribute('action'), 'fields' => $fields];
            }
        }
    }

    return null;
}

/**
 * GETs a page and follows same-site redirects, as a browser does.
 *
 * @return array{0:array, 1:string} the final response and the path it came from
 *
 * @throws RuntimeException when the redirects do not end
 */
function authFollow(InstalledSite $site, array &$jar, string $path): array
{
    $page = $site->request($path, $jar);
    for ($hops = 0; $page['location'] !== null; ++$hops) {
        authCheck($hops < 3, 'Redirects did not end: ' . $page['location']);
        $path = authResolve($site, $path, $page['location']);
        $page = $site->request($path, $jar);
    }

    return [$page, $path];
}

/**
 * A path with the given fields added to its query string.
 *
 * @param array<string,string> $fields
 */
function authWithQuery(string $path, array $fields): string
{
    return $path . (str_contains($path, '?') ? '&' : '?') . http_build_query($fields);
}

/**
 * Signs a remembered jar out through a sign-out link, requiring that only the
 * confirmation form's POST, with the token in its body, ends the session.
 *
 * The same token is presented by a GET and then by a POST that carries it in
 * its query string only. Both must leave the account signed in, and the form
 * submitted last still works with that token: neither earlier request reached
 * the token check, which would have used it up.
 *
 * @param string      $path     the sign-out link
 * @param string|null $submitTo where the confirmation is posted; null for the form's own action
 *
 * @throws RuntimeException naming the route and the step that failed
 */
function authConfirmedSignOut(InstalledSite $site, array &$jar, string $path, string $cookieName, string $route, ?string $submitTo = null): void
{
    authCheck(authUid($site, $jar) === 1 && isset($jar[$cookieName]), $route . ': the client is not signed in with a remember-me cookie');
    $sessionId = $jar['PHPSESSID'];

    [$page, $at] = authFollow($site, $jar, $path);
    $form = authTokenForm($page);
    authCheck(($form['fields']['op'] ?? '') === 'logout' && authUid($site, $jar) === 1 && isset($jar[$cookieName]), $route . ': a plain GET did not ask for confirmation: ' . substr(strip_tags($page['body']), 0, 500));
    $token = array_filter($form['fields'], static fn ($name) => str_starts_with($name, 'XOOPS_TOKEN'), ARRAY_FILTER_USE_KEY);
    $tokenless = array_diff_key($form['fields'], $token);

    [$page] = authFollow($site, $jar, authWithQuery($path, $token));
    authCheck(authUid($site, $jar) === 1 && isset($jar[$cookieName]) && (authTokenForm($page)['fields']['op'] ?? '') === 'logout', $route . ': a GET carrying a valid token signed the account out');

    $target = $submitTo ?? authResolve($site, $at, $form['action']);
    $page = $site->request(authWithQuery($target, $token), $jar, $tokenless);
    authCheck(authUid($site, $jar) === 1 && isset($jar[$cookieName]), $route . ': a POST with its token only in the query string signed the account out');
    authCheck((authTokenForm($page)['fields']['op'] ?? '') === 'logout', $route . ': the refused confirmation did not ask again: ' . $page['headers']);

    $site->request($target, $jar, $form['fields']);
    authSignedOut($site, $jar, $sessionId, $cookieName, $route);
}

/**
 * Fails unless a visitor following a sign-out link is sent to the home page
 * without a confirmation form and without a security token in its session.
 *
 * @throws RuntimeException naming the route
 */
function authVisitorSignOut(InstalledSite $site, string $path, string $route): void
{
    $jar = [];
    $page = $site->request($path, $jar);
    for ($hops = 0; $page['location'] !== null && $page['location'] !== $site->url . '/'; ++$hops) {
        authCheck($hops < 3 && authTokenForm($page) === null, $route . ': redirects did not reach the home page: ' . $page['location']);
        $path = authResolve($site, $path, $page['location']);
        $page = $site->request($path, $jar);
    }
    authCheck($page['location'] === $site->url . '/' && authTokenForm($page) === null, $route . ': a visitor was not sent to the home page: ' . $page['headers'] . "\n" . substr(strip_tags($page['body']), 0, 300));
    authCheck(!isset($site->session($jar)['XOOPS_TOKEN_SESSION']), $route . ': a visitor was given a security token');
}

/**
 * Signs a jar out the way a browser does from a sign-out link: it follows
 * same-site redirects and, where the route asks for confirmation, submits the
 * confirmation form it rendered.
 *
 * @param string $path the sign-out link
 *
 * @return bool whether a confirmation was asked for
 */
function authSignOut(InstalledSite $site, array &$jar, string $path): bool
{
    [$page, $path] = authFollow($site, $jar, $path);
    $form = authTokenForm($page);
    if ($form === null) {
        return false;
    }
    $site->request(authResolve($site, $path, $form['action']), $jar, $form['fields']);

    return true;
}

/**
 * Fails when the server logged a PHP error, warning, notice or deprecation since the last call.
 *
 * @throws RuntimeException naming the logged lines
 */
function authQuiet(InstalledSite $site, string $step): void
{
    $problems = $site->newProblems();
    authCheck($problems === [], $step . ' logged PHP problems: ' . implode(' | ', $problems));
}

/**
 * The response's cookies of that name that are stored, not deleted.
 *
 * @return list<array{name:string, value:string, deleted:bool, expires:?int, path:string, line:string}>
 */
function authIssued(array $response, string $name): array
{
    return array_values(array_filter(authCookies($response, $name), static fn ($cookie) => !$cookie['deleted']));
}

/**
 * Waits until a server with OPcache can tell the key file changed.
 *
 * This run changes the key file behind the server's back, as an
 * administrator would. InstalledSite starts the server with OPcache checking
 * timestamps on every request, and a timestamp counts whole seconds, so one
 * second is enough.
 */
function authAfterKeyFileChange(): void
{
    sleep(1);
}

/**
 * Every cookie of that name the response set, stored or deleted.
 *
 * @return list<array{name:string, value:string, deleted:bool, expires:?int, path:string, line:string}>
 */
function authCookies(array $response, string $name): array
{
    return array_values(array_filter($response['cookies'], static fn ($cookie) => $cookie['name'] === $name));
}

/**
 * Fails unless a sign-out ended the session: the jar is a visitor without the
 * remember-me cookie, and the session ID it held before signs nobody in.
 *
 * @throws RuntimeException naming the route
 */
function authSignedOut(InstalledSite $site, array $jar, string $previousSessionId, string $cookieName, string $route): void
{
    authCheck(authUid($site, $jar) === null && !isset($jar[$cookieName]), $route . ' did not end the session and remove the cookie');
    authCheck(authUid($site, ['PHPSESSID' => $previousSessionId]) === null, $route . ' left the previous session signed in');
}

$site = new InstalledSite('auth');
$status = 0;
try {
    // Errors are recorded, so each step can require a quiet log. The two
    // configuration directories a shipped install has are created first: the
    // fixture omits them, and the code that writes into them would warn.
    $site->start([], true);
    mkdir($site->temp . '/data/configs/textsanitizer', 0700);
    mkdir($site->temp . '/data/configs/captcha', 0700);
    $cookieName = (string) ($site->db()->query("SELECT conf_value FROM `{$site->prefix}_config` WHERE conf_modid=0 AND conf_name='usercookie'")->fetch_assoc()['conf_value'] ?? '');
    authCheck($cookieName !== '', 'The seeded site has no remember-me cookie name');

    $visitor = [];
    $page = $site->request('/user.php', $visitor);
    authCheck(preg_match('/name=["\']rememberme["\']/', $page['body']) === 1, 'The login form has no "remember me" choice: ' . substr(strip_tags($page['body']), 0, 500));

    $plain = [];
    $response = authSignIn($site, $plain, false);
    authCheck(authUid($site, $plain) === 1, 'Sign-in without "remember me" did not sign in: ' . $response['headers']);
    // On any path, not only the '/' the jar models.
    authCheck(!isset($plain[$cookieName]) && authIssued($response, $cookieName) === [], 'Sign-in without "remember me" stored a remember-me cookie: ' . $response['headers']);

    $remembered = [];
    $response = authSignIn($site, $remembered, true);
    $issued = authIssued($response, $cookieName);
    authCheck(authUid($site, $remembered) === 1 && isset($remembered[$cookieName]), 'Sign-in with "remember me" did not sign in with a cookie: ' . $response['headers']);
    authCheck(count($issued) === 1 && stripos($issued[0]['line'], 'httponly') !== false && $issued[0]['path'] === '/', 'The remember-me cookie is not one site-wide HttpOnly cookie: ' . implode(' | ', array_column($issued, 'line')));
    authCheck(($issued[0]['expires'] ?? 0) > time(), 'The remember-me cookie ends with the browser session: ' . $issued[0]['line']);
    authQuiet($site, 'Sign-in');
    echo "PASS: sign-in with and without \"remember me\"\n";

    // A second client holding only the remember-me cookie: no session yet.
    $restored = [$cookieName => $remembered[$cookieName]];
    $response = $site->request('/user.php', $restored);
    authCheck(authUid($site, $restored) === 1 && isset($restored['PHPSESSID']) && $restored['PHPSESSID'] !== $remembered['PHPSESSID'], 'The remember-me cookie did not restore a session of its own: ' . $response['headers']);
    // Not renewed: the cookie expires 30 days after the password sign-in.
    authCheck(authCookies($response, $cookieName) === [] && $restored[$cookieName] === $remembered[$cookieName], 'The restore renewed or removed the remember-me cookie: ' . $response['headers']);
    $sessionId = $restored['PHPSESSID'];
    $response = $site->request('/user.php', $restored);
    authCheck(authUid($site, $restored) === 1 && $restored['PHPSESSID'] === $sessionId, 'The restored session did not hold on the next request: ' . $response['headers']);
    authQuiet($site, 'The restore');
    echo "PASS: restore from the remember-me cookie in a separate client\n";

    // A token whose header names its algorithm with no string: before XMF
    // 1.3.4 RC5 the JWT library threw a TypeError on it, and the request
    // ended in the error page instead of reading the token as invalid.
    $segment = static fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $malformed = $segment(['typ' => 'JWT', 'alg' => ['HS256']]) . '.' . $segment(['uid' => 1, 'exp' => time() + 3600]) . '.' . $segment(['sig']);
    $forged = [$cookieName => $malformed];
    $site->request('/user.php', $forged);
    authCheck(authUid($site, $forged) === null, 'A malformed remember-me cookie signed a client in');
    $upload = [];
    $response = $site->request('/ajaxfineupload.php', $upload, ['Authorization' => $malformed]);
    authCheck($response['status'] === 403 && str_contains($response['body'], 'Invalid request token'), 'ajaxfineupload.php did not refuse a malformed token: ' . $response['headers'] . "\n" . substr($response['body'], 0, 500));
    authQuiet($site, 'Malformed tokens');
    echo "PASS: a malformed remember-me cookie and upload token are refused\n";

    authConfirmedSignOut($site, $restored, '/user.php?op=logout', $cookieName, 'Core sign-out');
    $site->request('/user.php', $restored);
    authCheck(authUid($site, $restored) === null, 'The signed-out client was signed in again');
    authQuiet($site, 'Core sign-out');
    echo "PASS: core sign-out with Profile off ends the session only on a confirmed POST\n";

    // A visitor has no session to end: no form, and no token stored for it.
    authVisitorSignOut($site, '/user.php?op=logout', 'Core sign-out link for a visitor');
    authQuiet($site, 'Core sign-out link for a visitor');
    echo "PASS: a visitor following the core sign-out link goes home\n";

    // Nothing of an anonymous session survives a restore into it.
    $stale = [];
    $site->request('/user.php', $stale);
    $anonymousId = $stale['PHPSESSID'] ?? '';
    $data = $site->session($stale);
    authCheck(is_array($data) && authUid($site, $stale) === null, 'The visit did not open an anonymous session');
    $data['authStaleMarker'] = 'anonymous';
    $site->db()->execute_query("UPDATE `{$site->prefix}_session` SET sess_data=? WHERE sess_id=?", [serialize($data), $anonymousId]);
    $stale[$cookieName] = $remembered[$cookieName];
    $response = $site->request('/user.php', $stale);
    $data = $site->session($stale);
    authCheck(authUid($site, $stale) === 1 && $stale['PHPSESSID'] !== $anonymousId, 'The restore did not move the anonymous session to a new ID: ' . $response['headers']);
    authCheck(!array_key_exists('authStaleMarker', $data) && authUid($site, ['PHPSESSID' => $anonymousId]) === null, 'The restore kept data of the anonymous session: ' . implode(', ', array_keys($data)));
    authQuiet($site, 'The restore into an anonymous session');
    echo "PASS: a restore starts from an empty session\n";

    $tampered = [$cookieName => $remembered[$cookieName] . 'x'];
    $response = $site->request('/user.php', $tampered);
    authCheck(authUid($site, $tampered) === null && !isset($tampered[$cookieName]), 'A tampered remember-me cookie was not refused and removed: ' . $response['headers']);
    authQuiet($site, 'The tampered cookie');
    echo "PASS: a tampered remember-me cookie is removed\n";

    // A key that cannot be read refuses nobody: the cookie waits for it.
    $keyFiles = glob($site->temp . '/data/data/*-key-rememberme.php');
    authCheck(count($keyFiles) === 1, 'Expected one remember-me key file: ' . implode(', ', $keyFiles));
    $keyFile = $keyFiles[0];
    $keyBytes = (string) file_get_contents($keyFile);
    unlink($keyFile);
    mkdir($keyFile);
    authAfterKeyFileChange();
    $waiting = [$cookieName => $remembered[$cookieName]];
    $response = $site->request('/user.php', $waiting);
    authCheck(authUid($site, $waiting) === null && ($waiting[$cookieName] ?? '') === $remembered[$cookieName], 'An unreadable key removed the remember-me cookie: ' . $response['headers']);
    $problems = $site->newProblems();
    authCheck(count($problems) === 1 && str_contains($problems[0], 'Remember-me signing key: no signing bytes'), 'An unreadable key was not reported once: ' . implode(' | ', $problems));
    rmdir($keyFile);
    file_put_contents($keyFile, $keyBytes);
    authAfterKeyFileChange();
    $response = $site->request('/user.php', $waiting);
    authCheck(authUid($site, $waiting) === 1, 'The kept cookie did not restore once the key was readable: ' . $response['headers']);
    authQuiet($site, 'The restore after the key returned');
    echo "PASS: an unreadable key keeps the remember-me cookie\n";

    // A damaged key is replaced once; cookies signed with it are refused.
    file_put_contents($keyFile, '');
    // Older than opcache.file_update_protection, so a server with OPcache caches
    // the damaged copy, and the repair must not read that copy back.
    touch($keyFile, time() - 60);
    authAfterKeyFileChange();
    $damaged = [$cookieName => $remembered[$cookieName]];
    $response = $site->request('/user.php', $damaged);
    authCheck(authUid($site, $damaged) === null && !isset($damaged[$cookieName]), 'A cookie signed with the replaced key was not refused and removed: ' . $response['headers']);
    $problems = $site->newProblems();
    authCheck(count($problems) === 1 && str_contains($problems[0], 'NOTICE') && str_contains($problems[0], 'has been replaced'), 'The replaced key was not reported once: ' . implode(' | ', $problems));
    authCheck(preg_match('/^[0-9a-f]{64,}$/D', (string) include $keyFile) === 1, 'The damaged key file was not replaced with a valid key');
    $fresh = [];
    authSignIn($site, $fresh, true);
    $again = [$cookieName => $fresh[$cookieName] ?? ''];
    $response = $site->request('/user.php', $again);
    authCheck(authUid($site, $again) === 1, 'A cookie signed with the replacement key did not restore: ' . $response['headers']);
    authQuiet($site, 'The replacement key');
    echo "PASS: a damaged key is replaced once\n";

    $site->setModuleActive('profile', true);
    $profile = [];
    $response = authSignIn($site, $profile, true, '/modules/profile/user.php');
    authCheck(authUid($site, $profile) === 1 && isset($profile[$cookieName]), 'Sign-in through Profile with "remember me" failed: ' . $response['headers']);
    authConfirmedSignOut($site, $profile, '/modules/profile/user.php?op=logout', $cookieName, 'Profile sign-out');
    authQuiet($site, 'Profile sign-out');
    echo "PASS: Profile sign-in, and sign-out that ends the session only on a confirmed POST\n";

    $core = [];
    authSignIn($site, $core, true);
    // Profile redirects the core link to its own route, which asks for confirmation.
    authConfirmedSignOut($site, $core, '/user.php?op=logout', $cookieName, 'Core sign-out link with Profile on');
    // A theme's own form may post the confirmation to core user.php. Profile
    // must not redirect that POST: the redirect would drop its body and token.
    $themed = [];
    authSignIn($site, $themed, true);
    authConfirmedSignOut($site, $themed, '/user.php?op=logout', $cookieName, 'Confirmation posted to core user.php with Profile on', '/user.php');
    authQuiet($site, 'Core sign-out with Profile on');
    echo "PASS: core sign-out link, and a confirmation posted to core user.php, with Profile on\n";

    authVisitorSignOut($site, '/user.php?op=logout', 'Core sign-out link for a visitor with Profile on');
    authVisitorSignOut($site, '/modules/profile/user.php?op=logout', 'Profile sign-out link for a visitor');
    authQuiet($site, 'Sign-out links for a visitor with Profile on');
    echo "PASS: a visitor following either sign-out link with Profile on goes home\n";

    // Remember-me disabled: the cookie name is empty, and setcookie() refuses an empty name.
    $site->db()->execute_query("UPDATE `{$site->prefix}_config` SET conf_value='' WHERE conf_modid=0 AND conf_name='usercookie'");
    $site->setModuleActive('profile', false);
    $off = [];
    $response = authSignIn($site, $off, true);
    authCheck(authUid($site, $off) === 1 && authCookies($response, $cookieName) === [], 'With remember-me disabled, sign-in failed or wrote a remember-me cookie: ' . $response['headers']);
    $sessionId = $off['PHPSESSID'];
    // A cookie that restores with remember-me on (signed with the replacement key).
    $leftover = [$cookieName => $fresh[$cookieName]];
    $response = $site->request('/user.php', $leftover);
    authCheck(authUid($site, $leftover) === null && authCookies($response, $cookieName) === [] && ($leftover[$cookieName] ?? null) === $fresh[$cookieName], 'With remember-me disabled, an old cookie signed in or was touched: ' . $response['headers']);
    authCheck(authSignOut($site, $off, '/user.php?op=logout'), 'With remember-me disabled, sign-out did not ask for confirmation');
    authCheck(authUid($site, $off) === null && authUid($site, ['PHPSESSID' => $sessionId]) === null, 'With remember-me disabled, sign-out did not end the session');
    authQuiet($site, 'Remember-me disabled');
    echo "PASS: sign-in, an old cookie and sign-out with remember-me disabled\n";
} catch (Throwable $e) {
    $status = 1;
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, substr($site->serverLog(), -6000));
} finally {
    $site->stop();
}
exit($status);
