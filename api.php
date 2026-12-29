<?php
/**
 * api.php - Grape Calendar backend API
 *
 * Tech constraints:
 *  - PHP 8.x procedural
 *  - MariaDB/MySQL via PDO
 *  - JSON request bodies (Content-Type: application/json)
 *
 * This file implements:
 *  - CSRF protection (session-based token)
 *  - Security headers
 *  - Basic per-IP rate limiting using api_rate_limit
 *  - Accounts: sign in with Google, Facebook or a passkey (includes/accounts.php, oauth.php)
 *  - Claiming old PIN names and Hubs once, with escalating lockout (includes/lockout.php)
 *  - Calendar and availability CRUD endpoints
 */

declare(strict_types=1);

// -------------------------
// CORS (same-origin safe default)
// -------------------------
// This app is designed for same-origin use. We reply to OPTIONS for dev tooling.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET,POST,OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Access-Grant');
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

// -------------------------
// Security headers
// -------------------------
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
header('Cache-Control: no-store');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// -------------------------
// Helpers (includes/)
// -------------------------
require_once __DIR__ . '/includes/http.php';
require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/sessions.php';
require_once __DIR__ . '/includes/hubs.php';
require_once __DIR__ . '/includes/webauthn.php';
require_once __DIR__ . '/includes/lockout.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/oauth.php';
require_once __DIR__ . '/includes/access.php';
require_once __DIR__ . '/includes/booking.php';
require_once __DIR__ . '/includes/members.php';
require_once __DIR__ . '/includes/reports.php';
require_once __DIR__ . '/includes/app_link.php';
require_once __DIR__ . '/includes/plans.php';
require_once __DIR__ . '/includes/export.php';
require_once __DIR__ . '/includes/db_backup.php';

// -------------------------
// Main routing
// -------------------------
$action = requireAction();
$config = requireConfig();
initClientIpTrust($config);
$pdo = pdo($config);

// Decode JSON bodies into $_POST-compatible array
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $json = readJsonBody();
    if (!empty($json)) {
        foreach ($json as $k => $v) {
            $_POST[$k] = $v;
        }
    }
}

// Rate limit all requests (safe even for GET)
try {
    enforceRateLimit($pdo, (int)($config['rate_limit']['per_minute'] ?? 120));
} catch (Throwable $e) {
    logSecurityEvent('RATE_LIMIT_ERROR', [
        'error' => $e->getMessage(),
        'action' => $action,
    ]);
    // Fail closed for auth/write POSTs when the DB limiter is unavailable.
    if (isSensitivePostAction($action)) {
        respond(503, [
            'status' => 'error',
            'message' => 'Service temporarily unavailable. Try again shortly.',
        ]);
    }
}

// Calendars and Hubs are for signed-in accounts only (includes/accounts.php)
accountGate($pdo, $action);

// Access emoji: calendars and Hubs with an emoji need a grant (includes/access.php)
accessGate($pdo, $config, $action);

// Blocked people (includes/members.php)
membersGate($pdo, $action);

// Finished calendars are view only (includes/data.php)
calendarFinishedGate($pdo, $action);

// CSRF token endpoint
if ($action === 'csrf_token' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    respond(200, ['status' => 'success', 'csrf_token' => generateCsrfToken()]);
}

// -------------------------
// Android app sign-in handoff (includes/app_link.php)
// -------------------------

// Signed in on the website: mint a one-time code the app can redeem.
if ($action === 'account_app_link_mint' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo, false);
    enforceActionRateLimit($pdo, clientIp(), 'alm' . gmdate('YmdH'), 20, 'Too many sign-in links. Try again shortly.');
    $code = appLinkMint($pdo, (int)$acct['id']);
    logSecurityEvent('APP_LINK_MINTED', ['account_id' => (int)$acct['id']]);
    respond(200, ['status' => 'success', 'code' => $code, 'expires_in' => APP_LINK_TTL]);
}

// The app calls this while signed out: trade the code for a session token.
if ($action === 'account_app_link_exchange' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    enforceActionRateLimit($pdo, clientIp(), 'alx' . gmdate('YmdH'), 60, 'Too many attempts. Try again shortly.');
    $token = appLinkExchange($pdo, trim((string)($_POST['code'] ?? '')));
    if ($token === null) {
        respond(400, ['status' => 'error', 'code' => 'APP_LINK_INVALID', 'message' => 'That sign-in code is invalid or has expired. Ask the browser for a new one.']);
    }
    logSecurityEvent('APP_LINK_REDEEMED', []);
    respond(200, ['status' => 'success', 'token' => $token]);
}

// Diagnostic endpoint (disabled by default)
if ($action === 'diag' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (getenv('GRAPE_DIAG_ENABLED') !== '1') {
        respond(404, ['status' => 'error', 'message' => 'Unknown action']);
    }
    $payload = [
        'status' => 'success',
        'php_version' => PHP_VERSION,
        'timestamp' => gmdate('c'),
        'db_connect' => 'OK',
    ];
    try {
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        $payload['db_connect'] = 'FAILED';
    }
    respond(200, $payload);
}

// -------------------------
// Accounts (includes/accounts.php, includes/oauth.php)
// -------------------------

// Who is signed in, and which sign-in methods this site offers. Works when signed out.
if ($action === 'account_me' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $ready = accountsTablesReady($pdo);
    $acct = $ready ? accountCurrent($pdo) : null;
    respond(200, [
        'status' => 'success',
        'available' => $ready,
        'signed_in' => $acct !== null,
        'needs_setup' => $acct !== null && $acct['needs_setup'],
        'username' => $acct['username'] ?? null,
        'display_name' => $acct['display_name'] ?? null,
        // Test users have no sign-in method of their own, so being signed in as one means the
        // admin opened it from the panel. Pages use this to show the "return" banner.
        'is_test_user' => $acct !== null && accountIsAdminCreated($pdo, (int)$acct['id']),
        'methods' => [
            'google' => oauthProviderEnabled($config, 'google'),
            'facebook' => oauthProviderEnabled($config, 'facebook'),
            'passkey' => $ready,
        ],
    ]);
}

// Change the profile name used on calendars. The private username is fixed at sign-up.
if ($action === 'account_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo, false);
    enforceActionRateLimit($pdo, clientIp(), 'acu' . gmdate('YmdHi'), 20, 'Too many changes. Try again shortly.');

    $displayName = null;
    if (array_key_exists('display_name', $_POST)) {
        $displayName = accountNormaliseName($_POST['display_name']);
        if ($displayName === null) {
            respond(400, ['status' => 'error', 'code' => 'NAME_INVALID', 'message' => "Names use letters, numbers, spaces, ' or - (up to 32)."]);
        }
        if ($displayName === $acct['display_name']) $displayName = null;
    }
    if ($acct['display_name'] === null && $displayName === null) {
        respond(400, ['status' => 'error', 'message' => 'Choose a name for your calendars.']);
    }

    $result = accountUpdateProfile($pdo, $acct['id'], $displayName);
    $GLOBALS['_wruf_account_loaded'] = false;
    $now = accountCurrent($pdo);
    respond(200, [
        'status' => 'success',
        'username' => $now['username'] ?? null,
        'display_name' => $now['display_name'] ?? null,
        'renamed' => $result['renamed'],
        'conflicts' => $result['conflicts'],
    ]);
}

if ($action === 'account_logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    accountLogout($pdo);
    respond(200, ['status' => 'success']);
}

// Sign-in methods on the account (Google, Facebook, passkeys)
if ($action === 'account_methods' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $acct = requireAccount($pdo, false);
    respond(200, ['status' => 'success', 'methods' => accountMethods($pdo, $acct['id'])]);
}

if ($action === 'account_remove_method' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo, false);
    $type = (string)($_POST['type'] ?? '');
    $removed = accountRemoveMethod($pdo, $acct['id'], $type, (string)($_POST['id'] ?? ''));
    if ($removed) logSecurityEvent('ACCOUNT_METHOD_REMOVED', ['account_id' => $acct['id'], 'type' => $type]);
    respond(200, ['status' => 'success', 'removed' => $removed, 'methods' => accountMethods($pdo, $acct['id'])]);
}

// Free limits, what is on sale and what this account has. Works when signed out.
if ($action === 'account_plan' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $acct = accountsTablesReady($pdo) ? accountCurrent($pdo) : null;
    respond(200, ['status' => 'success'] + planPublicInfo($pdo, $config, $acct));
}

if ($action === 'account_purchases' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $acct = requireAccount($pdo);
    respond(200, ['status' => 'success', 'purchases' => planPurchases($pdo, (int)$acct['id'])]);
}

