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
    $page = $site->request($path, $jar);
    for ($hops = 0; $page['location'] !== null; ++$hops) {
        authCheck($hops < 3, 'Sign-out redirects did not end: ' . $page['location']);
        $path = authResolve($site, $path, $page['location']);
        $page = $site->request($path, $jar);
    }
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
    return array_values(array_filter($response['cookies'], static fn ($cookie) => $cookie['name'] === $name && !$cookie['deleted']));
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

    authSignOut($site, $restored, '/user.php?op=logout');
    authSignedOut($site, $restored, $sessionId, $cookieName, 'Core sign-out');
    $site->request('/user.php', $restored);
    authCheck(authUid($site, $restored) === null, 'The signed-out client was signed in again');
    authQuiet($site, 'Core sign-out');
    echo "PASS: core sign-out with Profile off\n";

    $site->setModuleActive('profile', true);
    $profile = [];
    $response = authSignIn($site, $profile, true, '/modules/profile/user.php');
    authCheck(authUid($site, $profile) === 1 && isset($profile[$cookieName]), 'Sign-in through Profile with "remember me" failed: ' . $response['headers']);
    $sessionId = $profile['PHPSESSID'];
    $page = $site->request('/modules/profile/user.php?op=logout', $profile);
    $form = authTokenForm($page);
    authCheck($form !== null && authUid($site, $profile) === 1, 'Profile sign-out did not ask for confirmation: ' . substr(strip_tags($page['body']), 0, 500));
    $tokenless = array_filter($form['fields'], static fn ($name) => !str_starts_with($name, 'XOOPS_TOKEN'), ARRAY_FILTER_USE_KEY);
    $page = $site->request('/modules/profile/user.php', $profile, $tokenless);
    authCheck(authUid($site, $profile) === 1 && isset($profile[$cookieName]), 'A confirmation without its token signed the account out');
    $form = authTokenForm($page);
    authCheck($form !== null, 'The refused confirmation did not ask again');
    $site->request(authResolve($site, '/modules/profile/user.php', $form['action']), $profile, $form['fields']);
    authSignedOut($site, $profile, $sessionId, $cookieName, 'The confirmed Profile sign-out');
    authQuiet($site, 'Profile sign-out');
    echo "PASS: Profile sign-in, and sign-out whose confirmation token round-trips\n";

    $core = [];
    authSignIn($site, $core, true);
    authCheck(authUid($site, $core) === 1 && isset($core[$cookieName]), 'Core sign-in with Profile on failed');
    $sessionId = $core['PHPSESSID'];
    // Profile redirects the core link to its own route, which asks for confirmation.
    authCheck(authSignOut($site, $core, '/user.php?op=logout'), 'With Profile on, the core sign-out link did not reach a confirmation');
    authSignedOut($site, $core, $sessionId, $cookieName, 'Core sign-out link with Profile on');
    authQuiet($site, 'Core sign-out with Profile on');
    echo "PASS: core sign-out link with Profile on\n";
} catch (Throwable $e) {
    $status = 1;
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, substr($site->serverLog(), -6000));
} finally {
    $site->stop();
}
exit($status);