// Stripe reports a payment. No sign-in or CSRF token: Stripe signs the body instead. Purchases are
// honoured even while paid.enabled is false, because the buyer has already paid.
if ($action === 'stripe_webhook' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = (string)file_get_contents('php://input');
    $secret = plansConfig($config)['webhook_secret'];
    if (!stripeSignatureValid($body, (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret, time())) {
        logSecurityEvent('STRIPE_SIGNATURE_REFUSED');
        respond(400, ['status' => 'error', 'message' => 'Invalid signature']);
    }
    if (!plansTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Not ready']);
    $event = json_decode($body, true);
    $session = is_array($event) ? ($event['data']['object'] ?? null) : null;
    $result = 'ignored';
    if (is_array($session) && in_array($event['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
        $result = planRecordCheckout($pdo, $config, $session);
    }
    respond(200, ['status' => 'success', 'result' => $result]);
}

// Calendars and Hubs for the profile page
if ($action === 'account_memberships' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $acct = requireAccount($pdo);
    $list = accountMemberships($pdo, $acct['id']);
    $export = exportAccess($pdo, $config, (int)$acct['id']);
    foreach ($list['calendars'] as &$item) {
        if ($item['role'] === 'admin') $item['can_export'] = $export['all'] || isset($export['tokens'][$item['token']]);
    }
    unset($item);
    foreach ($list['hubs'] as &$hub) {
        if ($hub['is_organiser']) {
            $hub['can_export'] = false;
            foreach ($list['calendars'] as $c) {
                if (!empty($c['can_export']) && ($c['hub']['token'] ?? null) === $hub['token']) $hub['can_export'] = true;
            }
        }
    }
    unset($hub);
    respond(200, ['status' => 'success', 'can_export' => $export['any']] + $list);
}

// Download results as CSV (organiser). See includes/export.php.
if ($action === 'export_results' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    enforceActionRateLimit($pdo, 'x' . (int)$acct['id'], 'exp' . gmdate('YmdH'), 30, 'Too many exports. Try again later.');
    respond(200, ['status' => 'success'] + exportBuild($pdo, $config, (int)$acct['id'], $_POST));
}

// Delete a Hub you organise. Its calendars are detached and keep working at their own links.
if ($action === 'account_delete_hub' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $grp = getGroupByToken($pdo, requireGroupTokenParam());
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$grp['id'];
    if ((int)($grp['organiser_account_id'] ?? 0) !== (int)$acct['id']) {
        respond(403, ['status' => 'error', 'message' => 'Only the Hub organiser can delete this Hub.']);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE calendars SET group_id = NULL WHERE group_id = :gid')->execute([':gid' => $groupId]);
        $pdo->prepare('DELETE FROM account_hubs WHERE group_id = :gid')->execute([':gid' => $groupId]);
        $pdo->prepare("DELETE FROM account_access WHERE kind = 'group' AND subject_id = :gid")->execute([':gid' => $groupId]);
        if (accessTablesReady($pdo)) {
            $pdo->prepare("DELETE FROM access_grants WHERE kind = 'group' AND subject_id = :gid")->execute([':gid' => $groupId]);
            $pdo->prepare("DELETE FROM access_attempts WHERE kind = 'group' AND subject_id = :gid")->execute([':gid' => $groupId]);
        }
        $pdo->prepare('DELETE FROM `groups` WHERE id = :gid')->execute([':gid' => $groupId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    logSecurityEvent('HUB_DELETED', ['group_id' => $groupId, 'account_id' => $acct['id']]);
    respond(200, ['status' => 'success']);
}

// Leave a calendar: remove your own name and every choice you made there. The link keeps working,
// so opening it again joins you back with an empty calendar.
if ($action === 'account_leave_calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $cal = accessCalendarRow($pdo, requireToken());
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);

    $calId = (int)$cal['id'];
    $mine = accountCalendarUser($pdo, $calId, $acct['id']);
    if ($mine === null) respond(404, ['status' => 'error', 'message' => 'You are not on this calendar.']);
    if ($mine['role'] === 'admin') {
        respond(403, ['status' => 'error', 'message' => 'You organise this calendar, so delete it instead of leaving it.']);
    }

    // Remove their choices explicitly, then their name. The FK cascades this too, but leaving
    // the DELETE here keeps the promise honest on a schema without that constraint.
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM availability WHERE calendar_id = :cid AND user_id = :uid")
            ->execute([':cid' => $calId, ':uid' => $mine['id']]);
        $pdo->prepare("DELETE FROM users WHERE id = :uid AND calendar_id = :cid")
            ->execute([':uid' => $mine['id'], ':cid' => $calId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    logSecurityEvent('CALENDAR_LEFT', ['calendar_id' => $calId, 'account_id' => $acct['id']]);
    respond(200, ['status' => 'success']);
}

// Delete a calendar you organise, for everyone. Cascades to its names, answers and access grants.
if ($action === 'account_delete_calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $cal = accessCalendarRow($pdo, requireToken());
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);

    $calId = (int)$cal['id'];
    $mine = accountCalendarUser($pdo, $calId, $acct['id']);
    if ($mine === null || $mine['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can delete this calendar.']);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM calendars WHERE id = :cid")->execute([':cid' => $calId]);
        // Reports between this calendar's members die with it; reports about its organiser stay,
        // so deleting a calendar can never erase a complaint about the person who deleted it.
        reportsDeleteForCalendar($pdo, $calId);
        // Calendar grants outlive the row unless removed, and would match a future calendar id.
        // requireAccount() has already confirmed the accounts tables (account_access included).
        $pdo->prepare("DELETE FROM account_access WHERE kind = 'calendar' AND subject_id = :cid")
            ->execute([':cid' => $calId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    logSecurityEvent('CALENDAR_DELETED', ['calendar_id' => $calId, 'account_id' => $acct['id']]);
    respond(200, ['status' => 'success']);
}

// What deleting the account would remove
if ($action === 'account_delete_preview' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $acct = requireAccount($pdo, false);
    respond(200, ['status' => 'success'] + accountDeletionSummary($pdo, $acct['id']));
}

// Delete the account and everything it owns. Confirmed by typing the username.
if ($action === 'account_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo, false);
    $typed = strtolower(trim((string)($_POST['confirm'] ?? '')));
    if ($acct['username'] !== null && !hash_equals($acct['username'], $typed)) {
        respond(400, ['status' => 'error', 'code' => 'CONFIRM_MISMATCH', 'message' => 'Type your username to confirm.']);
    }
    accountDelete($pdo, $acct['id']);
    accountLogout($pdo);
    logSecurityEvent('ACCOUNT_DELETED', ['account_id' => $acct['id']]);
    respond(200, ['status' => 'success']);
}

// Passkeys: create an account with one (signup), add one to the signed-in account (add),
// or sign in with one without typing anything (login).
if (str_starts_with($action, 'account_passkey_') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    accountRequireTables($pdo);
    $ip = clientIp();
    $minute = gmdate('YmdHi');

    if ($action === 'account_passkey_signup_begin') {
        enforceActionRateLimit($pdo, $ip, 'aps' . gmdate('YmdH'), 10, 'Too many new accounts from here. Try again later.');
        startSecureSession();
        $pending = (int)($_SESSION['wruf_pending_account'] ?? 0);
        if ($pending <= 0 || !accountNeedsSetup($pdo, $pending) || accountMethods($pdo, $pending)) {
            $pending = accountCreate($pdo);
            $_SESSION['wruf_pending_account'] = $pending;
        }
        $subject = webauthnAccountSubject($pending, 'When RU Free account');
        respond(200, ['status' => 'success', 'publicKey' => webauthnRegisterOptions($pdo, $config, $subject)]);
    }

    if ($action === 'account_passkey_signup_finish') {
        enforceActionRateLimit($pdo, $ip, 'apr' . $minute, 20, 'Too many attempts. Try again shortly.');
        startSecureSession();
        $pending = (int)($_SESSION['wruf_pending_account'] ?? 0);
        $cred = $_POST['credential'] ?? null;
        if ($pending <= 0 || !is_array($cred)) respond(400, ['status' => 'error', 'message' => 'Request expired. Please try again.']);
        webauthnRegisterFinish($pdo, $config, webauthnAccountSubject($pending), $cred, $_POST['device_label'] ?? null);
        unset($_SESSION['wruf_pending_account']);
        accountCreateSession($pdo, $pending);
        logSecurityEvent('ACCOUNT_CREATED', ['account_id' => $pending, 'provider' => 'passkey']);
        respond(200, ['status' => 'success', 'needs_setup' => true]);
    }

    if ($action === 'account_passkey_add_begin') {
        $acct = requireAccount($pdo, false);
        enforceActionRateLimit($pdo, $ip, 'apr' . $minute, 20, 'Too many attempts. Try again shortly.');
        $subject = webauthnAccountSubject($acct['id'], (string)($acct['username'] ?? 'When RU Free account'));
        respond(200, ['status' => 'success', 'publicKey' => webauthnRegisterOptions($pdo, $config, $subject)]);
    }

    if ($action === 'account_passkey_add_finish') {
        $acct = requireAccount($pdo, false);
        enforceActionRateLimit($pdo, $ip, 'apr' . $minute, 20, 'Too many attempts. Try again shortly.');
        $cred = $_POST['credential'] ?? null;
        if (!is_array($cred)) respond(400, ['status' => 'error', 'message' => 'Invalid request']);
        webauthnRegisterFinish($pdo, $config, webauthnAccountSubject($acct['id']), $cred, $_POST['device_label'] ?? null);
        logSecurityEvent('ACCOUNT_METHOD_LINKED', ['account_id' => $acct['id'], 'provider' => 'passkey']);
        respond(200, ['status' => 'success', 'methods' => accountMethods($pdo, $acct['id'])]);
    }

    if ($action === 'account_passkey_login_begin') {
        enforceActionRateLimit($pdo, $ip, 'apl' . $minute, 30, 'Too many attempts. Try again shortly.');
        respond(200, ['status' => 'success', 'publicKey' => webauthnDiscoverOptions($config)]);
    }

    if ($action === 'account_passkey_login_finish') {
        enforceActionRateLimit($pdo, $ip, 'apl' . $minute, 30, 'Too many attempts. Try again shortly.');
        $cred = $_POST['credential'] ?? null;
        if (!is_array($cred)) respond(400, ['status' => 'error', 'message' => 'Invalid request']);
        $accountId = webauthnDiscoverFinish($pdo, $config, $cred);
        accountCreateSession($pdo, $accountId);
        logSecurityEvent('ACCOUNT_SIGNIN', ['account_id' => $accountId, 'provider' => 'passkey']);
        respond(200, ['status' => 'success', 'needs_setup' => accountNeedsSetup($pdo, $accountId)]);
    }
}

// Start Google / Facebook sign-in (mode=link adds it to the signed-in account). Browser navigation.
if ($action === 'oauth_start' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $provider = (string)($_GET['provider'] ?? '');
    $mode = (string)($_GET['mode'] ?? 'login') === 'link' ? 'link' : 'login';
    $return = oauthCleanReturn($_GET['return'] ?? null);
    if (!in_array($provider, OAUTH_PROVIDERS, true) || !oauthProviderEnabled($config, $provider) || !accountsTablesReady($pdo)) {
        oauthFinish($return, 'unavailable');
    }
    enforceActionRateLimit($pdo, clientIp(), 'oas' . gmdate('YmdHi'), 20, 'Too many attempts. Try again shortly.');
    if ($mode === 'link' && accountCurrent($pdo) === null) {
        oauthFinish(oauthAccountPage($config), 'expired');
    }
    header('Cache-Control: no-store');
    header('Location: ' . oauthAuthorizeUrl($config, $provider, $mode, $return), true, 302);
    exit;
}

// Google / Facebook redirect back here
if (($action === 'oauth_google' || $action === 'oauth_facebook') && $_SERVER['REQUEST_METHOD'] === 'GET') {
    accountRequireTables($pdo);
    $provider = substr($action, 6);
    if (!oauthProviderEnabled($config, $provider)) oauthFinish(oauthAccountPage($config), 'unavailable');
    enforceActionRateLimit($pdo, clientIp(), 'oac' . gmdate('YmdHi'), 20, 'Too many attempts. Try again shortly.');
    oauthHandleCallback($pdo, $config, $provider);
}

// -------------------------
// Access emoji
// -------------------------

// Check a picked emoji for ?c= or ?g= and issue a 30-day grant
if ($action === 'access_check' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    accessHandleCheck($pdo, $config);
}

/**
 * Organiser view of the emoji setting: the calendar organiser (?c=) or the Hub organiser (?g=).
 */
if ($action === 'access_settings' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!accessTablesReady($pdo)) {
        respond(200, ['status' => 'success', 'available' => false, 'emoji' => null, 'hub_emoji' => false]);
    }
    if (isset($_GET['c'])) {
        $row = accessCalendarRow($pdo, requireToken());
        if (!$row) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
        $session = requireSession($pdo, (int)$row['id']);
        if ($session['role'] !== 'admin') {
            respond(403, ['status' => 'error', 'message' => 'Only the organiser can change settings']);
        }
        respond(200, [
            'status' => 'success',
            'available' => true,
            'emoji' => $row['access_emoji'] !== null ? (int)$row['access_emoji'] : null,
            'hub_emoji' => !empty($row['group_id']) && $row['group_emoji'] !== null,
        ]);
    }
    $row = accessGroupRow($pdo, requireGroupTokenParam());
    if (!$row) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    requireGroupOrganiserSession($pdo, (int)$row['id']);
    respond(200, [
        'status' => 'success',
        'available' => true,
        'emoji' => $row['access_emoji'] !== null ? (int)$row['access_emoji'] : null,
        'hub_emoji' => false,
    ]);
}

// Set or remove a calendar's emoji (calendar organiser). Existing grants stop working.
if ($action === 'set_access_emoji' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!accessTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Access emoji is not available yet']);
    $row = accessCalendarRow($pdo, requireToken());
    if (!$row) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$row['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can change settings']);
    }
    $emoji = accessEmojiValue($_POST['emoji'] ?? null);
    if ($emoji === false) respond(400, ['status' => 'error', 'message' => 'Invalid emoji']);

    accessSetEmoji($pdo, 'calendar', $calId, $emoji);
    logSecurityEvent('ACCESS_EMOJI_CHANGED', ['calendar_id' => $calId, 'enabled' => $emoji !== null]);

    $row['access_emoji'] = $emoji;
    $req = accessRequirementForCalendar($row);
    $payload = ['status' => 'success', 'emoji' => $emoji, 'access' => accessPublicInfo($pdo, $req)];
    if ($req !== null) {
        $payload += accessGrantIssue($pdo, $req['kind'], $req['id'], accessConfig($config)['grant_days']);
    }
    respond(200, $payload);
}

// Set or remove a Hub's emoji (Hub organiser). Existing Hub grants stop working.
if ($action === 'set_group_access_emoji' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!accessTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Access emoji is not available yet']);
    $row = accessGroupRow($pdo, requireGroupTokenParam());
    if (!$row) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$row['id'];
    requireGroupOrganiserSession($pdo, $groupId);
    $emoji = accessEmojiValue($_POST['emoji'] ?? null);
    if ($emoji === false) respond(400, ['status' => 'error', 'message' => 'Invalid emoji']);

    accessSetEmoji($pdo, 'group', $groupId, $emoji);
    touchGroupActivity($pdo, $groupId);
    logSecurityEvent('ACCESS_EMOJI_CHANGED', ['group_id' => $groupId, 'enabled' => $emoji !== null]);

    $payload = ['status' => 'success', 'emoji' => $emoji];
    if ($emoji !== null) {
        $payload += accessGrantIssue($pdo, 'group', $groupId, accessConfig($config)['grant_days']);
    }
    respond(200, $payload);
}

/**
 * Who may add calendars to this Hub (Hub organiser): everyone with the link, or the organiser
 * alone. Off by default, so a Hub is closed to strangers until its organiser opts in.
 */
if ($action === 'set_group_add_policy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!hubAddPolicyColumnReady($pdo)) {
        respond(503, ['status' => 'error', 'message' => 'This setting is not available yet']);
    }
    $grp = getGroupByToken($pdo, requireGroupTokenParam());
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$grp['id'];
    requireGroupOrganiserSession($pdo, $groupId);

    $allow = !empty($_POST['allow']) ? 1 : 0;
    $pdo->prepare("UPDATE `groups` SET allow_member_calendars = :a WHERE id = :id")
        ->execute([':a' => $allow, ':id' => $groupId]);
    touchGroupActivity($pdo, $groupId);
    logSecurityEvent('HUB_ADD_POLICY_CHANGED', ['group_id' => $groupId, 'allow_member_calendars' => $allow]);

    respond(200, ['status' => 'success', 'allow_member_calendars' => $allow === 1]);
}

/**
 * Rename this Hub (Hub organiser). Uses the same title rules as calendars and Hub creation:
 * one line, angle brackets stripped, 80 characters at most. An empty name is refused.
 */
if ($action === 'set_group_title' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $grp = getGroupByToken($pdo, requireGroupTokenParam());
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$grp['id'];
    requireGroupOrganiserSession($pdo, $groupId);

    $title = normaliseTitle($_POST['title'] ?? null);
    if ($title === null) {
        respond(400, ['status' => 'error', 'message' => 'Enter a name for this Hub']);
    }

    $pdo->prepare("UPDATE `groups` SET title = :t WHERE id = :id")
        ->execute([':t' => $title, ':id' => $groupId]);
    touchGroupActivity($pdo, $groupId);
    logSecurityEvent('HUB_RENAMED', ['group_id' => $groupId]);

    respond(200, ['status' => 'success', 'title' => $title]);
}

/**
 * One person, one decision (calendar organiser): block or unblock, delete, and/or report to the
 * super admin. The page sends whichever were chosen together, and they are applied in a fixed
 * order: the report first (it needs the name and account that a delete removes), then the block,
 * then the delete. Block is reversible and keeps the answers; delete is permanent.
 */
if ($action === 'manage_calendar_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!membersTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Managing people is not available yet']);
    $stmtC = $pdo->prepare("SELECT id, title FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can manage people']);
    }

    $userId = (int)($_POST['user_id'] ?? 0);
    if ($userId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid user ID']);
    if ($userId === (int)$session['user_id']) {
        respond(400, ['status' => 'error', 'message' => 'That is you. Use Reset Mine instead.']);
    }

    // The person, with the name and account a report needs while they still exist
    $stmt = $pdo->prepare(
        "SELECT id, role, account_id, display_name, blocked
         FROM users WHERE id = :uid AND calendar_id = :cid LIMIT 1"
    );
    $stmt->execute([':uid' => $userId, ':cid' => $calId]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$person) respond(404, ['status' => 'error', 'message' => 'Person not found']);
    if ((string)$person['role'] === 'admin') {
        respond(403, ['status' => 'error', 'message' => 'The organiser cannot be changed here']);
    }

    $blocked = (int)$person['blocked'] === 1;
    $wantsBlock = array_key_exists('blocked', $_POST) ? (!empty($_POST['blocked']) ? 1 : 0) : null;
    $wantsDelete = !empty($_POST['delete']);
    if ($wantsBlock === null && !$wantsDelete) {
        respond(400, ['status' => 'error', 'message' => 'Choose something to change.']);
    }

    // 1. Report, while the person's name and account are still on this calendar
    $reportId = null;
    $reason = (string)($_POST['report_reason'] ?? '');
    if ($reason !== '') {
        if (!reportsTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Reporting is not available yet']);
        if (!reportReasonValid($reason)) {
            respond(400, ['status' => 'error', 'message' => 'Choose a reason for the report.']);
        }
        // The organiser's own name here is the report's "reported by", never their username
        $stmtMe = $pdo->prepare("SELECT display_name FROM users WHERE id = :uid AND calendar_id = :cid LIMIT 1");
        $stmtMe->execute([':uid' => (int)$session['user_id'], ':cid' => $calId]);
        $reporterName = $stmtMe->fetchColumn();
        $reportId = reportCreate($pdo, [
            'calendar_id' => $calId,
            'user_id' => (int)$person['id'],
            'account_id' => $person['account_id'] !== null ? (int)$person['account_id'] : null,
            'reporter_account_id' => (int)$session['account_id'],
            'reporter_user_id' => (int)$session['user_id'],
            'reporter_name' => $reporterName === false ? null : (string)$reporterName,
            'display_name' => $person['display_name'] !== null ? (string)$person['display_name'] : null,
            'calendar_title' => (string)($cal['title'] ?? ''),
            'target_role' => (string)$person['role'],
            // An organiser's report always goes to the super admin
            'audience' => REPORTS_AUDIENCE_SUPER,
            'reason' => $reason,
            'details' => reportCleanDetails($_POST['report_details'] ?? null),
        ]);
        logSecurityEvent('USER_REPORTED', ['calendar_id' => $calId, 'user_id' => (int)$person['id'], 'report_id' => $reportId, 'reason' => $reason]);
    }

    // 2. Delete (permanent) or 3. block / unblock (reversible). Deleted rows have nothing to block.
    $deleted = false;
    if ($wantsDelete) {
        $pdo->prepare("DELETE FROM users WHERE id = :uid AND calendar_id = :cid")
            ->execute([':uid' => $userId, ':cid' => $calId]);
        $deleted = true;
        logSecurityEvent('ORGANISER_DELETE_USER', [
            'actor_id' => $session['user_id'],
            'target_id' => $userId,
            'target_name' => $person['display_name'],
            'calendar_id' => $calId,
        ]);
    } elseif ($wantsBlock !== null && $wantsBlock !== ($blocked ? 1 : 0)) {
        $pdo->prepare("UPDATE users SET blocked = :b WHERE id = :uid AND calendar_id = :cid AND role <> 'admin'")
            ->execute([':b' => $wantsBlock, ':uid' => $userId, ':cid' => $calId]);
        $blocked = $wantsBlock === 1;
        logSecurityEvent('USER_BLOCKED', ['calendar_id' => $calId, 'user_id' => $userId, 'blocked' => $blocked]);
    }

    calendarTouch($pdo, $calId);

    respond(200, [
        'status' => 'success',
        'blocked' => $blocked,
        'deleted' => $deleted,
        'reported' => $reportId !== null,
        'report_id' => $reportId,
    ]);
}

/**
 * Report someone on this calendar (any member). A report about another member goes to the
 * calendar's organiser; a report about the organiser goes straight to the super admin, because
 * an organiser cannot decide a complaint about themselves. Reporting never blocks, hides or
 * deletes anyone: it only records the report.
 */
if ($action === 'report_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!reportsTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Reporting is not available yet']);
    $stmtC = $pdo->prepare("SELECT id, title FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // A blocked account is refused by membersGate before this action runs
    $session = requireSession($pdo, $calId);
    $userId = (int)($_POST['user_id'] ?? 0);
    if ($userId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid user ID']);
    if ($userId === (int)$session['user_id']) {
        respond(400, ['status' => 'error', 'message' => 'You cannot report yourself.']);
    }

    $stmt = $pdo->prepare(
        "SELECT id, role, account_id, display_name
         FROM users WHERE id = :uid AND calendar_id = :cid LIMIT 1"
    );
    $stmt->execute([':uid' => $userId, ':cid' => $calId]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$person) respond(404, ['status' => 'error', 'message' => 'Person not found']);

    $reason = (string)($_POST['reason'] ?? $_POST['report_reason'] ?? '');
    if (!reportReasonValid($reason)) {
        respond(400, ['status' => 'error', 'message' => 'Choose a reason for the report.']);
    }

    $ip = clientIp();
    enforceActionRateLimit($pdo, $ip, 'rep' . gmdate('YmdH'), 20, 'Too many reports from here. Try again later.');

    $cooldown = max(1, (int)($config['accounts']['report_cooldown_days'] ?? 30));
    $recent = reportRecentId($pdo, $calId, (int)$session['user_id'], $userId, $cooldown);
    if ($recent !== null) {
        respond(409, [
            'status' => 'error',
            'code' => 'ALREADY_REPORTED',
            'message' => 'You already reported this person here. The organiser or the WhenRUFree admin is looking at it.',
        ]);
    }

    $audience = reportAudienceFor((string)$session['role'], (string)$person['role']);

    $stmtMe = $pdo->prepare("SELECT display_name FROM users WHERE id = :uid AND calendar_id = :cid LIMIT 1");
    $stmtMe->execute([':uid' => (int)$session['user_id'], ':cid' => $calId]);
    $reporterName = $stmtMe->fetchColumn();

    $reportId = reportCreate($pdo, [
        'calendar_id' => $calId,
        'user_id' => (int)$person['id'],
        'account_id' => $person['account_id'] !== null ? (int)$person['account_id'] : null,
        'reporter_account_id' => (int)$session['account_id'],
        'reporter_user_id' => (int)$session['user_id'],
        'reporter_name' => $reporterName === false ? null : (string)$reporterName,
        'display_name' => $person['display_name'] !== null ? (string)$person['display_name'] : null,
        'calendar_title' => (string)($cal['title'] ?? ''),
        'target_role' => (string)$person['role'],
        'audience' => $audience,
        'reason' => $reason,
        'details' => reportCleanDetails($_POST['details'] ?? $_POST['report_details'] ?? null),
    ]);

    logSecurityEvent('USER_REPORTED', [
        'calendar_id' => $calId,
        'user_id' => (int)$person['id'],
        'report_id' => $reportId,
        'reason' => $reason,
        'audience' => $audience,
    ]);

    respond(200, [
        'status' => 'success',
        'report_id' => $reportId,
        'audience' => $audience,
        'message' => $audience === REPORTS_AUDIENCE_SUPER
            ? 'Reported to the WhenRUFree admin.'
            : 'Reported to the organiser of this calendar.',
    ]);
}

// Reports waiting for this calendar's organiser (organiser only). No usernames, ever.
if ($action === 'calendar_reports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can see reports']);
    }
    if (!reportsTablesReady($pdo)) {
        respond(200, ['status' => 'success', 'available' => false, 'open' => 0, 'reports' => []]);
    }
    respond(200, [
        'status' => 'success',
        'available' => true,
        'open' => reportsOpenCountForCalendar($pdo, $calId),
        'reasons' => reportReasons(),
        'reports' => reportListForOrganiser($pdo, $calId),
    ]);
}

/**
 * Decide a report only that calendar's organiser can see: dismiss it (silent, nothing is sent
 * to the reporter), block or remove the reported person, or escalate it to the super admin.
 */
if ($action === 'decide_calendar_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!reportsTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Reporting is not available yet']);
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can decide reports']);
    }

    $reportId = (int)($_POST['report_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    if ($reportId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid report ID']);
    if (!in_array($decision, ['dismiss', 'block', 'remove', 'escalate'], true)) {
        respond(400, ['status' => 'error', 'message' => 'Choose what to do with the report.']);
    }

    $report = reportFind($pdo, $reportId);
    if (!$report) respond(404, ['status' => 'error', 'message' => 'Report not found']);
    // A calendar's organiser can only decide its own member-to-member reports
    if ((int)$report['calendar_id'] !== $calId || (string)$report['audience'] !== REPORTS_AUDIENCE_ORGANISER) {
        respond(404, ['status' => 'error', 'message' => 'Report not found']);
    }
    if ((string)$report['status'] !== 'open') {
        respond(409, ['status' => 'error', 'message' => 'That report is already closed']);
    }

    $targetId = $report['user_id'] !== null ? (int)$report['user_id'] : 0;
    $target = null;
    if ($targetId > 0) {
        $stmt = $pdo->prepare(
            "SELECT id, role, display_name FROM users WHERE id = :uid AND calendar_id = :cid LIMIT 1"
        );
        $stmt->execute([':uid' => $targetId, ':cid' => $calId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($decision === 'escalate') {
        reportEscalate($pdo, $reportId);
        logSecurityEvent('REPORT_ESCALATED', ['calendar_id' => $calId, 'report_id' => $reportId]);
        respond(200, ['status' => 'success', 'open' => reportsOpenCountForCalendar($pdo, $calId)]);
    }

    if ($decision === 'dismiss') {
        reportClose($pdo, $reportId, 'dismissed');
        logSecurityEvent('REPORT_DISMISSED', ['calendar_id' => $calId, 'report_id' => $reportId]);
        respond(200, ['status' => 'success', 'open' => reportsOpenCountForCalendar($pdo, $calId)]);
    }

    // block / remove need the person to still be on this calendar
    if ($target === null) {
        respond(410, ['status' => 'error', 'message' => 'That person has already left this calendar. Dismiss the report instead.']);
    }
    if ((string)$target['role'] === 'admin') {
        respond(403, ['status' => 'error', 'message' => 'The organiser cannot be changed here.']);
    }

    if ($decision === 'block') {
        $pdo->prepare("UPDATE users SET blocked = 1 WHERE id = :uid AND calendar_id = :cid AND role <> 'admin'")
            ->execute([':uid' => $targetId, ':cid' => $calId]);
        logSecurityEvent('USER_BLOCKED', ['calendar_id' => $calId, 'user_id' => $targetId, 'blocked' => true]);
    } else {
        $pdo->prepare("DELETE FROM availability WHERE calendar_id = :cid AND user_id = :uid")
            ->execute([':cid' => $calId, ':uid' => $targetId]);
        $pdo->prepare("DELETE FROM users WHERE id = :uid AND calendar_id = :cid")
            ->execute([':uid' => $targetId, ':cid' => $calId]);
        logSecurityEvent('ORGANISER_DELETE_USER', [
            'actor_id' => (int)$session['user_id'],
            'target_id' => $targetId,
            'target_name' => $target['display_name'],
            'calendar_id' => $calId,
        ]);
    }

    reportClose($pdo, $reportId, $decision === 'block' ? 'blocked' : 'removed');
    calendarTouch($pdo, $calId);
    respond(200, ['status' => 'success', 'open' => reportsOpenCountForCalendar($pdo, $calId)]);
}

// Show or hide the organiser's answers as a coloured edge on everyone's slots (calendar organiser)
if ($action === 'set_organiser_marks' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (!organiserMarksColumnReady($pdo)) respond(503, ['status' => 'error', 'message' => 'This setting is not available yet']);
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can change settings']);
    }
    $on = !empty($_POST['on']) ? 1 : 0;
    $pdo->prepare("UPDATE calendars SET show_organiser_marks = :v WHERE id = :id")
        ->execute([':v' => $on, ':id' => $calId]);
    respond(200, ['status' => 'success', 'organiser_marks' => $on === 1]);
}

/**
 * Change a calendar's title and/or move its last date later (calendar organiser). Only the fields
 * sent are changed. The last date never moves earlier, because that could hide answers people have
 * already given, and a decided calendar must be reopened before dates are added.
 */
if ($action === 'update_calendar_details' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $plans = plansEnabled($pdo, $config);
    $stmtC = $pdo->prepare('SELECT id, title, start_date, end_date, chosen_date, chosen_slot'
        . ($plans ? ', group_id, paid_extra' : '') . ' FROM calendars WHERE token = :t');
    $stmtC->execute([':t' => requireToken()]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can change settings']);
    }

    $title = (string)$cal['title'];
    if (array_key_exists('title', $_POST)) {
        $title = is_string($_POST['title']) ? normaliseTitle($_POST['title']) : null;
        if ($title === null) respond(400, ['status' => 'error', 'message' => 'Enter a title for this calendar']);
    }

    $endDate = $cal['end_date'];
    // With plans on, planDecide() below sets the limit instead of Max range
    $maxEnd = calendarMaxEndDate($pdo, $cal['start_date'], $cal['end_date']);
    if (array_key_exists('end_date', $_POST) && $_POST['end_date'] !== $endDate) {
        $newEnd = is_string($_POST['end_date']) ? $_POST['end_date'] : '';
        if ($maxEnd === null) respond(400, ['status' => 'error', 'message' => 'This calendar has no dates to change']);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $newEnd, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            respond(400, ['status' => 'error', 'message' => 'Choose a valid last date']);
        }
        if ($newEnd < $endDate) respond(400, ['status' => 'error', 'message' => 'The last date can only move later']);
        if (!$plans && $newEnd > $maxEnd) respond(400, ['status' => 'error', 'message' => 'That is longer than a calendar can be']);
        if (!empty($cal['chosen_date']) && !empty($cal['chosen_slot'])) {
            respond(409, ['status' => 'error', 'code' => 'CALENDAR_DECIDED', 'message' => 'Reopen the calendar before adding dates']);
        }
        $endDate = $newEnd;
    }

    if (calendarFinished($cal['end_date'])) {
        if ($endDate === $cal['end_date'] || $title !== (string)$cal['title']) respondCalendarFinished();
        if ($endDate < calendarFinishedBefore()) respond(400, ['status' => 'error', 'message' => 'Choose a last date from today onwards']);
    }

    $spend = false;
    $pdo->beginTransaction();
    if ($plans && $endDate !== $cal['end_date']) {
        $acct = requireAccount($pdo);
        $calGroup = $cal['group_id'] !== null ? (int)$cal['group_id'] : null;
        $planStatus = planLockStatus($pdo, (int)$acct['id'], $calGroup, $calId);
        // Read again now the account is locked: a second request may have just paid for this calendar
        $stmtP = $pdo->prepare('SELECT paid_extra FROM calendars WHERE id = :id FOR UPDATE');
        $stmtP->execute([':id' => $calId]);
        $paidExtra = (int)$stmtP->fetchColumn() === 1;
        $hubOwner = planHubOwner($pdo, $calGroup);
        $hubEnd = planHubEnd($pdo, $hubOwner);
        $wasRunning = $cal['end_date'] >= planToday();
        $decision = planDecide($pdo, $planStatus, (string)$cal['start_date'], (string)$endDate, $paidExtra, $wasRunning, $hubEnd);
        $spend = planRequireAllowed($pdo, $decision, planCoverEnd($pdo, $planStatus, (string)$cal['start_date'], $hubEnd));
        if ($decision === 'covered' && !$paidExtra && !$wasRunning && $endDate >= planToday()) {
            $owner = $hubOwner ?? ($planStatus['has_pass'] ? (int)$acct['id'] : null);
            if ($owner !== null) planRequirePassRoom($pdo, $owner, $calId);
        }
        if ($spend) planSpendCredit($pdo, (int)$acct['id'], $calId);
    }
    $pdo->prepare(
        "UPDATE calendars SET title = :t, end_date = :ed, end_month = :em, last_activity = NOW() WHERE id = :id"
    )->execute([
        ':t' => $title,
        ':ed' => $endDate,
        ':em' => $endDate !== null ? substr((string)$endDate, 0, 7) : null,
        ':id' => $calId,
    ]);
    $pdo->commit();
    touchGroupForCalendar($pdo, $calId);
    logSecurityEvent('CALENDAR_DETAILS_CHANGED', [
        'calendar_id' => $calId,
        'title_changed' => $title !== (string)$cal['title'],
        'end_date' => $endDate,
    ]);

    $result = ['status' => 'success', 'title' => $title, 'end_date' => $endDate, 'finished' => calendarFinished($endDate)];
    if ($spend) $result['can_export'] = true;
    if ($plans && $endDate !== null) {
        $cal['end_date'] = $endDate;
        if ($spend) $cal['paid_extra'] = 1;
        $result['plan'] = planCalendarLimits($pdo, $cal, (int)requireAccount($pdo)['id']);
    }
    respond(200, $result);
}

// -------------------------
// Actions
// -------------------------

// Create calendar
if ($action === 'create_calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $title = normaliseTitle($_POST['title'] ?? null);
    // Category: accepts JSON array string (new) or plain string (legacy)
    $rawCat = (string)($_POST['category'] ?? '["groups"]');
    $decoded = json_decode($rawCat, true);
    if (is_array($decoded) && count($decoded) > 0) {
        // Sanitise: only keep alphanumeric/underscore values, max 3
        $cats = array_slice(array_filter($decoded, function($c){
            return is_string($c) && preg_match('/^[a-z_]+$/', $c);
        }), 0, 3);
        $category = count($cats) > 0 ? json_encode(array_values($cats)) : '["groups"]';
    } else {
        // Legacy single string - wrap in JSON array
        $cat = preg_match('/^[a-z_]+$/', $rawCat) ? $rawCat : 'groups';
        $category = json_encode([$cat]);
    }

    [$okSlots, $slots] = validateSlotsArray($_POST['slots'] ?? []);
    if (!$okSlots) respond(400, ['status' => 'error', 'message' => 'Invalid slots']);

    [$okStatuses, $statuses] = validateStatusesArray($_POST['statuses'] ?? null);
    if (!$okStatuses) respond(400, ['status' => 'error', 'message' => 'Invalid status options']);

    $startDate = (string)($_POST['start_date'] ?? '');
    $endDate = (string)($_POST['end_date'] ?? '');
    [$okRange, $rangeMsg] = dateRangeOk($startDate, $endDate);
    if (!$okRange) respond(400, ['status' => 'error', 'message' => $rangeMsg ?: 'Invalid date range']);

    $excludeWeekends = (int)((($_POST['exclude_weekends'] ?? 0) ? 1 : 0));

    // Date filter mode: 'all' (default), 'only', 'except'
    $dateFilterMode = (string)($_POST['date_filter_mode'] ?? 'all');
    if (!in_array($dateFilterMode, ['all', 'only', 'except'], true)) {
        $dateFilterMode = 'all';
    }

    // Privacy mode: 0=open, 1=hidden, 2=blind
    $isPrivate = (int)($_POST['is_private'] ?? 0);
    if ($isPrivate < 0 || $isPrivate > 2) $isPrivate = 0;

    $acct = requireAccount($pdo);
    [$adminName, $adminNameCustom] = accountNameForCalendar($acct, $_POST['admin_name'] ?? null);

    $accessEmoji = accessEmojiValue($_POST['access_emoji'] ?? null);
    if ($accessEmoji === false) respond(400, ['status' => 'error', 'message' => 'Invalid emoji']);
    if ($accessEmoji !== null && !accessTablesReady($pdo)) {
        respond(400, ['status' => 'error', 'message' => 'Access emoji is not available yet']);
    }

    // Booking mode (includes/booking.php): one option, weight 1, no Blind privacy
    $slotCapacity = bookingLimitValue($_POST['slot_capacity'] ?? null, BOOKING_MAX_PER_SLOT);
    if ($slotCapacity === false) respond(400, ['status' => 'error', 'message' => 'Invalid people per slot']);
    $maxPerUser = null;
    $perUserTotal = false;
    $bookingStyles = [];
    if ($slotCapacity !== null) {
        if (!bookingColumnsReady($pdo)) {
            respond(400, ['status' => 'error', 'message' => 'Booking is not available yet']);
        }
        $maxPerUser = bookingLimitValue($_POST['max_per_user'] ?? null, BOOKING_MAX_PER_USER);
        if ($maxPerUser === false) respond(400, ['status' => 'error', 'message' => 'Invalid bookings per person']);
        $perUserTotal = (string)($_POST['per_user_total'] ?? '0') === '1' && $maxPerUser !== null;
        if ($perUserTotal && !bookingTotalColumnReady($pdo)) {
            respond(400, ['status' => 'error', 'message' => 'Bookings per person in total is not available yet']);
        }
        // Partly booked / Full colours and names are cosmetic: ignored until migration 006 has run
        foreach (['partial_color', 'full_color'] as $k) {
            $bookingStyles[$k] = bookingColorValue($_POST[$k] ?? null);
            if ($bookingStyles[$k] === false) respond(400, ['status' => 'error', 'message' => 'Invalid booking colour']);
        }
        foreach (['partial_label', 'full_label'] as $k) {
            $bookingStyles[$k] = bookingStateLabelValue($_POST[$k] ?? null);
            if ($bookingStyles[$k] === false) respond(400, ['status' => 'error', 'message' => 'Invalid booking name']);
        }
        if (!bookingStyleColumnsReady($pdo)) $bookingStyles = [];
        if (count($statuses) !== 1) respond(400, ['status' => 'error', 'message' => 'Bookings use one choice']);
        $statuses[0]['weight'] = 1;
        if ($isPrivate === 2) {
            respond(400, ['status' => 'error', 'message' => 'Blind privacy is not available for bookings']);
        }
    }

    $titleForDb = $title === null ? '' : $title;
    $slotsJson = json_encode($slots, JSON_UNESCAPED_UNICODE);
    $statusesJson = json_encode($statuses, JSON_UNESCAPED_UNICODE);

    // Un-answered Slots colour (migrations/012): one of five greys, or nothing for the default grey
    $nullColor = nullColorValue($_POST['null_color'] ?? null);
    if ($nullColor === false) respond(400, ['status' => 'error', 'message' => 'Invalid unanswered colour']);

    // Default option (migrations/013): the option all Slots begin with, so there is no un-answered
    // state. Not for booking calendars - their Slots are free until somebody books them.
    $defaultStatus = $slotCapacity === null ? slotDefaultValue($_POST['default_status'] ?? null, count($statuses)) : null;
    if ($defaultStatus === false) respond(400, ['status' => 'error', 'message' => 'Invalid default option']);

    $startMonth = substr($startDate, 0, 7);
    $endMonth = substr($endDate, 0, 7);

    // Optional: assign new calendar to a hub (valid hub token + rate limits)
    $groupId = null;
    $groupTokenPost = resolveGroupTokenFromPost();
    if ($groupTokenPost !== null) {
        $grp = getGroupByToken($pdo, $groupTokenPost);
        if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
        // Creating a calendar inside a Hub is an add, so it follows the Hub's add policy
        requireHubAddAllowed($pdo, $grp);
        $groupId = (int)$grp['id'];
        prepareHubCalendarAdd($pdo, $groupId, $config);
    }

    // Private names are chosen here and never changed.
    $hideNames = $isPrivate === 1 && !empty($_POST['hide_names']) ? 1 : 0;
    if ($hideNames && !membersTablesReady($pdo)) {
        respond(400, ['status' => 'error', 'message' => 'Hidden names are not available yet']);
    }

    $plans = plansEnabled($pdo, $config);
    for ($i = 0; $i < 5; $i++) {
        // Generate shorter 8-char URL-safe tokens for cleaner URLs
        $token = createToken(8);
        try {
            // One transaction: a credit is only spent if the calendar is really created, and the
            // locked account row stops two requests sharing the last free place or credit.
            $pdo->beginTransaction();
            $spend = false;
            if ($plans) {
                $planStatus = planLockStatus($pdo, (int)$acct['id'], $groupId);
                $hubOwner = planHubOwner($pdo, $groupId);
                $hubEnd = planHubEnd($pdo, $hubOwner);
                $decision = planDecide($pdo, $planStatus, $startDate, $endDate, false, false, $hubEnd);
                $spend = planRequireAllowed($pdo, $decision, planCoverEnd($pdo, $planStatus, $startDate, $hubEnd));
                $owner = $hubOwner ?? ($planStatus['has_pass'] ? (int)$acct['id'] : null);
                // Only a calendar the pass covers takes a pass place; extras and free ones don't
                if ($owner !== null && $decision === 'covered') planRequirePassRoom($pdo, $owner);
            }
            $stmt = $pdo->prepare(
                "INSERT INTO calendars
                    (token, group_id, title, category, slots_json, statuses_json, start_date, end_date, exclude_weekends, date_filter_mode, is_private, created_at, last_activity, start_month, end_month)
                 VALUES
                    (:t, :gid, :title, :cat, :slots, :statuses, :sd, :ed, :exw, :dfm, :priv, NOW(), NULL, :sm, :em)"
            );
            $stmt->execute([
                ':t' => $token,
                ':gid' => $groupId,
                ':title' => $titleForDb,
                ':cat' => $category,
                ':slots' => $slotsJson,
                ':statuses' => $statusesJson,
                ':sd' => $startDate,
                ':ed' => $endDate,
                ':exw' => $excludeWeekends,
                ':dfm' => $dateFilterMode,
                ':priv' => $isPrivate,
                ':sm' => $startMonth,
                ':em' => $endMonth,
            ]);
            $calId = (int)$pdo->lastInsertId();

            $stmtU = $pdo->prepare(
                "INSERT INTO users (calendar_id, display_name, role, account_id, name_custom, created_at)
                 VALUES (:cid, :dn, 'admin', :aid, :nc, NOW())"
            );
            $stmtU->execute([':cid' => $calId, ':dn' => $adminName, ':aid' => $acct['id'], ':nc' => $adminNameCustom ? 1 : 0]);

            if ($slotCapacity !== null) {
                $pdo->prepare("UPDATE calendars SET slot_capacity = :cap, max_per_user = :per WHERE id = :id")
                    ->execute([':cap' => $slotCapacity, ':per' => $maxPerUser, ':id' => $calId]);
                if ($perUserTotal) {
                    $pdo->prepare("UPDATE calendars SET per_user_total = 1 WHERE id = :id")
                        ->execute([':id' => $calId]);
                }
                if (array_filter($bookingStyles, fn ($v) => $v !== null)) {
                    $pdo->prepare(
                        "UPDATE calendars SET partial_color = :pc, full_color = :fc, partial_label = :pl, full_label = :fl
                         WHERE id = :id"
                    )->execute([
                        ':pc' => $bookingStyles['partial_color'], ':fc' => $bookingStyles['full_color'],
                        ':pl' => $bookingStyles['partial_label'], ':fl' => $bookingStyles['full_label'],
                        ':id' => $calId,
                    ]);
                }
            }

            if ($groupId !== null) {
                touchGroupActivity($pdo, $groupId);
            }

            if ($accessEmoji !== null && accessTablesReady($pdo)) {
                $pdo->prepare("UPDATE calendars SET access_emoji = :e WHERE id = :id")
                    ->execute([':e' => $accessEmoji, ':id' => $calId]);
            }
            if ($hideNames) {
                $pdo->prepare("UPDATE calendars SET hide_names = 1 WHERE id = :id")
                    ->execute([':id' => $calId]);
            }
            if ($nullColor !== null && nullColorColumnReady($pdo)) {
                $pdo->prepare("UPDATE calendars SET null_color = :c WHERE id = :id")
                    ->execute([':c' => $nullColor, ':id' => $calId]);
            }
            if ($defaultStatus !== null && slotDefaultColumnReady($pdo)) {
                $pdo->prepare("UPDATE calendars SET default_status = :d WHERE id = :id")
                    ->execute([':d' => $defaultStatus, ':id' => $calId]);
            }
            if ($spend) planSpendCredit($pdo, (int)$acct['id'], $calId);
            $pdo->commit();
            logSecurityEvent('CALENDAR_CREATED', ['calendar_id' => $calId, 'account_id' => $acct['id']]);
            respond(200, ['status' => 'success', 'token' => $token]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') {
                // Token collision
                continue;
            }
            respond(500, ['status' => 'error', 'message' => 'Failed to create calendar']);
        }
    }

    respond(500, ['status' => 'error', 'message' => 'Failed to create calendar after retries']);
}

// Create hub (group)
if ($action === 'create_group' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $title = normaliseTitle($_POST['title'] ?? null);
    $titleForDb = $title === null ? '' : $title;

    $acct = requireAccount($pdo);
    [$organiserName] = accountNameForCalendar($acct, $_POST['organiser_name'] ?? null);

    $accessEmoji = accessEmojiValue($_POST['access_emoji'] ?? null);
    if ($accessEmoji === false) respond(400, ['status' => 'error', 'message' => 'Invalid emoji']);
    if ($accessEmoji !== null && !accessTablesReady($pdo)) {
        respond(400, ['status' => 'error', 'message' => 'Access emoji is not available yet']);
    }

    // Off unless the organiser ticks it, and ignored until migration 017 has run.
    $allowMemberCalendars = !empty($_POST['allow_member_calendars']) && hubAddPolicyColumnReady($pdo);
    $plans = plansEnabled($pdo, $config);
    for ($i = 0; $i < 5; $i++) {
        $token = createToken(8);
        try {
            if ($plans) {
                $pdo->beginTransaction();
                $planStatus = planStatus($pdo, (int)$acct['id'], true);
                $limit = planHubLimit($planStatus['has_pass'], $pdo);
                if (planHubCount($pdo, (int)$acct['id']) >= $limit) {
                    $pdo->rollBack();
                    respond(403, [
                        'status' => 'error',
                        'code' => 'PLAN_HUBS',
                        'message' => 'Your plan allows ' . $limit . ($limit === 1 ? ' Hub' : ' Hubs')
                            . '. Delete one on your profile page to make another.',
                    ]);
                }
            }
            $stmt = $pdo->prepare(
                "INSERT INTO `groups`
                    (token, title, organiser_name, organiser_account_id, created_at, last_activity)
                 VALUES
                    (:t, :title, :oname, :aid, NOW(), NOW())"
            );
            $stmt->execute([
                ':t' => $token,
                ':title' => $titleForDb,
                ':oname' => $organiserName,
                ':aid' => $acct['id'],
            ]);
            $groupId = (int)$pdo->lastInsertId();
            if ($pdo->inTransaction()) $pdo->commit();
            accountTouchHub($pdo, $acct['id'], $groupId);
            if ($accessEmoji !== null) {
                $pdo->prepare("UPDATE `groups` SET access_emoji = :e WHERE id = :id")
                    ->execute([':e' => $accessEmoji, ':id' => $groupId]);
            }
            if ($allowMemberCalendars) {
                $pdo->prepare("UPDATE `groups` SET allow_member_calendars = 1 WHERE id = :id")
                    ->execute([':id' => $groupId]);
            }
            logSecurityEvent('HUB_CREATED', ['group_id' => $groupId, 'account_id' => $acct['id']]);
            respond(200, ['status' => 'success', 'token' => $token, 'title' => $titleForDb]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$e->getCode() === '23000') {
                continue;
            }
            respond(500, ['status' => 'error', 'message' => 'Failed to create hub']);
        }
    }

    respond(500, ['status' => 'error', 'message' => 'Failed to create hub after retries']);
}

// Hub meta (public list with secret URL)
if ($action === 'group_meta' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = requireGroupTokenParam();
    $grp = getGroupByToken($pdo, $token);
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);

    $groupId = (int)$grp['id'];
    $acct = requireAccount($pdo);
    $isHubOrganiser = $grp['organiser_account_id'] !== null && (int)$grp['organiser_account_id'] === $acct['id'];

    // is_mine: this account organises that calendar, so it may detach it from the Hub too
    $bookingCols = bookingColumnsReady($pdo) ? ', slot_capacity, max_per_user, bookings_closed' : '';
    $stmt = $pdo->prepare(
        "SELECT token, title, start_date, end_date, chosen_date, chosen_slot, last_activity{$bookingCols},
                EXISTS(SELECT 1 FROM users u
                        WHERE u.calendar_id = calendars.id AND u.account_id = :aid AND u.role = 'admin') AS is_mine
         FROM calendars
         WHERE group_id = :gid
         ORDER BY last_activity DESC, created_at DESC"
    );
    $stmt->execute([':gid' => $groupId, ':aid' => $acct['id']]);
    $calRows = $stmt->fetchAll();

    $calendars = [];
    foreach ($calRows as $row) {
        $booking = bookingSettingsFromRow($row);
        $calendars[] = [
            'token' => (string)$row['token'],
            'title' => (string)($row['title'] ?? ''),
            'start_date' => $row['start_date'] ?? null,
            'end_date' => $row['end_date'] ?? null,
            'is_frozen' => (!empty($row['chosen_date']) && !empty($row['chosen_slot'])) || $booking['closed'],
            'slot_capacity' => $booking['capacity'],
            'last_activity' => $row['last_activity'] ?? null,
            'can_remove' => $isHubOrganiser || (int)$row['is_mine'] === 1,
            'is_mine' => (int)$row['is_mine'] === 1,
        ];
    }

    accountTouchHub($pdo, $acct['id'], $groupId);
    $ownerId = $grp['organiser_account_id'] !== null ? (int)$grp['organiser_account_id'] : null;
    $plans = plansEnabled($pdo, $config);
    $passOwner = $plans ? planHubOwner($pdo, $groupId) : null;
    $canExport = false;
    if ($isHubOrganiser) {
        $export = exportAccess($pdo, $config, (int)$acct['id']);
        foreach ($calendars as $i => $c) {
            if ($c['is_mine'] && ($export['all'] || isset($export['tokens'][$c['token']]))) $canExport = true;
        }
    }
    foreach ($calendars as &$c) unset($c['is_mine']);
    unset($c);

    respond(200, [
        'status' => 'success',
        'group' => [
            'title' => (string)($grp['title'] ?? ''),
            'token' => (string)$grp['token'],
            'calendar_count' => count($calendars),
            'organiser_name' => (string)$grp['organiser_name'],
            'is_organiser' => $ownerId === $acct['id'],
            'claimable' => $ownerId === null && !empty($grp['organiser_pin_hash']),
            'allow_member_calendars' => hubAllowsMemberCalendars($grp),
            'add_policy_available' => hubAddPolicyColumnReady($pdo),
            'access' => accessPublicInfo($pdo, accessRequirementForGroup(accessGroupRow($pdo, $token) ?? [])),
            // Whether a Monthly pass covers this Hub; null while payments are off
            'plan_covered' => $plans ? $passOwner !== null : null,
            'plan_end' => planHubEnd($pdo, $passOwner),
            'plan_full' => $passOwner !== null && planPassRunning($pdo, $passOwner) >= plansConfig($config, $pdo)['pass_calendars'],
            'can_export' => $canExport,
        ],
        'calendars' => $calendars,
    ]);
}

// Claim an old Hub (created before accounts) with its organiser PIN, once. The PIN is then deleted.
if ($action === 'claim_hub' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $token = requireGroupTokenParam();

    $grp = getGroupByToken($pdo, $token);
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$grp['id'];
    if ($grp['organiser_account_id'] !== null || empty($grp['organiser_pin_hash'])) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_CLAIMED', 'message' => 'This Hub already belongs to an account.']);
    }

    $pin = (string)($_POST['pin'] ?? '');
    if (!preg_match('/^\d{4}$/', $pin)) {
        respond(400, ['status' => 'error', 'message' => 'Enter the 4-digit organiser PIN.']);
    }

    checkGroupLockout($pdo, $groupId);

    if (!verifyPin($pin, (string)$grp['organiser_pin_hash'])) {
        $lockMins = recordGroupFailedAttempt($pdo, $groupId);
        logSecurityEvent('HUB_CLAIM_FAILED', ['group_id' => $groupId, 'account_id' => $acct['id']]);
        if ($lockMins !== null) {
            logSecurityEvent('GROUP_LOCKED', ['group_id' => $groupId, 'minutes' => $lockMins]);
            pinLockoutRespondLocked('This Hub', $lockMins);
        }
        respond(401, ['status' => 'error', 'message' => 'Wrong PIN']);
    }

    $upd = $pdo->prepare(
        "UPDATE `groups` SET organiser_account_id = :aid, organiser_pin_hash = NULL,
                failed_attempts = 0, locked_until = NULL, lockout_level = 0
         WHERE id = :gid AND organiser_account_id IS NULL"
    );
    $upd->execute([':aid' => $acct['id'], ':gid' => $groupId]);
    if ($upd->rowCount() === 0) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_CLAIMED', 'message' => 'This Hub already belongs to an account.']);
    }
    legacyForgetGroup($pdo, $groupId);
    accountTouchHub($pdo, $acct['id'], $groupId);
    touchGroupActivity($pdo, $groupId);
    logSecurityEvent('HUB_CLAIMED', ['group_id' => $groupId, 'account_id' => $acct['id']]);

    respond(200, ['status' => 'success', 'organiser_name' => (string)$grp['organiser_name']]);
}

// Attach calendar to hub (calendar organiser only)
if ($action === 'add_calendar_to_group' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $calToken = requireToken();

    $stmtC = $pdo->prepare("SELECT id, group_id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $calToken]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    if (!empty($cal['group_id'])) {
        respond(400, ['status' => 'error', 'message' => 'Calendar is already in a hub']);
    }

    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the calendar organiser can add to a hub']);
    }

    $groupTokenPost = resolveGroupTokenFromPost();
    if ($groupTokenPost === null) {
        respond(400, ['status' => 'error', 'message' => 'Hub token required']);
    }

    $grp = getGroupByToken($pdo, $groupTokenPost);
    if (!$grp) respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    $groupId = (int)$grp['id'];

    // Organiser-only Hubs refuse anyone else before any rate-limit bookkeeping
    requireHubAddAllowed($pdo, $grp);

    $hubReq = accessTablesReady($pdo) ? accessRequirementForGroup(accessGroupRow($pdo, $groupTokenPost) ?? []) : null;
    if ($hubReq !== null
        && !accessAccountAllowed($pdo, 'group', ['id' => $groupId], [['group', $groupId]])
        && !accessGrantValid($pdo, accessGrantTokensFromHeader(), [['group', $groupId]])) {
        respond(403, [
            'status' => 'error',
            'code' => 'HUB_ACCESS_REQUIRED',
            'message' => 'This Hub has an emoji. Open the Hub link and pick its emoji first, then try again.',
        ]);
    }

    prepareHubCalendarAdd($pdo, $groupId, $config);

    $passOwner = plansEnabled($pdo, $config) ? planHubOwner($pdo, $groupId) : null;
    $pdo->beginTransaction();
    if ($passOwner !== null) {
        $pdo->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE')->execute([':id' => $passOwner]);
        $stmtR = $pdo->prepare('SELECT 1 FROM calendars WHERE id = :id AND paid_extra = 0 AND end_date >= :today');
        $stmtR->execute([':id' => $calId, ':today' => planToday()]);
        $ownerRole = accountCalendarUser($pdo, $calId, $passOwner)['role'] ?? '';
        // A calendar the pass holder organises is already counted
        if ($stmtR->fetchColumn() && $ownerRole !== 'admin') planRequirePassRoom($pdo, $passOwner, $calId);
    }
    $pdo->prepare("UPDATE calendars SET group_id = :gid WHERE id = :cid")
        ->execute([':gid' => $groupId, ':cid' => $calId]);
    $pdo->commit();

    touchGroupActivity($pdo, $groupId);
    calendarTouch($pdo, $calId);

    logSecurityEvent('ADD_CALENDAR_TO_GROUP', ['calendar_id' => $calId, 'group_id' => $groupId]);

    respond(200, [
        'status' => 'success',
        'group' => [
            'token' => (string)$grp['token'],
            'title' => (string)($grp['title'] ?? ''),
        ],
    ]);
}

// Detach calendar from hub (hub organiser or calendar organiser)
if ($action === 'remove_calendar_from_group' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $calToken = requireToken();

    $stmtC = $pdo->prepare("SELECT id, group_id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $calToken]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $groupId = (int)($cal['group_id'] ?? 0);

    if ($groupId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Calendar is not in a hub']);
    }

    $calSession = getOptionalSession($pdo, $calId);
    $groupSession = getOptionalGroupSession($pdo, $groupId);

    $calAdmin = $calSession && $calSession['role'] === 'admin';
    $groupAdmin = $groupSession !== null;

    if (!$calAdmin && !$groupAdmin) {
        respond(403, ['status' => 'error', 'message' => 'Auth required to remove from hub']);
    }

    $pdo->prepare("UPDATE calendars SET group_id = NULL WHERE id = :cid")
        ->execute([':cid' => $calId]);

    touchGroupActivity($pdo, $groupId);
    logSecurityEvent('REMOVE_CALENDAR_FROM_GROUP', ['calendar_id' => $calId, 'group_id' => $groupId]);

    respond(200, ['status' => 'success']);
}

// Calendar meta
if ($action === 'calendar_meta' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = requireToken();
    $bookingCols = bookingColumnsReady($pdo) ? 'c.slot_capacity, c.max_per_user, c.bookings_closed,' : '';
    if ($bookingCols !== '' && bookingTotalColumnReady($pdo)) $bookingCols .= ' c.per_user_total,';
    if ($bookingCols !== '' && bookingStyleColumnsReady($pdo)) {
        $bookingCols .= ' c.partial_color, c.full_color, c.partial_label, c.full_label,';
    }
    $members = membersTablesReady($pdo);
    if ($members) $bookingCols .= ' c.hide_names,';
    $marksReady = organiserMarksColumnReady($pdo);
    if ($marksReady) $bookingCols .= ' c.show_organiser_marks,';
    $nullColorReady = nullColorColumnReady($pdo);
    if ($nullColorReady) $bookingCols .= ' c.null_color,';
    $slotDefaultReadyCol = slotDefaultColumnReady($pdo);
    if ($slotDefaultReadyCol) $bookingCols .= ' c.default_status,';
    $stmt = $pdo->prepare(
        "SELECT c.id, c.token, c.group_id, c.title, c.category, c.slots_json, c.statuses_json,
                c.start_date, c.end_date, c.exclude_weekends, c.date_filter_mode, c.date_filter_dates,
                c.is_private, c.rank_sort_order, c.organiser_message, c.chosen_date, c.chosen_slot,
                c.created_at, c.last_activity, {$bookingCols}
                g.token AS group_token, g.title AS group_title
         FROM calendars c
         LEFT JOIN `groups` g ON g.id = c.group_id
         WHERE c.token = :t"
    );
    $stmt->execute([':t' => $token]);
    $cal = $stmt->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);

    $slots = null;
    if (isset($cal['slots_json']) && is_string($cal['slots_json']) && $cal['slots_json'] !== '') {
        $decoded = json_decode($cal['slots_json'], true);
        if (is_array($decoded)) $slots = $decoded;
    }
    $cal['slots'] = $slots;

    $statuses = null;
    if (isset($cal['statuses_json']) && is_string($cal['statuses_json']) && $cal['statuses_json'] !== '') {
        $decoded = json_decode($cal['statuses_json'], true);
        if (is_array($decoded)) $statuses = $decoded;
    }
    if ($statuses === null) {
        // Backward compatibility with calendars created before statuses_json existed
        $statuses = [
            ['label' => 'Yes', 'color' => '#357A38'],
            ['label' => 'Maybe', 'color' => '#e58800'],
            ['label' => 'No', 'color' => '#880000'],
        ];
    }
    $cal['statuses'] = $statuses;
    $cal['exclude_weekends'] = (int)($cal['exclude_weekends'] ?? 0);
    $cal['is_private'] = (int)($cal['is_private'] ?? 0);
    // How far the organiser can move the last date (update_calendar_details)
    $cal['max_end_date'] = calendarMaxEndDate($pdo, $cal['start_date'], $cal['end_date']);
    $cal['finished'] = calendarFinished($cal['end_date']);
    $cal['finished_before'] = calendarFinishedBefore();

    // Date filter: mode and selected dates
    $cal['date_filter_mode'] = (string)($cal['date_filter_mode'] ?? 'all');
    if (!in_array($cal['date_filter_mode'], ['all', 'only', 'except'], true)) {
        $cal['date_filter_mode'] = 'all';
    }
    $dfDates = null;
    if (isset($cal['date_filter_dates']) && is_string($cal['date_filter_dates']) && $cal['date_filter_dates'] !== '') {
        $decoded = json_decode($cal['date_filter_dates'], true);
        if (is_array($decoded)) $dfDates = $decoded;
    }
    $cal['date_filter_dates'] = $dfDates;

    // Rank sort order: 'score' (default) or 'date' (chronological)
    $rso = (string)($cal['rank_sort_order'] ?? 'score');
    $cal['rank_sort_order'] = in_array($rso, ['score', 'date'], true) ? $rso : 'score';

    // Organiser message: plain text, limit defined by MESSAGE_MAX_LEN constant
    $cal['organiser_message'] = (string)($cal['organiser_message'] ?? '');
    $cal['organiser_message_max'] = MESSAGE_MAX_LEN;

    // Chosen slot: if organiser has locked in a date+slot, expose it
    $cal['chosen_date'] = $cal['chosen_date'] ?? null;
    $cal['chosen_slot'] = $cal['chosen_slot'] ?? null;

    // Booking mode (null capacity = normal availability poll)
    $booking = bookingSettingsFromRow($cal);
    $cal['slot_capacity'] = $booking['capacity'];
    $cal['max_per_user'] = $booking['per_user'];
    $cal['per_user_total'] = $booking['per_user_total'];
    $cal['bookings_closed'] = $booking['closed'];
    foreach (bookingStylesFromRow($cal) as $k => $v) {
        $cal[$k] = $booking['capacity'] !== null ? $v : null;
    }

    // Hub breadcrumb when calendar belongs to a group
    if (!empty($cal['group_id']) && !empty($cal['group_token'])) {
        $cal['group'] = [
            'token' => (string)$cal['group_token'],
            'title' => (string)($cal['group_title'] ?? ''),
        ];
    }

    // Opening a calendar from the Hub (from_hub=1 + matching g token) counts as Hub activity
    if ((string)($_GET['from_hub'] ?? '') === '1'
        && !empty($cal['group_id'])
        && !empty($cal['group_token'])) {
        $hubTokenParam = (string)($_GET['g'] ?? '');
        if ($hubTokenParam !== ''
            && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $hubTokenParam)
            && hash_equals((string)$cal['group_token'], $hubTokenParam)) {
            touchGroupActivity($pdo, (int)$cal['group_id']);
        }
    }

    // Private names; set at creation, never changed
    $cal['hide_names'] = $members && (int)($cal['hide_names'] ?? 0) === 1;
    $cal['names_private'] = membersNamesHidden($cal);

    // Organiser's answers as a coloured edge on Open calendars; the organiser can turn it off
    $cal['organiser_marks'] = !$marksReady || (int)($cal['show_organiser_marks'] ?? 1) === 1;
    $cal['organiser_marks_available'] = $marksReady;

    // Colour of a Slot nobody has answered yet (migrations/012); null = the default light grey.
    // Booking calendars keep their own Free/Partly/Full colours, so the setting is not offered there.
    $nullColor = $nullColorReady ? nullColorValue($cal['null_color'] ?? null) : null;
    $cal['null_color'] = $booking['capacity'] === null && is_string($nullColor) ? $nullColor : null;
    $cal['null_color_available'] = $nullColorReady && $booking['capacity'] === null;

    // Default option (migrations/013): the option all Slots begin with, so there is no un-answered
    // state. Clamped to this calendar's options; hidden until the migration runs, and never for
    // booking calendars (their Slots are free until somebody books them).
    $slotDefaultReady = slotDefaultColumnReady($pdo);
    $defaultStatus = $slotDefaultReady ? slotDefaultValue($cal['default_status'] ?? null, count($statuses)) : null;
    $cal['default_status'] = $booking['capacity'] === null && is_int($defaultStatus) ? $defaultStatus : null;
    $cal['default_status_available'] = $slotDefaultReady && $booking['capacity'] === null;

    // Reporting a person when blocking them (migrations/011); the option is hidden until it runs
    $cal['reports_available'] = $members && reportsTablesReady($pdo);
    $cal['report_reasons'] = $cal['reports_available'] ? reportReasons() : null;
    $calGroupId = $cal['group_id'];
    unset($cal['group_id'], $cal['group_token'], $cal['group_title'], $cal['show_organiser_marks']);

    $cal['access'] = accessPublicInfo($pdo, accessRequirementForCalendar(accessCalendarRow($pdo, $token) ?? []));

    // Who the signed-in account is here (null until it joins), and whether old PIN names are left to claim
    $acct = requireAccount($pdo);
    $me = accountCalendarUser($pdo, (int)$cal['id'], $acct['id']);

    // Organiser with plans on: dates past free_end_date use an extra calendar (includes/plans.php)
    $cal['plan'] = null;
    if (($me['role'] ?? '') === 'admin' && $cal['start_date'] && $cal['end_date'] && plansEnabled($pdo, $config)) {
        $stmtP = $pdo->prepare('SELECT paid_extra FROM calendars WHERE id = :id');
        $stmtP->execute([':id' => (int)$cal['id']]);
        $cal['plan'] = planCalendarLimits($pdo, [
            'id' => $cal['id'], 'group_id' => $calGroupId, 'start_date' => $cal['start_date'],
            'end_date' => $cal['end_date'], 'paid_extra' => $stmtP->fetchColumn(),
        ], (int)$acct['id']);
        $cal['max_end_date'] = $cal['plan']['max_end_date'];
    }
    $cal['can_export'] = false;
    if (($me['role'] ?? '') === 'admin') {
        $export = exportAccess($pdo, $config, (int)$acct['id']);
        $cal['can_export'] = $export['all'] || isset($export['tokens'][$token]);
    }
    $stmtCl = $pdo->prepare("SELECT 1 FROM users WHERE calendar_id = :cid AND account_id IS NULL AND pin_hash IS NOT NULL LIMIT 1");
    $stmtCl->execute([':cid' => (int)$cal['id']]);
    $account = [
        'profile_name' => (string)$acct['display_name'],
        'me' => $me,
        'claimable' => (bool)$stmtCl->fetchColumn(),
    ];

    // Reports waiting for this calendar's organiser (badge on the toolbar), members included so
    // the People list can offer Report on the people they can actually see
    $cal['open_reports'] = ($me !== null && $me['role'] === 'admin' && $cal['reports_available'])
        ? reportsOpenCountForCalendar($pdo, (int)$cal['id'])
        : 0;

    respond(200, ['status' => 'success', 'calendar' => $cal, 'account' => $account]);
}

// Save date filter dates (admin only)
// Updates the date_filter_dates JSON column with the organiser's selected dates.
// Every answer on a day this hides is deleted. Does NOT change date_filter_mode (set at creation).
if ($action === 'save_date_filter' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    // Look up calendar
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // Verify session and require admin role
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can update date filters']);
    }

    // Validate incoming dates array
    $dates = $_POST['dates'] ?? null;
    if ($dates !== null && !is_array($dates)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid dates format']);
    }

    $validDates = [];
    if (is_array($dates)) {
        foreach ($dates as $d) {
            $d = (string)$d;
            // Validate YYYY-MM-DD format
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $validDates[] = $d;
            }
        }
        // Remove duplicates and sort
        $validDates = array_values(array_unique($validDates));
        sort($validDates);
    }

    $pdo->beginTransaction();
    try {
        $stmtL = $pdo->prepare(
            'SELECT start_date, end_date, date_filter_mode, date_filter_dates, chosen_date, chosen_slot
             FROM calendars WHERE id = :cid FOR UPDATE'
        );
        $stmtL->execute([':cid' => $calId]);
        $row = $stmtL->fetch();
        $before = calendarFilter($row ?: []);
        if ($before['mode'] === 'all' || empty($row['start_date']) || empty($row['end_date'])) {
            $pdo->rollBack();
            respond(400, ['status' => 'error', 'message' => 'This calendar shows every date']);
        }
        if (!empty($row['chosen_date']) && !empty($row['chosen_slot'])) {
            $pdo->rollBack();
            respond(409, ['status' => 'error', 'code' => 'CALENDAR_DECIDED', 'message' => 'Reopen the calendar before changing its days']);
        }
        $validDates = array_values(array_filter($validDates, fn ($d) => $d >= $row['start_date'] && $d <= $row['end_date']));
        $after = ['mode' => $before['mode'], 'dates' => array_fill_keys($validDates, true)];
        $hidden = [];
        $end = strtotime($row['end_date'] . 'T00:00:00Z');
        for ($t = strtotime($row['start_date'] . 'T00:00:00Z'); $t <= $end; $t += 86400) {
            $day = gmdate('Y-m-d', $t);
            if (calendarFilterHides($after, $day) && !calendarFilterHides($before, $day)) $hidden[] = $day;
        }
        if ($hidden && (string)($_POST['confirm_remove'] ?? '') !== '1') {
            $stmtO = $pdo->prepare('SELECT COUNT(*) FROM users WHERE calendar_id = :cid AND id <> :uid');
            $stmtO->execute([':cid' => $calId, ':uid' => (int)$session['user_id']]);
            if ((int)$stmtO->fetchColumn() > 0) {
                $pdo->rollBack();
                respond(409, [
                    'status' => 'error', 'code' => 'FILTER_CONFIRM', 'days' => $hidden,
                    'dates' => array_keys($before['dates']),
                    'message' => 'Confirm before removing this day.',
                ]);
            }
        }
        $datesJson = count($validDates) > 0 ? json_encode($validDates) : null;
        $pdo->prepare("UPDATE calendars SET date_filter_dates = :dates WHERE id = :cid")
            ->execute([':dates' => $datesJson, ':cid' => $calId]);
        $del = $pdo->prepare('DELETE FROM availability WHERE calendar_id = :cid AND day = :day');
        $removed = 0;
        foreach ($hidden as $day) {
            $del->execute([':cid' => $calId, ':day' => $day]);
            $removed += $del->rowCount();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(400, ['status' => 'error', 'message' => 'Date filter save failed']);
    }
    if ($hidden) logSecurityEvent('DATE_FILTER_REMOVED', ['calendar_id' => $calId, 'days' => count($hidden), 'answers' => $removed]);
    respond(200, ['status' => 'success', 'dates' => $validDates, 'removed_days' => $hidden]);
}

// Save rank sort order (admin only)
// Toggles the ranking display between 'score' (best first) and 'date' (chronological).
// Persisted so all users see the same order chosen by the organiser.
if ($action === 'save_rank_sort' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    // Look up calendar
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // Verify session and require admin role
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can change rank sort order']);
    }

    // Validate sort order value
    $order = (string)($_POST['order'] ?? '');
    if (!in_array($order, ['score', 'date'], true)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid sort order. Use "score" or "date".']);
    }

    $stmtU = $pdo->prepare(
        "UPDATE calendars SET rank_sort_order = :ord WHERE id = :cid"
    );
    $stmtU->execute([':ord' => $order, ':cid' => $calId]);

    respond(200, ['status' => 'success', 'rank_sort_order' => $order]);
}

// Save organiser message (admin only)
// Updates the short message displayed to all calendar participants.
// Length enforced by MESSAGE_MAX_LEN constant. Empty string clears the message.
if ($action === 'save_organiser_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    // Look up calendar
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // Verify session and require admin role
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can update the message']);
    }

    // Sanitise: trim, strip tags, enforce max length from constant
    $msg = trim(strip_tags((string)($_POST['message'] ?? '')));
    if (mb_strlen($msg) > MESSAGE_MAX_LEN) {
        $msg = mb_substr($msg, 0, MESSAGE_MAX_LEN);
    }

    // Empty string stored as NULL for cleanliness
    $stmtU = $pdo->prepare(
        "UPDATE calendars SET organiser_message = :msg WHERE id = :cid"
    );
    $stmtU->execute([':msg' => $msg === '' ? null : $msg, ':cid' => $calId]);

    respond(200, ['status' => 'success', 'organiser_message' => $msg]);
}

// List users. mine: the signed-in account's name. claimable: an old name (from before accounts)
// that can be claimed once with its PIN. The organiser sees everyone (with blocked flags); others
// never see blocked people, and on calendars with private names only themselves, the organisers
// and a total.
if ($action === 'users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = requireToken();
    $members = membersTablesReady($pdo);
    $cols = ($members ? ', hide_names' : '') . (bookingColumnsReady($pdo) ? ', slot_capacity' : '');
    $stmtC = $pdo->prepare("SELECT id, is_private{$cols} FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $acct = requireAccount($pdo);
    $session = getOptionalSession($pdo, $calId);
    $isOrganiser = $session !== null && $session['role'] === 'admin';
    $namesHidden = !$isOrganiser && membersNamesHidden($cal);
    // Blocked people's bookings still hold their places, so booking calendars keep their names
    $hideBlocked = !$isOrganiser && bookingSettingsFromRow($cal)['capacity'] === null;

    $stmtU = $pdo->prepare(
        "SELECT id, display_name, role, account_id, (account_id IS NULL AND pin_hash IS NOT NULL) AS claimable"
        . ($members ? ', blocked' : ', 0 AS blocked') . "
         FROM users WHERE calendar_id = :cid ORDER BY created_at ASC, id ASC"
    );
    $stmtU->execute([':cid' => $calId]);
    $users = [];
    $total = 0;
    foreach ($stmtU->fetchAll() as $u) {
        $blocked = (int)$u['blocked'] === 1;
        $mine = $u['account_id'] !== null && (int)$u['account_id'] === $acct['id'];
        if ($blocked && $hideBlocked) continue;
        $total++;
        $claimable = (int)$u['claimable'] === 1;
        // Old PIN names stay listed so their owners can claim them
        if ($namesHidden && !$mine && !$claimable && $u['role'] !== 'admin') continue;
        $user = [
            'id' => (int)$u['id'],
            'display_name' => (string)$u['display_name'],
            'role' => (string)$u['role'],
            'mine' => $mine,
            'claimable' => $claimable,
        ];
        if ($isOrganiser) $user['blocked'] = $blocked;
        $users[] = $user;
    }

    respond(200, ['status' => 'success', 'users' => $users, 'total' => $total, 'names_hidden' => $namesHidden]);
}

// Join a calendar as the signed-in account: its profile name, or a name just for this calendar
if ($action === 'join_calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    if (accountCalendarUser($pdo, $calId, $acct['id']) !== null) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_JOINED', 'message' => 'You have already joined this calendar.']);
    }
    [$name, $custom] = accountNameForCalendar($acct, $_POST['display_name'] ?? null);

    try {
        $pdo->prepare(
            "INSERT INTO users (calendar_id, display_name, role, account_id, name_custom, created_at)
             VALUES (:cid, :dn, 'member', :aid, :nc, NOW())"
        )->execute([':cid' => $calId, ':dn' => $name, ':aid' => $acct['id'], ':nc' => $custom ? 1 : 0]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            if (accountCalendarUser($pdo, $calId, $acct['id']) !== null) {
                respond(409, ['status' => 'error', 'code' => 'ALREADY_JOINED', 'message' => 'You have already joined this calendar.']);
            }
            respondDuplicateName();
        }
        respond(500, ['status' => 'error', 'message' => 'Failed to join']);
    }
    $newId = (int)$pdo->lastInsertId();

    calendarTouch($pdo, $calId);

    respond(200, [
        'status' => 'success',
        'user' => ['id' => $newId, 'display_name' => $name, 'role' => 'member', 'name_custom' => $custom],
    ]);
}

// Rename: your own name on this calendar (use_profile = back to the profile name), or anyone's (organiser)
if ($action === 'rename_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    $session = requireSession($pdo, $calId);
    $acct = requireAccount($pdo);

    $targetId = (int)($_POST['user_id'] ?? $session['user_id']);
    $self = $targetId === $session['user_id'];
    if (!$self && $session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Not permitted']);
    }
    if ($self && !empty($_POST['use_profile'])) {
        $newName = (string)$acct['display_name'];
        $custom = false;
    } else {
        $newName = accountNormaliseName($_POST['display_name'] ?? null);
        if ($targetId <= 0 || $newName === null) {
            respond(400, ['status' => 'error', 'message' => "Use letters, numbers, spaces, ' or - (up to 32)."]);
        }
        $custom = !$self || $newName !== (string)$acct['display_name'];
    }

    try {
        $stmt = $pdo->prepare("UPDATE users SET display_name = :dn, name_custom = :nc WHERE id = :uid AND calendar_id = :cid");
        $stmt->execute([':dn' => $newName, ':nc' => $custom ? 1 : 0, ':uid' => $targetId, ':cid' => $calId]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            respondDuplicateName();
        }
        respond(500, ['status' => 'error', 'message' => 'Failed to rename user']);
    }

    calendarTouch($pdo, $calId);

    respond(200, ['status' => 'success', 'display_name' => $newName, 'name_custom' => $custom]);
}

// Claim an old name (from before accounts) with its PIN, once. The PIN is then deleted.
if ($action === 'claim_name' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $acct = requireAccount($pdo);
    $token = requireToken();

    $userId = (int)($_POST['user_id'] ?? 0);
    $pin = (string)($_POST['pin'] ?? '');
    if ($userId <= 0 || !preg_match('/^\d{4}$/', $pin)) {
        respond(400, ['status' => 'error', 'message' => 'Enter the 4-digit PIN for that name.']);
    }

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    if (accountCalendarUser($pdo, $calId, $acct['id']) !== null) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_JOINED', 'message' => 'You already have a name on this calendar.']);
    }

    $stmtU = $pdo->prepare("SELECT id, display_name, role, pin_hash, account_id FROM users WHERE id = :uid AND calendar_id = :cid");
    $stmtU->execute([':uid' => $userId, ':cid' => $calId]);
    $user = $stmtU->fetch();
    if (!$user) respond(404, ['status' => 'error', 'message' => 'User not found']);
    if ($user['account_id'] !== null || empty($user['pin_hash'])) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_CLAIMED', 'message' => 'That name already belongs to an account.']);
    }

    checkAccountLockout($pdo, $userId);

    if (!verifyPin($pin, (string)$user['pin_hash'])) {
        $lockMins = recordFailedAttempt($pdo, $userId);
        logSecurityEvent('NAME_CLAIM_FAILED', ['user_id' => $userId, 'calendar_id' => $calId, 'account_id' => $acct['id']]);
        if ($lockMins !== null) {
            logSecurityEvent('ACCOUNT_LOCKED', ['user_id' => $userId, 'calendar_id' => $calId, 'minutes' => $lockMins]);
            pinLockoutRespondLocked('This name', $lockMins);
        }
        respond(401, ['status' => 'error', 'message' => 'Wrong PIN']);
    }

    $name = (string)$user['display_name'];
    try {
        $upd = $pdo->prepare(
            "UPDATE users SET account_id = :aid, pin_hash = NULL, name_custom = :nc,
                    failed_attempts = 0, locked_until = NULL, lockout_level = 0
             WHERE id = :uid AND calendar_id = :cid AND account_id IS NULL"
        );
        $upd->execute([':aid' => $acct['id'], ':nc' => $name !== (string)$acct['display_name'] ? 1 : 0, ':uid' => $userId, ':cid' => $calId]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            respond(409, ['status' => 'error', 'code' => 'ALREADY_JOINED', 'message' => 'You already have a name on this calendar.']);
        }
        throw $e;
    }
    if ($upd->rowCount() === 0) {
        respond(409, ['status' => 'error', 'code' => 'ALREADY_CLAIMED', 'message' => 'That name already belongs to an account.']);
    }
    legacyForgetUser($pdo, $userId);
    calendarTouch($pdo, $calId);
    logSecurityEvent('NAME_CLAIMED', ['user_id' => $userId, 'calendar_id' => $calId, 'account_id' => $acct['id']]);

    respond(200, [
        'status' => 'success',
        'user' => ['id' => $userId, 'display_name' => $name, 'role' => (string)$user['role'], 'name_custom' => $name !== (string)$acct['display_name']],
    ]);
}

// Availability fetch (read-only)
if ($action === 'availability' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = requireToken();
    $from = (string)($_GET['from'] ?? '');
    $to = (string)($_GET['to'] ?? '');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
        respond(400, ['status' => 'error', 'message' => 'Invalid range']);
    }

    $bookingCols = bookingColumnsReady($pdo) ? ', slot_capacity' : '';
    $stmtC = $pdo->prepare("SELECT id, is_private{$bookingCols} FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $isPrivate = (int)($cal['is_private'] ?? 0);
    $isBooking = bookingSettingsFromRow($cal)['capacity'] !== null;

    $session = getOptionalSession($pdo, $calId);
    $rows = [];
    $summary = [];
    // Blocked people's answers are left out; their bookings still hold their places
    $skipBlocked = !$isBooking && membersTablesReady($pdo);
    $blockedSql = $skipBlocked
        ? ' AND user_id NOT IN (SELECT id FROM users WHERE calendar_id = :cidb AND blocked = 1)'
        : '';
    $allParams = [':cid' => $calId, ':f' => $from, ':t' => $to] + ($skipBlocked ? [':cidb' => $calId] : []);

    if ($isPrivate === 0) {
        // Open: anyone with the calendar link sees all rows
        $stmt = $pdo->prepare(
            "SELECT calendar_id, user_id, day, slot, status
             FROM availability
             WHERE calendar_id = :cid AND day BETWEEN :f AND :t{$blockedSql}"
        );
        $stmt->execute($allParams);
        $rows = $stmt->fetchAll();
    } elseif ($session === null) {
        // Hidden/Blind without auth: no data, except booking counts so visitors can see free slots
        $rows = [];
        $summary = $isBooking ? buildAvailabilitySummary($pdo, $calId, $from, $to) : [];
    } elseif ($isPrivate === 1 && $session['role'] === 'admin') {
        // Hidden + organiser: full detail
        $stmt = $pdo->prepare(
            "SELECT calendar_id, user_id, day, slot, status
             FROM availability
             WHERE calendar_id = :cid AND day BETWEEN :f AND :t{$blockedSql}"
        );
        $stmt->execute($allParams);
        $rows = $stmt->fetchAll();
    } else {
        // Hidden member or Blind (any role): own rows + anonymous summary
        $stmt = $pdo->prepare(
            "SELECT calendar_id, user_id, day, slot, status
             FROM availability
             WHERE calendar_id = :cid AND user_id = :uid AND day BETWEEN :f AND :t"
        );
        $stmt->execute([':cid' => $calId, ':uid' => $session['user_id'], ':f' => $from, ':t' => $to]);
        $rows = $stmt->fetchAll();
        $summary = buildAvailabilitySummary($pdo, $calId, $from, $to, $skipBlocked);
    }

    respond(200, ['status' => 'success', 'rows' => $rows, 'summary' => $summary]);
}

// Save availability changes
if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    // Need statuses_json to validate per-calendar status range (1..5 supported).
    $bookingCols = bookingColumnsReady($pdo) ? ', slot_capacity, max_per_user, bookings_closed' : '';
    $stmtC = $pdo->prepare(
        "SELECT id, statuses_json, slots_json, start_date, end_date, chosen_date, chosen_slot{$bookingCols}
         FROM calendars WHERE token = :t"
    );
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    $isBooking = bookingSettingsFromRow($cal)['capacity'] !== null;

    // Block saves if the organiser has locked in a chosen slot (calendar is frozen)
    if (!empty($cal['chosen_date']) && !empty($cal['chosen_slot'])) {
        respond(403, ['status' => 'error', 'message' => 'This calendar has been finalised. The organiser has locked in a date and slot.']);
    }

    // Determine the maximum allowed status value for this calendar.
    // Statuses are stored as integers: 0 = NULL, 1..N = per-calendar options (1..5 options supported).
    $rawStatuses = null;
    if (isset($cal['statuses_json']) && is_string($cal['statuses_json']) && trim($cal['statuses_json']) !== '') {
        $decoded = json_decode($cal['statuses_json'], true);
        if (is_array($decoded)) $rawStatuses = $decoded;
    }
    [$okStatuses, $normStatuses] = validateStatusesArray($rawStatuses);
    // Fallback to 3 if the calendar has no valid custom statuses.
    $maxStatus = ($okStatuses && is_array($normStatuses) && count($normStatuses) >= 1 && count($normStatuses) <= 5)
        ? count($normStatuses)
        : 3;

    $session = requireSession($pdo, $calId);

    $userId = (int)($_POST['user_id'] ?? 0);
    $changes = $_POST['changes'] ?? null;
    if ($userId <= 0 || !is_array($changes)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid request']);
    }

    // Members can only save themselves. Admin can save anyone.
    if ($session['role'] !== 'admin' && $session['user_id'] !== $userId) {
        respond(403, ['status' => 'error', 'message' => 'Not permitted']);
    }

    // Validate that user belongs to this calendar
    $stmtU = $pdo->prepare("SELECT id FROM users WHERE id = :uid AND calendar_id = :cid");
    $stmtU->execute([':uid' => $userId, ':cid' => $calId]);
    if (!$stmtU->fetch()) respond(404, ['status' => 'error', 'message' => 'User not found']);

    if ($isBooking) {
        $calSlots = json_decode((string)($cal['slots_json'] ?? ''), true);
        $calSlots = is_array($calSlots) ? array_values(array_filter($calSlots, 'is_string')) : [];
        $pdo->beginTransaction();
        try {
            // Row lock: concurrent bookings on this calendar are checked one at a time
            $booking = bookingLockCalendar($pdo, $calId);
            if ($booking['closed'] && $session['role'] !== 'admin') {
                $pdo->rollBack();
                respond(403, ['status' => 'error', 'message' => 'Bookings are closed.', 'code' => 'BOOKINGS_CLOSED']);
            }
            $changes = calendarDropHiddenDays($pdo, $calId, $changes);
            $exempt = $session['role'] === 'admin' && $session['user_id'] === $userId;
            $rejected = bookingApplyChanges(
                $pdo, $calId, $userId, $booking, $changes, $calSlots,
                (string)$cal['start_date'], (string)$cal['end_date'], $exempt
            );
            calendarTouch($pdo, $calId);
            touchGroupForCalendar($pdo, $calId);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            respond(400, ['status' => 'error', 'message' => 'Failed to save changes']);
        }
        respond(200, ['status' => 'success', 'rejected' => $rejected]);
    }

    // Transaction: apply changes
    $pdo->beginTransaction();
    try {
        $changes = calendarDropHiddenDays($pdo, $calId, $changes);
        $ins = $pdo->prepare(
            "INSERT INTO availability (calendar_id, user_id, day, slot, status)
             VALUES (:cid, :uid, :day, :slot, :st)
             ON DUPLICATE KEY UPDATE status = VALUES(status)"
        );
        $del = $pdo->prepare(
            "DELETE FROM availability
             WHERE calendar_id = :cid AND user_id = :uid AND day = :day AND slot = :slot"
        );

        foreach ($changes as $day => $slots) {
            if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                throw new RuntimeException('Invalid day');
            }
            if (!is_array($slots)) {
                throw new RuntimeException('Invalid slots');
            }
            foreach ($slots as $slot => $st) {
                $slot = trim(preg_replace('/\s+/', ' ', (string)$slot));
                if ($slot === '' || strlen($slot) > 20) {
                    throw new RuntimeException('Invalid slot');
                }
                $stNum = (int)$st;
                if ($stNum === 0) {
                    $del->execute([':cid' => $calId, ':uid' => $userId, ':day' => $day, ':slot' => $slot]);
                } else {
                    if ($stNum < 1 || $stNum > $maxStatus) {
                        throw new RuntimeException('Invalid status');
                    }
                    $ins->execute([':cid' => $calId, ':uid' => $userId, ':day' => $day, ':slot' => $slot, ':st' => $stNum]);
                }
            }
        }

        calendarTouch($pdo, $calId);
        touchGroupForCalendar($pdo, $calId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        respond(400, ['status' => 'error', 'message' => 'Failed to save changes']);
    }

    respond(200, ['status' => 'success']);
}

// Reset user availability (self or admin)
// Authenticated users can reset their own availability.
// Admin can reset any user's availability.
if ($action === 'reset_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    $session = requireSession($pdo, $calId);

    $targetId = (int)($_POST['user_id'] ?? 0);
    if ($targetId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid request']);

    // Members can only reset themselves; admin can reset anyone
    if ($session['role'] !== 'admin' && $session['user_id'] !== $targetId) {
        respond(403, ['status' => 'error', 'message' => 'Not permitted']);
    }

    if ($session['role'] !== 'admin' && bookingColumnsReady($pdo)) {
        $stmtB = $pdo->prepare("SELECT slot_capacity, max_per_user, bookings_closed FROM calendars WHERE id = :cid");
        $stmtB->execute([':cid' => $calId]);
        if (bookingSettingsFromRow($stmtB->fetch() ?: [])['closed']) {
            respond(403, ['status' => 'error', 'message' => 'Bookings are closed.', 'code' => 'BOOKINGS_CLOSED']);
        }
    }

    $stmt = $pdo->prepare("DELETE FROM availability WHERE calendar_id = :cid AND user_id = :uid");
    $stmt->execute([':cid' => $calId, ':uid' => $targetId]);

    calendarTouch($pdo, $calId);

    $eventType = ($session['user_id'] === $targetId) ? 'USER_RESET_SELF' : 'ADMIN_RESET_USER';
    logSecurityEvent($eventType, ['actor_id' => $session['user_id'], 'target_id' => $targetId, 'calendar_id' => $calId]);

    respond(200, ['status' => 'success']);
}

/**
 * Reset ALL availability for ALL users in a calendar (admin only)
 * Requires double confirmation on frontend (confirm + type "RESET")
 */
if ($action === 'reset_all' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can do that']);
    }

    // Require confirmation code from frontend
    $confirmCode = trim($_POST['confirm_code'] ?? '');
    if (strtoupper($confirmCode) !== 'RESET') {
        respond(400, ['status' => 'error', 'message' => 'Invalid confirmation code']);
    }

    // Delete ALL availability for this calendar
    $stmt = $pdo->prepare("DELETE FROM availability WHERE calendar_id = :cid");
    $stmt->execute([':cid' => $calId]);
    $deletedCount = $stmt->rowCount();

    calendarTouch($pdo, $calId);

    logSecurityEvent('ADMIN_RESET_ALL', ['actor_id' => $session['user_id'], 'calendar_id' => $calId, 'deleted_rows' => $deletedCount]);

    respond(200, ['status' => 'success', 'deleted' => $deletedCount]);
}

// =========================================================================
// SITE ADMIN ENDPOINTS
// These endpoints require the site admin password from config.php
// =========================================================================

/**
 * Verify site admin password and return session token.
 * Password is stored in config.php as $config['admin']['password']
 */
if ($action === 'admin_login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    checkAdminLoginLockout($pdo, $config);

    $password = trim((string)($_POST['password'] ?? ''));
    
    if ($password === '') {
        respond(400, ['status' => 'error', 'message' => 'Password required']);
    }

    // Get admin password from config
    $adminPassword = (string)($config['admin']['password'] ?? '');
    if ($adminPassword === '') {
        logSecurityEvent('ADMIN_LOGIN_FAILED', ['reason' => 'No admin password configured']);
        respond(500, ['status' => 'error', 'message' => 'WhenRUFree admin is not configured']);
    }

    // Verify password (supports both plain text and hashed)
    $valid = false;
    if (strlen($adminPassword) === 60 && strpos($adminPassword, '$2') === 0) {
        // Password is hashed with password_hash()
        $valid = password_verify($password, $adminPassword);
    } else {
        // Plain text comparison (less secure, but simple for initial setup)
        $valid = hash_equals($adminPassword, $password);
    }

    if (!$valid) {
        recordAdminLoginFailedAttempt($pdo, $config);
        logSecurityEvent('ADMIN_LOGIN_FAILED', ['reason' => 'Invalid password']);
        respond(401, ['status' => 'error', 'message' => 'Invalid password']);
    }

    resetAdminLoginAttempts($pdo);

    logSecurityEvent('ADMIN_LOGIN_SUCCESS', ['method' => 'password']);

    respond(200, ['status' => 'success'] + adminIssueSession());
}

/**
 * Open the admin panel with the signed-in account when its id is listed in
 * config.php admin.account_ids. The password login above stays as a fallback.
 */
if ($action === 'admin_login_account' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $allowed = adminAccountIds($config);
    if (!$allowed || !accountsTablesReady($pdo)) {
        respond(403, ['status' => 'error', 'code' => 'ADMIN_ACCOUNT_OFF', 'message' => 'WhenRUFree admin sign-in with an account is not set up.']);
    }

    $acct = accountCurrent($pdo);
    if ($acct === null) {
        respond(401, ['status' => 'error', 'code' => 'ACCOUNT_REQUIRED', 'message' => 'Sign in to When RU Free first.']);
    }
    // A test user must never reach the panel, even if its id is listed in admin.account_ids:
    // opening it from the Accounts tab would otherwise hand it full admin rights.
    if (accountIsAdminCreated($pdo, (int)$acct['id'])) {
        logSecurityEvent('ADMIN_ACCOUNT_DENIED', ['account_id' => $acct['id'], 'reason' => 'test_user']);
        respond(403, ['status' => 'error', 'code' => 'NOT_ADMIN', 'message' => 'Test users cannot open the WhenRUFree admin panel.']);
    }
    if (!in_array($acct['id'], $allowed, true)) {
        logSecurityEvent('ADMIN_ACCOUNT_DENIED', ['account_id' => $acct['id']]);
        respond(403, ['status' => 'error', 'code' => 'NOT_ADMIN', 'message' => 'This account is not a WhenRUFree admin.']);
    }

    logSecurityEvent('ADMIN_LOGIN_SUCCESS', ['method' => 'account', 'account_id' => $acct['id']]);

    respond(200, ['status' => 'success'] + adminIssueSession());
}

/**
 * Get list of all calendars for admin panel
 */
if ($action === 'admin_calendars' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();

    $emojiCols = accessTablesReady($pdo)
        ? 'c.access_emoji, g.access_emoji AS group_access_emoji,'
        : 'NULL AS access_emoji, NULL AS group_access_emoji,';
    $bookingCol = bookingColumnsReady($pdo) ? 'c.slot_capacity,' : 'NULL AS slot_capacity,';
    $sql = "
        SELECT 
            c.id,
            c.token,
            c.title,
            c.category,
            c.created_at,
            c.last_activity,
            c.never_expires,
            {$emojiCols}
            {$bookingCol}
            c.group_id,
            g.token AS group_token,
            g.title AS group_title,
            COUNT(DISTINCT u.id) AS user_count
        FROM calendars c
        LEFT JOIN users u ON u.calendar_id = c.id
        LEFT JOIN `groups` g ON g.id = c.group_id
        GROUP BY c.id
        ORDER BY c.id DESC
    ";
    
    $stmt = $pdo->query($sql);
    $calendars = $stmt->fetchAll();

    // Convert never_expires to int for JS
    foreach ($calendars as &$cal) {
        $cal['never_expires'] = (int)($cal['never_expires'] ?? 0);
        $cal['user_count'] = (int)($cal['user_count'] ?? 0);
        $cal['group_id'] = $cal['group_id'] !== null ? (int)$cal['group_id'] : null;
        $cal['access_emoji'] = $cal['access_emoji'] !== null ? (int)$cal['access_emoji'] : null;
        $cal['group_access_emoji'] = $cal['group_access_emoji'] !== null ? (int)$cal['group_access_emoji'] : null;
        $cal['slot_capacity'] = $cal['slot_capacity'] !== null ? (int)$cal['slot_capacity'] : null;
    }
    unset($cal);

    respond(200, [
        'status' => 'success',
        'calendars' => $calendars,
        'csrf_token' => generateCsrfToken()
    ]);
}

/**
 * Set never_expires flag for a calendar
 */
if ($action === 'admin_set_permanent' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $calendarId = (int)($_POST['calendar_id'] ?? 0);
    $neverExpires = (int)($_POST['never_expires'] ?? 0);

    if ($calendarId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid calendar ID']);
    }

    // Verify calendar exists
    $stmt = $pdo->prepare("SELECT id FROM calendars WHERE id = :id");
    $stmt->execute([':id' => $calendarId]);
    if (!$stmt->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    }

    // Update never_expires flag
    $stmt = $pdo->prepare("UPDATE calendars SET never_expires = :ne WHERE id = :id");
    $stmt->execute([':ne' => $neverExpires ? 1 : 0, ':id' => $calendarId]);

    logSecurityEvent('ADMIN_SET_PERMANENT', [
        'calendar_id' => $calendarId,
        'never_expires' => $neverExpires ? 1 : 0
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * Delete a calendar (admin only)
 */
if ($action === 'admin_delete_calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $calendarId = (int)($_POST['calendar_id'] ?? 0);

    if ($calendarId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid calendar ID']);
    }

    // Verify calendar exists
    $stmt = $pdo->prepare("SELECT id, token, title FROM calendars WHERE id = :id");
    $stmt->execute([':id' => $calendarId]);
    $cal = $stmt->fetch();
    if (!$cal) {
        respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    }

    // Delete calendar (cascades to users, sessions, availability)
    $stmt = $pdo->prepare("DELETE FROM calendars WHERE id = :id");
    $stmt->execute([':id' => $calendarId]);
    // Member-to-member reports go with the calendar; reports about an organiser are kept
    reportsDeleteForCalendar($pdo, $calendarId);

    logSecurityEvent('ADMIN_DELETE_CALENDAR', [
        'calendar_id' => $calendarId,
        'token' => $cal['token'],
        'title' => $cal['title']
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * Get list of all Hubs (groups) for admin panel
 */
if ($action === 'admin_groups' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();

    $emojiCol = accessTablesReady($pdo) ? 'g.access_emoji' : 'NULL AS access_emoji';
    $sql = "
        SELECT g.id, g.token, g.title, g.organiser_name,
               g.created_at, g.last_activity, g.never_expires, g.locked_until, {$emojiCol},
               COUNT(c.id) AS calendar_count
        FROM `groups` g
        LEFT JOIN calendars c ON c.group_id = g.id
        GROUP BY g.id
        ORDER BY g.id DESC
    ";

    $stmt = $pdo->query($sql);
    $groups = $stmt->fetchAll();

    foreach ($groups as &$group) {
        $group['never_expires'] = (int)($group['never_expires'] ?? 0);
        $group['calendar_count'] = (int)($group['calendar_count'] ?? 0);
        $group['locked_seconds'] = pinLockoutRemaining($group['locked_until'] ?? null);
        $group['access_emoji'] = $group['access_emoji'] !== null ? (int)$group['access_emoji'] : null;
        unset($group['locked_until']);
    }
    unset($group);

    respond(200, [
        'status' => 'success',
        'groups' => $groups,
        'csrf_token' => generateCsrfToken()
    ]);
}

/**
 * List child calendars for a Hub (super admin only)
 */
if ($action === 'admin_group_calendars' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();

    $groupId = (int)($_GET['group_id'] ?? 0);
    if ($groupId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid group ID']);
    }

    $stmtG = $pdo->prepare("SELECT id FROM `groups` WHERE id = :id");
    $stmtG->execute([':id' => $groupId]);
    if (!$stmtG->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    }

    $sql = "
        SELECT c.id, c.token, c.title, c.created_at, c.last_activity,
               COUNT(DISTINCT u.id) AS user_count
        FROM calendars c
        LEFT JOIN users u ON u.calendar_id = c.id
        WHERE c.group_id = :gid
        GROUP BY c.id
        ORDER BY c.id DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':gid' => $groupId]);
    $calendars = $stmt->fetchAll();

    foreach ($calendars as &$cal) {
        $cal['user_count'] = (int)($cal['user_count'] ?? 0);
    }

    respond(200, ['status' => 'success', 'calendars' => $calendars]);
}

/**
 * Set never_expires flag for a Hub (group)
 */
if ($action === 'admin_set_group_permanent' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $groupId = (int)($_POST['group_id'] ?? 0);
    $neverExpires = (int)($_POST['never_expires'] ?? 0);

    if ($groupId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid group ID']);
    }

    $stmt = $pdo->prepare("SELECT id FROM `groups` WHERE id = :id");
    $stmt->execute([':id' => $groupId]);
    if (!$stmt->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    }

    $stmt = $pdo->prepare("UPDATE `groups` SET never_expires = :ne WHERE id = :id");
    $stmt->execute([':ne' => $neverExpires ? 1 : 0, ':id' => $groupId]);

    logSecurityEvent('ADMIN_SET_GROUP_PERMANENT', [
        'group_id' => $groupId,
        'never_expires' => $neverExpires ? 1 : 0
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * Delete a Hub (group) ??? detaches child calendars, does not delete them
 */
if ($action === 'admin_delete_group' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $groupId = (int)($_POST['group_id'] ?? 0);

    if ($groupId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid group ID']);
    }

    $stmt = $pdo->prepare("SELECT id, token, title FROM `groups` WHERE id = :id");
    $stmt->execute([':id' => $groupId]);
    $group = $stmt->fetch();
    if (!$group) {
        respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    }

    $stmt = $pdo->prepare("DELETE FROM `groups` WHERE id = :id");
    $stmt->execute([':id' => $groupId]);

    logSecurityEvent('ADMIN_DELETE_GROUP', [
        'group_id' => $groupId,
        'token' => $group['token'],
        'title' => $group['title']
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * List all users for a specific calendar (super admin only)
 * Returns user id, display_name, and role for inline display in admin panel.
 */
if ($action === 'admin_list_users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();

    $calendarId = (int)($_GET['calendar_id'] ?? 0);
    if ($calendarId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid calendar ID']);
    }

    // Verify calendar exists
    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE id = :id");
    $stmtC->execute([':id' => $calendarId]);
    if (!$stmtC->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    }

    $accountCol = accountsTablesReady($pdo) ? ', (account_id IS NOT NULL) AS has_account' : ', 0 AS has_account';
    $accountCol .= membersTablesReady($pdo) ? ', blocked' : ', 0 AS blocked';
    $stmtU = $pdo->prepare(
        "SELECT id, display_name, role, locked_until{$accountCol} FROM users WHERE calendar_id = :cid ORDER BY role DESC, created_at ASC"
    );
    $stmtU->execute([':cid' => $calendarId]);
    $users = $stmtU->fetchAll();

    foreach ($users as &$u) {
        $u['locked_seconds'] = pinLockoutRemaining($u['locked_until'] ?? null);
        $u['has_account'] = (int)$u['has_account'] === 1;
        $u['blocked'] = (int)$u['blocked'] === 1;
        unset($u['locked_until']);
    }
    unset($u);

    respond(200, ['status' => 'success', 'users' => $users]);
}

/**
 * Clear a calendar user's PIN lockout and escalation level (super admin only)
 */
if ($action === 'admin_unlock_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $calendarId = (int)($_POST['calendar_id'] ?? 0);
    $userId = (int)($_POST['user_id'] ?? 0);
    if ($calendarId <= 0 || $userId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid calendar or user ID']);
    }

    $stmtU = $pdo->prepare("SELECT id FROM users WHERE id = :uid AND calendar_id = :cid");
    $stmtU->execute([':uid' => $userId, ':cid' => $calendarId]);
    if (!$stmtU->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'User not found in this calendar']);
    }

    resetFailedAttempts($pdo, $userId);
    logSecurityEvent('ADMIN_UNLOCK_USER', ['calendar_id' => $calendarId, 'user_id' => $userId]);

    respond(200, ['status' => 'success']);
}

/**
 * Clear a Hub organiser's PIN lockout and escalation level (super admin only)
 */
if ($action === 'admin_unlock_group' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $groupId = (int)($_POST['group_id'] ?? 0);
    if ($groupId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid group ID']);
    }

    $stmt = $pdo->prepare("SELECT id FROM `groups` WHERE id = :id");
    $stmt->execute([':id' => $groupId]);
    if (!$stmt->fetch()) {
        respond(404, ['status' => 'error', 'message' => 'Hub not found']);
    }

    resetGroupFailedAttempts($pdo, $groupId);
    logSecurityEvent('ADMIN_UNLOCK_GROUP', ['group_id' => $groupId]);

    respond(200, ['status' => 'success']);
}

/**
 * Remove the access emoji from a calendar or Hub (super admin only), e.g. when the organiser
 * has forgotten it. Existing grants are deleted.
 */
if ($action === 'admin_set_access_emoji' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    if (!accessTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Access emoji is not available yet']);

    $kind = (string)($_POST['kind'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if (!in_array($kind, ['calendar', 'group'], true) || $id <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid request']);
    }
    if (($_POST['emoji'] ?? null) !== null) {
        respond(400, ['status' => 'error', 'message' => 'Only the WhenRUFree admin can remove an emoji']);
    }

    $table = $kind === 'calendar' ? 'calendars' : '`groups`';
    $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE id = :id");
    $stmt->execute([':id' => $id]);
    if (!$stmt->fetch()) {
        respond(404, ['status' => 'error', 'message' => $kind === 'calendar' ? 'Calendar not found' : 'Hub not found']);
    }

    accessSetEmoji($pdo, $kind, $id, null);
    logSecurityEvent('ADMIN_ACCESS_EMOJI_CLEARED', ['kind' => $kind, 'id' => $id]);

    respond(200, ['status' => 'success']);
}

/**
 * Delete a specific user from a calendar (super admin only)
 * Cascades to availability and sessions via foreign keys.
 */
if ($action === 'admin_delete_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    $calendarId = (int)($_POST['calendar_id'] ?? 0);
    $userId = (int)($_POST['user_id'] ?? 0);

    if ($calendarId <= 0 || $userId <= 0) {
        respond(400, ['status' => 'error', 'message' => 'Invalid calendar or user ID']);
    }

    // Verify user belongs to this calendar
    $stmtU = $pdo->prepare("SELECT id, display_name, role, account_id FROM users WHERE id = :uid AND calendar_id = :cid");
    $stmtU->execute([':uid' => $userId, ':cid' => $calendarId]);
    $user = $stmtU->fetch();
    if (!$user) {
        respond(404, ['status' => 'error', 'message' => 'User not found in this calendar']);
    }

    // Delete user (cascades to availability and sessions)
    $stmtD = $pdo->prepare("DELETE FROM users WHERE id = :uid AND calendar_id = :cid");
    $stmtD->execute([':uid' => $userId, ':cid' => $calendarId]);

    calendarTouch($pdo, (int)$calendarId);

    logSecurityEvent('ADMIN_DELETE_USER', [
        'calendar_id' => $calendarId,
        'user_id' => $userId,
        'display_name' => $user['display_name'],
        'role' => $user['role']
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * Accounts overview (super admin only): totals, which sign-in methods are configured, and the
 * 100 most recently seen accounts (optionally filtered by username prefix).
 */
if ($action === 'admin_accounts' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();
    $methods = [
        'google' => oauthProviderEnabled($config, 'google'),
        'facebook' => oauthProviderEnabled($config, 'facebook'),
        'passkey' => true,
    ];
    if (!accountsTablesReady($pdo)) {
        respond(200, ['status' => 'success', 'available' => false, 'methods' => $methods, 'totals' => null, 'accounts' => []]);
    }

    $totals = [
        'accounts' => (int)$pdo->query("SELECT COUNT(*) FROM accounts")->fetchColumn(),
        'active_30d' => (int)$pdo->query("SELECT COUNT(*) FROM accounts WHERE last_seen_at > DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn(),
        'google' => (int)$pdo->query("SELECT COUNT(*) FROM account_identities WHERE provider = 'google'")->fetchColumn(),
        'facebook' => (int)$pdo->query("SELECT COUNT(*) FROM account_identities WHERE provider = 'facebook'")->fetchColumn(),
        'passkeys' => (int)$pdo->query("SELECT COUNT(*) FROM account_passkeys")->fetchColumn(),
        'unclaimed_names' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE account_id IS NULL AND pin_hash IS NOT NULL")->fetchColumn(),
        'unclaimed_hubs' => (int)$pdo->query("SELECT COUNT(*) FROM `groups` WHERE organiser_account_id IS NULL AND organiser_pin_hash IS NOT NULL")->fetchColumn(),
    ];

    $q = strtolower(trim((string)($_GET['q'] ?? '')));
    $where = '';
    $params = [];
    if ($q !== '') {
        if (!preg_match('/^[a-z0-9_]{1,20}$/', $q)) respond(400, ['status' => 'error', 'message' => 'Invalid search']);
        $where = 'WHERE a.username LIKE :q';
        $params[':q'] = $q . '%';
    }
    $testSelect = adminTestUsersReady($pdo) ? ', a.created_by_admin' : ', 0 AS created_by_admin';
    $plansReady = plansTablesReady($pdo);
    if ($plansReady) planExpireCredits($pdo, $config);
    $testSelect .= $plansReady ? ', a.pass_until, a.extra_credits' : ', NULL AS pass_until, 0 AS extra_credits';
    $stmt = $pdo->prepare(
        "SELECT a.id, a.username, a.display_name, a.created_at, a.last_seen_at,
                (SELECT COUNT(*) FROM users u WHERE u.account_id = a.id) AS calendar_count,
                (SELECT COUNT(*) FROM `groups` g WHERE g.organiser_account_id = a.id) AS hub_count
                {$testSelect}
         FROM accounts a {$where}
         ORDER BY a.last_seen_at DESC LIMIT 100"
    );
    $stmt->execute($params);
    $accounts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $accounts[] = [
            'id' => (int)$r['id'],
            'username' => $r['username'],
            'display_name' => $r['display_name'],
            'created_at' => (string)$r['created_at'],
            'last_seen_at' => (string)$r['last_seen_at'],
            'calendar_count' => (int)$r['calendar_count'],
            'hub_count' => (int)$r['hub_count'],
            'is_test' => (int)$r['created_by_admin'] === 1,
            'pass_until' => $r['pass_until'],
            'extra_credits' => (int)$r['extra_credits'],
        ];
    }
    respond(200, ['status' => 'success', 'available' => true, 'plans_available' => $plansReady,
        'methods' => $methods, 'totals' => $totals, 'accounts' => $accounts]);
}

/** Set an account's pass end date and extra calendars by hand: gifts, refunds and problems (super admin only). */
if ($action === 'admin_set_plan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    if (!plansTablesReady($pdo)) {
        respond(503, ['status' => 'error', 'message' => 'Run migrations/019_paid_plans.sql first']);
    }
    $accountId = (int)($_POST['account_id'] ?? 0);
    $until = trim((string)($_POST['pass_until'] ?? ''));
    if ($until !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $until, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
        respond(400, ['status' => 'error', 'message' => 'Use a date like 2027-12-31, or leave it blank for no pass']);
    }
    $credits = filter_var($_POST['extra_credits'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 99]]);
    if ($credits === false) respond(400, ['status' => 'error', 'message' => 'Extra calendars must be 0 to 99']);
    $stmt = $pdo->prepare('SELECT id FROM accounts WHERE id = :id');
    $stmt->execute([':id' => $accountId]);
    if (!$stmt->fetchColumn()) respond(404, ['status' => 'error', 'message' => 'Account not found']);

    $creditsReady = planCreditsReady($pdo);
    $pdo->beginTransaction();
    try {
        $stmtH = $pdo->prepare('SELECT extra_credits FROM accounts WHERE id = :id FOR UPDATE');
        $stmtH->execute([':id' => $accountId]);
        $held = (int)$stmtH->fetchColumn();
        if ($creditsReady) {
            $held = planSyncCredits($pdo, $accountId, $held);
            if ($credits < $held) planDropCredits($pdo, $accountId, $held - $credits);
            $expires = plansEnabled($pdo, $config) ? planCreditExpiry($pdo) : null;
            for ($i = $held; $i < $credits; $i++) planAddCredit($pdo, $accountId, $expires);
        }
        $pdo->prepare('UPDATE accounts SET pass_until = :pu, extra_credits = :ec WHERE id = :id')
            ->execute([':pu' => $until !== '' ? $until : null, ':ec' => $credits, ':id' => $accountId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    logSecurityEvent('ADMIN_SET_PLAN', ['account_id' => $accountId, 'pass_until' => $until, 'extra_credits' => $credits]);
    respond(200, ['status' => 'success', 'pass_until' => $until !== '' ? $until : null, 'extra_credits' => $credits]);
}

// -------------------------
// Test users: accounts created from this panel, used only for testing
// -------------------------

/** List the test users. */
if ($action === 'admin_test_users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();
    accountRequireTables($pdo);
    if (!adminTestUsersReady($pdo)) {
        respond(200, ['status' => 'success', 'available' => false, 'users' => []]);
    }
    respond(200, ['status' => 'success', 'available' => true, 'users' => accountListTestUsers($pdo)]);
}

/**
 * Create one test user, or a numbered batch (super admin only). A test user has no sign-in
 * method of its own, so it can only ever be entered from this panel.
 */
if ($action === 'admin_create_test_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    accountRequireTables($pdo);
    adminTestUsersRequire($pdo);
    enforceActionRateLimit($pdo, clientIp(), 'atu' . gmdate('YmdH'), 60, 'Too many test users created from here. Try again later.');

    // allowReserved: test users may want names like "admin" or "test" for realistic testing
    $username = accountNormaliseUsername($_POST['username'] ?? '', true);
    if ($username === null) {
        respond(400, ['status' => 'error', 'message' => 'Username must be 3-20 characters: a-z, 0-9 or _.']);
    }
    $displayName = accountNormaliseName($_POST['display_name'] ?? '');
    if ($displayName === null) {
        respond(400, ['status' => 'error', 'message' => "Name must use letters, numbers, spaces, ' or - (up to 32)."]);
    }

    $count = (int)($_POST['count'] ?? 1);
    if ($count < 1) $count = 1;
    if ($count > 10) $count = 10;

    $created = [];
    for ($i = 1; $i <= $count; $i++) {
        $uname = accountFreeTestUsername($pdo, $username . ($count > 1 ? (string)$i : ''));
        if ($uname === null) {
            respond(500, ['status' => 'error', 'message' => 'Could not find a free username. Try a different one.']);
        }
        // Number the display name too, so a batch stays readable in the list below
        $dname = $count > 1 ? (accountNormaliseName($displayName . ' ' . $i) ?? $displayName) : $displayName;
        $id = accountCreateTestUser($pdo, $uname, $dname);
        $created[] = ['id' => $id, 'username' => $uname, 'display_name' => $dname];
    }

    logSecurityEvent('ADMIN_CREATE_TEST_USER', ['created' => count($created), 'ids' => array_column($created, 'id')]);
    respond(200, ['status' => 'success', 'created' => $created, 'users' => accountListTestUsers($pdo)]);
}

/** Remove every test user in one go (super admin only). */
if ($action === 'admin_delete_test_users' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    accountRequireTables($pdo);
    adminTestUsersRequire($pdo);

    $ids = accountTestUserIds($pdo);
    foreach ($ids as $id) {
        accountDelete($pdo, $id);
    }
    logSecurityEvent('ADMIN_DELETE_TEST_USERS', ['deleted' => count($ids)]);
    respond(200, ['status' => 'success', 'deleted' => count($ids)]);
}

/**
 * Open a test user in this browser (super admin only). Only accounts flagged created_by_admin
 * can be opened, so no real person's account is reachable this way.
 */
if ($action === 'admin_impersonate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    accountRequireTables($pdo);
    adminTestUsersRequire($pdo);

    $targetId = (int)($_POST['account_id'] ?? 0);
    if ($targetId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid account ID']);
    if (!accountIsAdminCreated($pdo, $targetId)) {
        logSecurityEvent('ADMIN_IMPERSONATE_DENIED', ['account_id' => $targetId]);
        respond(403, ['status' => 'error', 'message' => 'Only test users added from this panel can be opened.']);
    }

    // Remember where to return. The account cookie swap does not touch the PHP session, which
    // holds both the admin token and this marker. A password-only admin has no account to
    // return to, so there is nothing to remember and "return" just signs the test user out.
    // Only set it once, and never to another test user: chaining test users without returning
    // first must still remember the admin's own account, not the previous test user.
    $current = accountCurrent($pdo);
    $currentIsTest = $current !== null && accountIsAdminCreated($pdo, (int)$current['id']);
    if ($current !== null && !$currentIsTest && empty($_SESSION['wruf_impersonator'])) {
        $_SESSION['wruf_impersonator'] = (int)$current['id'];
    }

    accountCreateSession($pdo, $targetId);
    logSecurityEvent('ADMIN_IMPERSONATE', ['account_id' => $targetId]);
    respond(200, ['status' => 'success', 'account_id' => $targetId]);
}

/**
 * Leave the test user and hand the browser back to the admin's own account.
 * Deliberately does not require an admin session: the panel is normally open in the same tab
 * during impersonation, but a new tab has no admin token and should still be able to return.
 * Authority comes from the session marker set by admin_impersonate, and the worst case for
 * anyone else is simply signing the test user out.
 */
if ($action === 'admin_impersonate_end' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    accountRequireTables($pdo);

    startSecureSession();
    $back = (int)($_SESSION['wruf_impersonator'] ?? 0);
    unset($_SESSION['wruf_impersonator']);

    accountLogout($pdo);

    if ($back > 0) {
        $stmt = $pdo->prepare("SELECT 1 FROM accounts WHERE id = :id");
        $stmt->execute([':id' => $back]);
        if ($stmt->fetchColumn()) {
            accountCreateSession($pdo, $back);
            logSecurityEvent('ADMIN_IMPERSONATE_END', ['account_id' => $back]);
            respond(200, ['status' => 'success', 'restored' => true]);
        }
    }

    logSecurityEvent('ADMIN_IMPERSONATE_END', ['account_id' => 0]);
    respond(200, ['status' => 'success', 'restored' => false]);
}

/**
 * Reports queue (super admin only): reports sent by organisers when blocking someone, open
 * first, newest first. The reported account's private username is included here and nowhere else.
 */
if ($action === 'admin_reports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();
    if (!reportsTablesReady($pdo)) {
        respond(200, ['status' => 'success', 'available' => false, 'open' => 0, 'reports' => []]);
    }
    respond(200, [
        'status' => 'success',
        'available' => true,
        'open' => reportsOpenCount($pdo),
        'reasons' => reportReasons(),
        'reports' => reportList($pdo),
    ]);
}

/**
 * Decide a report (super admin only): 'dismiss' closes it and leaves the person alone, or
 * 'delete' removes their account (same as the person deleting it themselves) and closes it.
 */
if ($action === 'admin_report_decide' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    if (!reportsTablesReady($pdo)) respond(503, ['status' => 'error', 'message' => 'Reporting is not available yet']);
    $reportId = (int)($_POST['report_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    if (!in_array($decision, ['dismiss', 'delete'], true)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid decision']);
    }
    $report = reportFind($pdo, $reportId);
    if (!$report) respond(404, ['status' => 'error', 'message' => 'Report not found']);
    if ((string)$report['status'] !== 'open') respond(409, ['status' => 'error', 'message' => 'That report is already closed']);

    if ($decision === 'delete') {
        accountRequireTables($pdo);
        $accountId = $report['account_id'] !== null ? (int)$report['account_id'] : 0;
        if ($accountId <= 0) {
            respond(400, ['status' => 'error', 'message' => 'That person has no account to delete. Dismiss the report instead.']);
        }
        $stmt = $pdo->prepare("SELECT 1 FROM accounts WHERE id = :id");
        $stmt->execute([':id' => $accountId]);
        if (!$stmt->fetchColumn()) respond(404, ['status' => 'error', 'message' => 'That account no longer exists']);
        accountDelete($pdo, $accountId);
        logSecurityEvent('ADMIN_REPORT_DELETE_ACCOUNT', ['report_id' => $reportId, 'account_id' => $accountId]);
        reportClose($pdo, $reportId, 'removed');
    } else {
        logSecurityEvent('ADMIN_REPORT_DISMISSED', ['report_id' => $reportId]);
        reportClose($pdo, $reportId, 'dismissed');
    }
    respond(200, ['status' => 'success', 'open' => reportsOpenCount($pdo)]);
}

/**
 * Delete an account (super admin only): same as the person deleting it themselves - calendars
 * and Hubs it organises, its names on other calendars, and all its sign-in data.
 */
if ($action === 'admin_delete_account' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    accountRequireTables($pdo);
    $accountId = (int)($_POST['account_id'] ?? 0);
    if ($accountId <= 0) respond(400, ['status' => 'error', 'message' => 'Invalid account ID']);
    $stmt = $pdo->prepare("SELECT 1 FROM accounts WHERE id = :id");
    $stmt->execute([':id' => $accountId]);
    if (!$stmt->fetchColumn()) respond(404, ['status' => 'error', 'message' => 'Account not found']);
    accountDelete($pdo, $accountId);
    logSecurityEvent('ADMIN_DELETE_ACCOUNT', ['account_id' => $accountId]);
    respond(200, ['status' => 'success']);
}

/**
 * Choose (lock in) a specific date+slot as the final decision (organiser only).
 * Sets chosen_date and chosen_slot on the calendar, freezing availability edits.
 */
if ($action === 'choose_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // Require organiser session
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can finalise a slot']);
    }
    if (bookingColumnsReady($pdo)) {
        $stmtB = $pdo->prepare("SELECT slot_capacity FROM calendars WHERE id = :cid");
        $stmtB->execute([':cid' => $calId]);
        if ($stmtB->fetchColumn() !== null) {
            respond(400, ['status' => 'error', 'message' => 'Booking calendars use Close bookings instead']);
        }
    }

    // Validate chosen_date (YYYY-MM-DD) and chosen_slot (non-empty string, max 50)
    $chosenDate = (string)($_POST['chosen_date'] ?? '');
    $chosenSlot = trim((string)($_POST['chosen_slot'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $chosenDate)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid date format']);
    }
    if ($chosenSlot === '' || mb_strlen($chosenSlot) > 50) {
        respond(400, ['status' => 'error', 'message' => 'Invalid slot']);
    }
    $stmtF = $pdo->prepare('SELECT date_filter_mode, date_filter_dates FROM calendars WHERE id = :id');
    $stmtF->execute([':id' => $calId]);
    if (calendarFilterHides(calendarFilter($stmtF->fetch() ?: []), $chosenDate)) {
        respond(400, ['status' => 'error', 'message' => 'Show this day before choosing it']);
    }

    $stmtU = $pdo->prepare(
        "UPDATE calendars SET chosen_date = :cd, chosen_slot = :cs, last_activity = NOW() WHERE id = :cid"
    );
    $stmtU->execute([':cd' => $chosenDate, ':cs' => $chosenSlot, ':cid' => $calId]);

    logSecurityEvent('CHOOSE_SLOT', [
        'calendar_id' => $calId,
        'actor_id' => $session['user_id'],
        'chosen_date' => $chosenDate,
        'chosen_slot' => $chosenSlot
    ]);

    respond(200, ['status' => 'success', 'chosen_date' => $chosenDate, 'chosen_slot' => $chosenSlot]);
}

/**
 * Unchoose (reopen) a previously locked-in slot (organiser only).
 * Nulls chosen_date and chosen_slot, allowing availability edits again.
 */
if ($action === 'unchoose_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();

    $stmtC = $pdo->prepare("SELECT id FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];

    // Require organiser session
    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can reopen the calendar']);
    }

    $stmtU = $pdo->prepare(
        "UPDATE calendars SET chosen_date = NULL, chosen_slot = NULL WHERE id = :cid"
    );
    $stmtU->execute([':cid' => $calId]);
    calendarTouch($pdo, $calId);

    logSecurityEvent('UNCHOOSE_SLOT', [
        'calendar_id' => $calId,
        'actor_id' => $session['user_id']
    ]);

    respond(200, ['status' => 'success']);
}

/**
 * Close or reopen bookings on a booking calendar (organiser only).
 * Closed: nobody can book or cancel; the organiser can still remove bookings and reset.
 */
if ($action === 'set_bookings_closed' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $token = requireToken();
    if (!bookingColumnsReady($pdo)) respond(400, ['status' => 'error', 'message' => 'Booking is not available yet']);

    $stmtC = $pdo->prepare("SELECT id, slot_capacity FROM calendars WHERE token = :t");
    $stmtC->execute([':t' => $token]);
    $cal = $stmtC->fetch();
    if (!$cal) respond(404, ['status' => 'error', 'message' => 'Calendar not found']);
    $calId = (int)$cal['id'];
    if ($cal['slot_capacity'] === null) respond(400, ['status' => 'error', 'message' => 'Not a booking calendar']);

    $session = requireSession($pdo, $calId);
    if ($session['role'] !== 'admin') {
        respond(403, ['status' => 'error', 'message' => 'Only the organiser can close bookings']);
    }

    $closed = !empty($_POST['closed']) ? 1 : 0;
    $pdo->prepare("UPDATE calendars SET bookings_closed = :c, last_activity = NOW() WHERE id = :cid")
        ->execute([':c' => $closed, ':cid' => $calId]);

    logSecurityEvent($closed ? 'BOOKINGS_CLOSED' : 'BOOKINGS_REOPENED', [
        'calendar_id' => $calId,
        'actor_id' => $session['user_id'],
    ]);

    respond(200, ['status' => 'success', 'bookings_closed' => (bool)$closed]);
}

/**
 * Public endpoint: return site config from the DB so index.js can
 * hydrate the setup page with admin-customised defaults.
 * No auth required - read-only public data, contains no secrets.
 * Falls back gracefully (returns empty object) if the table does not exist yet.
 */
if ($action === 'get_site_config' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Optional features whose migrations have been applied
    $features = [
        'access_emoji' => accessTablesReady($pdo),
        'booking' => bookingColumnsReady($pdo),
        'booking_total' => bookingColumnsReady($pdo) && bookingTotalColumnReady($pdo),
        'booking_styles' => bookingColumnsReady($pdo) && bookingStyleColumnsReady($pdo),
        'accounts' => accountsTablesReady($pdo),
        'hide_names' => membersTablesReady($pdo),
        'hub_add_policy' => hubAddPolicyColumnReady($pdo),
        'paid' => plansEnabled($pdo, $config),
    ];
    try {
        $stmt = $pdo->query("SELECT config_json FROM site_config WHERE id = 1 LIMIT 1");
        $row  = $stmt->fetch();
    } catch (Throwable $e) {
        // Table may not exist yet - silently return empty so index.js uses hardcoded defaults
        respond(200, ['status' => 'success', 'config' => ['paid' => plansPublicSettings($pdo, $config)], 'features' => $features]);
    }

    if (!$row || empty($row['config_json'])) {
        respond(200, ['status' => 'success', 'config' => ['paid' => plansPublicSettings($pdo, $config)], 'features' => $features]);
    }

    $cfg = json_decode((string)$row['config_json'], true);
    if (!is_array($cfg)) {
        respond(200, ['status' => 'success', 'config' => ['paid' => plansPublicSettings($pdo, $config)], 'features' => $features]);
    }

    // Older saved settings may hold limits higher than the app supports
    if (isset($cfg['options']['max'])) {
        $cfg['options']['max'] = max(1, min(STATUS_OPTIONS_MAX, (int)$cfg['options']['max']));
    }
    if (isset($cfg['dates']['max_range_days'])) {
        $cfg['dates']['max_range_days'] = max(1, min(DATE_RANGE_MAX_DAYS, (int)$cfg['dates']['max_range_days']));
    }

    // Public pages may show prices and limits. Stripe links stay off this reply.
    $cfg['paid'] = plansPublicSettings($pdo, $config);
    unset($cfg['server_backup']);

    respond(200, ['status' => 'success', 'config' => $cfg, 'features' => $features]);
}

/** Admin only: full Setup config, including Stripe Payment Link addresses. Never the webhook secret. */
if ($action === 'admin_get_config' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAdminSession();
    $cfg = siteConfigArray($pdo);
    $paid = plansConfig($config, $pdo);
    $cfg['paid'] = $paid['form'];
    // Admin > Setup shows the original wording as each bullet point's placeholder
    foreach (PLAN_POINTS as $plan => $defaults) {
        foreach ($defaults as $i => $default) $cfg['paid']['points'][$plan][$i]['default'] = $default;
    }
    $cfg['paid']['pass_per']['default'] = PLAN_PASS_PER;
    $cfg['server_backup'] = dbBackupSettings($cfg['server_backup'] ?? null);
    respond(200, [
        'status' => 'success',
        'config' => $cfg,
        'backup_status' => dbBackupStatus($config),
        'paid_status' => [
            'tables_ready' => plansTablesReady($pdo),
            'webhook_set' => $paid['webhook_secret'] !== '',
            'selling' => plansEnabled($pdo, $config),
        ],
    ]);
}

/** Admin only: make a fresh server backup now, without running any clean-up. */
if ($action === 'admin_backup_now' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();
    try {
        enforceActionRateLimit($pdo, clientIp(), 'bkp' . gmdate('YmdH'), 12, 'Too many backups this hour. Try again later.');
    } catch (PDOException $e) {
        respond(503, ['status' => 'error', 'message' => 'Service temporarily unavailable. Try again shortly.']);
    }
    $settings = dbBackupSettings(siteConfigArray($pdo)['server_backup'] ?? null);
    if (!$settings['enabled']) {
        respond(409, ['status' => 'error', 'message' => 'Tick Backups on and save first']);
    }
    session_write_close();
    ignore_user_abort(true);
    @set_time_limit(300);
    try {
        // A separate connection keeps the dump's snapshot apart from this request's queries
        dbBackupRun(pdo($config), $config, APP_CONFIG_PATH, $settings, true);
    } catch (Throwable $e) {
        logSecurityEvent('ADMIN_BACKUP', ['ok' => false]);
        $known = $e instanceof RuntimeException && !$e instanceof PDOException;
        respond(500, ['status' => 'error', 'message' => $known ? $e->getMessage() : 'Backup failed. Please try again.']);
    }
    logSecurityEvent('ADMIN_BACKUP', ['ok' => true]);
    respond(200, ['status' => 'success', 'backup_status' => dbBackupStatus($config)]);
}

/**
 * Admin endpoint: validate and persist site config to the DB.
 * Requires admin session token + CSRF.
 *
 * Validated structure:
 *  - slots.max: int >= 1 (no upper limit)
 *  - slots.examples: string[]                      max 30 items, 20 chars each
 *  - slots.defaults: string[]                      up to slots.max items
 *  - options.max: int 1-5 (STATUS_OPTIONS_MAX)
 *  - options.presets: [{key, label, items[]}]      max 20 presets
 *  - options.defaults: [{label, weight}]           max 5
 *  - dates.max_range_days: int 1-360 (DATE_RANGE_MAX_DAYS)
 *  - dates.presets: [{key, label, days}]           max 20
 *  - examples.items: [{card, url, label?, icon?, emoji?}] max 40
 *                                                   (Templates page example buttons, migration-free)
 *  - retention.inactive_days: int 1-3650           (calendar auto-delete threshold)
 *  - retention.hub_inactive_days: int 1-3650       (Hub auto-delete threshold)
 *  - paid: enabled, free calendars, paid days, pass months, grace days, prices and Stripe links
 */
if ($action === 'admin_save_config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminSession();
    requireCsrf();

    // Parse incoming config from POST body.
    // apiRequest sends {config: object} as JSON; readJsonBody decodes the outer
    // envelope so $_POST['config'] arrives as an array directly.
    $incoming = $_POST['config'] ?? null;
    if (is_string($incoming)) {
        // Fallback: handle legacy double-encoded string just in case
        $incoming = json_decode($incoming, true);
    }
    if (!is_array($incoming)) {
        respond(400, ['status' => 'error', 'message' => 'Invalid config payload']);
    }

    // --- Sanitiser helpers ---
    $sanitiseStr = function($v, int $max = 50): string {
        $s = trim((string)($v ?? ''));
        // Strip non-printable ASCII and HTML-dangerous characters
        $s = preg_replace('/[^\x20-\x7E]/', '', $s);
        $s = str_replace(['<', '>', '"', "'"], '', $s);
        return mb_substr($s, 0, $max);
    };

    $sanitiseKey = function($v): string {
        // Keys stored in JSON: alphanumeric + underscores only
        return preg_replace('/[^a-zA-Z0-9_]/', '', (string)($v ?? ''));
    };

    // Template card keys are slug-style ("team-name-vote") and must keep their hyphens,
    // so they cannot use $sanitiseKey above.
    $sanitiseCardKey = function($v): string {
        return substr(preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($v ?? ''))), 0, 40);
    };

    $cfg = [];

    // --- slots ---
    $rawSlots = is_array($incoming['slots'] ?? null) ? $incoming['slots'] : [];
    $slotsMax = max(1, (int)($rawSlots['max'] ?? 6));

    $rawExamples = is_array($rawSlots['examples'] ?? null) ? $rawSlots['examples'] : [];
    $slotExamples = [];
    foreach (array_slice($rawExamples, 0, 30) as $e) {
        $s = $sanitiseStr($e, 20);
        if ($s !== '') $slotExamples[] = $s;
    }

    $rawDefaults = is_array($rawSlots['defaults'] ?? null) ? $rawSlots['defaults'] : [];
    $slotDefaults = [];
    foreach (array_slice($rawDefaults, 0, $slotsMax) as $d) {
        $s = $sanitiseStr($d, 20);
        if ($s !== '') $slotDefaults[] = $s;
    }
    if (empty($slotDefaults)) $slotDefaults = ['Morning', 'Afternoon', 'Evening'];

    $cfg['slots'] = [
        'max'      => $slotsMax,
        'examples' => $slotExamples,
        'defaults' => $slotDefaults,
    ];

    // --- options ---
    $rawOpts = is_array($incoming['options'] ?? null) ? $incoming['options'] : [];
    $optsMax = max(1, min(STATUS_OPTIONS_MAX, (int)($rawOpts['max'] ?? STATUS_OPTIONS_MAX)));

    $rawPresets = is_array($rawOpts['presets'] ?? null) ? $rawOpts['presets'] : [];
    $optPresets = [];
    foreach (array_slice($rawPresets, 0, 20) as $p) {
        if (!is_array($p)) continue;
        $key   = $sanitiseKey($p['key']   ?? '');
        $label = $sanitiseStr($p['label'] ?? '', 60);
        $rawItems = is_array($p['items'] ?? null) ? $p['items'] : [];
        $items = [];
        foreach (array_slice($rawItems, 0, 5) as $item) {
            if (!is_array($item)) continue;
            $il = $sanitiseStr($item['label'] ?? '', 20);
            $iw = max(0, min(5, (int)($item['weight'] ?? 0)));
            if ($il !== '') $items[] = ['label' => $il, 'weight' => $iw];
        }
        if ($key !== '' && $label !== '' && !empty($items)) {
            $optPresets[] = ['key' => $key, 'label' => $label, 'items' => $items];
        }
    }

    $rawOptDef = is_array($rawOpts['defaults'] ?? null) ? $rawOpts['defaults'] : [];
    $optDefaults = [];
    foreach (array_slice($rawOptDef, 0, $optsMax) as $item) {
        if (!is_array($item)) continue;
        $il = $sanitiseStr($item['label'] ?? '', 20);
        $iw = max(0, min(5, (int)($item['weight'] ?? 0)));
        if ($il !== '') $optDefaults[] = ['label' => $il, 'weight' => $iw];
    }
    if (empty($optDefaults)) {
        $optDefaults = [
            ['label' => 'Yes',   'weight' => 2],
            ['label' => 'Maybe', 'weight' => 1],
            ['label' => 'No',    'weight' => 0],
        ];
    }

    $cfg['options'] = [
        'max'      => $optsMax,
        'presets'  => $optPresets,
        'defaults' => $optDefaults,
    ];

    // --- dates ---
    $rawDates = is_array($incoming['dates'] ?? null) ? $incoming['dates'] : [];
    $maxRange = max(1, min(DATE_RANGE_MAX_DAYS, (int)($rawDates['max_range_days'] ?? DATE_RANGE_MAX_DAYS)));

    $rawDatePresets = is_array($rawDates['presets'] ?? null) ? $rawDates['presets'] : [];
    $datePresets = [];
    foreach (array_slice($rawDatePresets, 0, 20) as $dp) {
        if (!is_array($dp)) continue;
        $key   = $sanitiseKey($dp['key']   ?? '');
        $label = $sanitiseStr($dp['label'] ?? '', 30);
        $days  = max(0, min(365, (int)($dp['days'] ?? 0)));
        if ($key !== '' && $label !== '') {
            $datePresets[] = ['key' => $key, 'label' => $label, 'days' => $days];
        }
    }

    $cfg['dates'] = [
        'max_range_days' => $maxRange,
        'presets'        => $datePresets,
    ];

    // --- template examples (Templates page) ---
    // Each item adds an "Example" button to one card on ideas.html, matched by the card's
    // data-tpl key. Saved into site_config, so no migration is needed.
    $rawExampleItems = is_array($incoming['examples']['items'] ?? null) ? $incoming['examples']['items'] : [];
    $exampleItems = [];
    foreach (array_slice($rawExampleItems, 0, 40) as $ex) {
        if (!is_array($ex)) continue;
        $card  = $sanitiseCardKey($ex['card'] ?? '');
        $label = $sanitiseStr($ex['label'] ?? '', 30);
        $icon  = mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($ex['icon'] ?? ''))), 0, 40);
        $emoji = mb_substr(trim((string)($ex['emoji'] ?? '')), 0, 8);
        $url   = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)($ex['url'] ?? ''))), 0, 300);

        // Absolute links must be http(s) and well formed; anything else must be a same-site
        // relative path. This is what blocks javascript: and data: URLs, which the page would
        // otherwise make clickable when it sets the button's href.
        if ($url !== '' && preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            if (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) continue;
        } elseif ($url !== '' && !preg_match('{^[a-zA-Z0-9_./?=&%#~-]+$}', $url)) {
            continue;
        }

        if ($card === '' || $url === '') continue;

        $item = ['card' => $card, 'url' => $url];
        if ($label !== '') $item['label'] = $label;
        if ($icon  !== '') $item['icon']  = $icon;
        if ($emoji !== '') $item['emoji'] = $emoji;
        $exampleItems[] = $item;
    }
    $cfg['examples'] = ['items' => $exampleItems];

    // --- retention (auto-delete) ---
    // inactive_days: number of days a non-permanent calendar can sit without
    // any Submit/Save (last_activity update) before cleanup.php removes it.
    // hub_inactive_days: same rule for Hubs (separate threshold).
    // Permanent calendars/Hubs (never_expires = 1) are always protected by cleanup.php.
    $rawRetention = is_array($incoming['retention'] ?? null) ? $incoming['retention'] : [];
    $inactiveDays = (int)($rawRetention['inactive_days'] ?? 40);
    if ($inactiveDays < 1)    $inactiveDays = 1;
    if ($inactiveDays > 3650) $inactiveDays = 3650;

    $hubInactiveDays = (int)($rawRetention['hub_inactive_days'] ?? 40);
    if ($hubInactiveDays < 1)    $hubInactiveDays = 1;
    if ($hubInactiveDays > 3650) $hubInactiveDays = 3650;

    $cfg['retention'] = [
        'inactive_days' => $inactiveDays,
        'hub_inactive_days' => $hubInactiveDays,
    ];

    // --- paid plans ---
    // Links may be stored here so the WhenRUFree admin can change them without editing config.php.
    // The webhook secret stays in config.php only. A save from an older Setup page keeps the last paid block.
    $previous = siteConfigArray($pdo);
    $cfg['server_backup'] = dbBackupSettings($incoming['server_backup'] ?? ($previous['server_backup'] ?? null));
    if (!isset($incoming['paid']) || !is_array($incoming['paid'])) {
        if (isset($previous['paid']) && is_array($previous['paid'])) $cfg['paid'] = $previous['paid'];
    } else {
        $rawPaid = $incoming['paid'];
        $paid = [
            'enabled' => ($rawPaid['enabled'] ?? false) === true,
            'free_calendars' => planClampInt($rawPaid['free_calendars'] ?? PLAN_FREE_CALENDARS, 1, 50, PLAN_FREE_CALENDARS),
            'paid_days' => planClampInt($rawPaid['paid_days'] ?? DATE_RANGE_MAX_DAYS, 1, DATE_RANGE_MAX_DAYS, DATE_RANGE_MAX_DAYS),
            'pass_months' => planClampInt($rawPaid['pass_months'] ?? 12, 1, 36, 12),
            'grace_days' => planClampInt($rawPaid['grace_days'] ?? PLAN_GRACE_DAYS, 0, 365, PLAN_GRACE_DAYS),
            'points' => planCleanPoints($rawPaid['points'] ?? ($previous['paid']['points'] ?? null)),
            'pass_per' => planCleanPassPer($rawPaid['pass_per'] ?? ($previous['paid']['pass_per'] ?? null)),
        ] + planLimitValues($rawPaid, is_array($previous['paid'] ?? null) ? $previous['paid'] : []);
        foreach (['extra' => 'A$5', 'pass' => 'A$29', 'tip' => ''] as $key => $defaultPrice) {
            $row = is_array($rawPaid[$key] ?? null) ? $rawPaid[$key] : [];
            $link = trim((string)($row['link'] ?? ''));
            $linkId = trim((string)($row['link_id'] ?? ''));
            if ($link !== '' && !preg_match('#^https://[a-z0-9.-]+/[A-Za-z0-9_/-]+$#', $link)) {
                respond(400, ['status' => 'error', 'message' => 'Each Stripe link must be the bare https://buy.stripe.com/... address']);
            }
            if ($linkId !== '' && !preg_match('/^plink_[A-Za-z0-9]+$/', $linkId)) {
                respond(400, ['status' => 'error', 'message' => 'Each Stripe link ID must start with plink_']);
            }
            $paid[$key] = [
                'price' => planCleanPrice($row['price'] ?? $defaultPrice, $defaultPrice),
                'link' => $link,
                'link_id' => $linkId,
            ];
        }
        if ($paid['enabled']) {
            $extraOk = planCleanProduct($paid['extra'], 'A$5') !== null;
            $passOk = planCleanProduct($paid['pass'], 'A$29') !== null;
            if (!$extraOk || !$passOk) {
                respond(400, ['status' => 'error', 'message' => 'Turn payments on only after the extra calendar and Monthly pass links and plink_ IDs are filled in']);
            }
            if (!plansTablesReady($pdo)) {
                respond(400, ['status' => 'error', 'message' => 'Run migrations/019_paid_plans.sql before turning payments on']);
            }
            if (plansConfig($config)['webhook_secret'] === '') {
                respond(400, ['status' => 'error', 'message' => 'Add the Stripe webhook secret to config.php before turning payments on']);
            }
        }
        $cfg['paid'] = $paid;
    }

    // Encode and upsert into site_config table (single enforced row, id = 1).
    // INSERT ... ON DUPLICATE KEY UPDATE handles both first-save and updates.
    $encoded = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        respond(500, ['status' => 'error', 'message' => 'Failed to encode config']);
    }

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO site_config (id, config_json)
             VALUES (1, :json)
             ON DUPLICATE KEY UPDATE config_json = :json2, updated_at = NOW()"
        );
        $stmt->execute([':json' => $encoded, ':json2' => $encoded]);
    } catch (Throwable $e) {
        respond(500, ['status' => 'error', 'message' => 'DB write failed: ' . $e->getMessage()]);
    }

    logSecurityEvent('ADMIN_SAVE_CONFIG', ['sections' => array_keys($cfg)]);

    respond(200, ['status' => 'success', 'message' => 'Config saved']);
}


respond(404, ['status' => 'error', 'message' => 'Unknown action']);
