<?php
/**
 * includes/plans.php - Free limits, extra calendars, the 360 Hub pass and Stripe payment notices.
 *
 * Everything here is off until migrations/019_paid_plans.sql has run and payments are switched on
 * in Admin > Setup (or, until that is saved, config.php paid.enabled). While it is off, no limit
 * applies and nothing is offered for sale.
 *
 * Free: a set number of calendars running at once, each ending within the Max range setting
 * (Admin > Setup) from today. An extra calendar credit pays for one more, or for one with later
 * dates. A pass covers every calendar its holder organises and every calendar in their Hubs.
 *
 * Payments use Stripe Payment Links: the buyer's account number travels as client_reference_id
 * and Stripe reports the payment to ?action=stripe_webhook. Card details never reach this server.
 */

declare(strict_types=1);

const PLAN_FREE_CALENDARS = 3;
/** Days after a pass ends before clean-up treats its calendars as free (also in cleanup.php). */
const PLAN_GRACE_DAYS = 30;
/** Oldest payment notice accepted, in seconds (Stripe's own default). */
const PLAN_WEBHOOK_TOLERANCE = 300;
const PLAN_POINT_MAX = 140;
/** Bullet points on the plan cards. {name} is filled with that live number. */
const PLAN_POINTS = [
    'free' => [
        '{free_calendars} calendars running at once',
        'Dates up to {free_days} days ahead',
        'Join as many calendars as you like',
        'Voting, bookings, Hubs and every privacy mode',
    ],
    'extra' => [
        'One more calendar on top of your free {free_calendars}',
        'Dates up to {paid_days} days ahead',
        'Only used when you need it, with no expiry',
    ],
    'pass' => [
        'No set limit on the calendars you organise',
        'Covers every calendar in your Hubs, whoever made it (up to {hub_calendars} in each Hub)',
        'Dates up to {paid_days} days ahead',
        'No automatic deletion while it runs, or for {grace_days} days after',
    ],
];

function plansTablesReady(PDO $pdo): bool {
    static $cache = [];
    $key = spl_object_id($pdo);
    if (!isset($cache[$key])) {
        try {
            $pdo->query('SELECT pass_until, extra_credits FROM accounts LIMIT 0');
            $pdo->query('SELECT paid_extra FROM calendars LIMIT 0');
            $pdo->query('SELECT stripe_session FROM purchases LIMIT 0');
            $cache[$key] = true;
        } catch (PDOException $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
}

/** Saved site_config JSON, or an empty array when none is stored. */
function siteConfigArray(PDO $pdo): array {
    static $cache = [];
    $key = spl_object_id($pdo);
    if (!isset($cache[$key])) {
        try {
            $row = $pdo->query('SELECT config_json FROM site_config WHERE id = 1 LIMIT 1')->fetch();
            $cfg = $row ? json_decode((string)$row['config_json'], true) : null;
            $cache[$key] = is_array($cfg) ? $cfg : [];
        } catch (PDOException $e) {
            $cache[$key] = [];
        }
    }
    return $cache[$key];
}

function planClampInt(mixed $value, int $min, int $max, int $default): int {
    if (!is_numeric($value)) return $default;
    return max($min, min($max, (int)$value));
}

function planCleanPrice(mixed $value, string $default): string {
    $s = trim((string)$value);
    $s = preg_replace('/[^\x20-\x7E]/', '', $s) ?? '';
    $s = str_replace(['<', '>', '"', "'"], '', $s);
    $s = mb_substr($s, 0, 20);
    return $s !== '' ? $s : $default;
}

/**
 * One saved entry per default bullet point. Blank text falls back to the default wording.
 * @return array<string, list<array{text: string, show: bool}>>
 */
function planCleanPoints(mixed $raw): array {
    $raw = is_array($raw) ? $raw : [];
    $out = [];
    foreach (PLAN_POINTS as $plan => $defaults) {
        $rows = is_array($raw[$plan] ?? null) ? $raw[$plan] : [];
        $out[$plan] = [];
        foreach ($defaults as $i => $default) {
            $row = is_array($rows[$i] ?? null) ? $rows[$i] : [];
            $text = is_string($row['text'] ?? null) ? $row['text'] : '';
            $text = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '');
            $text = trim(mb_substr($text, 0, PLAN_POINT_MAX));
            $out[$plan][] = [
                'text' => $text !== '' ? $text : $default,
                'show' => ($row['show'] ?? true) !== false,
            ];
        }
    }
    return $out;
}

/**
 * The bullet points people see, with the live numbers filled in.
 * @param array<string, list<array{text: string, show: bool}>> $points
 * @param array<string, int> $numbers
 * @return array<string, list<string>>
 */
function planPointsShown(array $points, array $numbers): array {
    $fill = [];
    foreach ($numbers as $name => $value) $fill['{' . $name . '}'] = (string)$value;
    if (($numbers['free_calendars'] ?? 0) === 1) {
        $fill['{free_calendars} calendars'] = '1 calendar';
        $fill['{free_calendars} free calendars'] = '1 free calendar';
    }
    $out = [];
    foreach ($points as $plan => $rows) {
        $out[$plan] = [];
        foreach ($rows as $row) {
            if ($row['show']) $out[$plan][] = strtr($row['text'], $fill);
        }
    }
    return $out;
}

/** @return array{link: string, link_id: string, price: string}|null */
function planCleanProduct(array $row, string $defaultPrice): ?array {
    $link = trim((string)($row['link'] ?? ''));
    $linkId = trim((string)($row['link_id'] ?? ''));
    if (!preg_match('#^https://[a-z0-9.-]+/[A-Za-z0-9_/-]+$#', $link) || !preg_match('/^plink_[A-Za-z0-9]+$/', $linkId)) {
        return null;
    }
    return ['link' => $link, 'link_id' => $linkId, 'price' => planCleanPrice($row['price'] ?? $defaultPrice, $defaultPrice)];
}

/**
 * Payment settings. Admin > Setup wins when that paid block has been saved; otherwise config.php.
 * The webhook secret always stays in config.php and is never stored in site_config.
 * @return array{enabled: bool, webhook_secret: string, free_calendars: int, paid_days: int, pass_months: int, grace_days: int, products: array<string, array{link: string, link_id: string, price: string}>, form: array<string, mixed>}
 */
function plansConfig(array $config, ?PDO $pdo = null): array {
    $file = is_array($config['paid'] ?? null) ? $config['paid'] : [];
    $saved = ($pdo !== null) ? (siteConfigArray($pdo)['paid'] ?? null) : null;
    $saved = is_array($saved) ? $saved : [];
    $useSaved = $saved !== [];

    $defaults = ['extra' => 'A$5', 'pass' => 'A$29', 'tip' => ''];
    $products = [];
    $formProducts = [];
    foreach ($defaults as $key => $defaultPrice) {
        $fileRow = is_array($file[$key] ?? null) ? $file[$key] : [];
        // After Admin Setup has saved payments, a blank link stays blank so a tip can be hidden.
        $row = ($useSaved && isset($saved[$key]) && is_array($saved[$key])) ? $saved[$key] : $fileRow;
        $clean = planCleanProduct($row, $defaultPrice);
        if ($clean !== null) $products[$key] = $clean;
        $formProducts[$key] = [
            'price' => planCleanPrice($row['price'] ?? $defaultPrice, $defaultPrice),
            'link' => trim((string)($row['link'] ?? '')),
            'link_id' => trim((string)($row['link_id'] ?? '')),
        ];
    }

    $enabled = $useSaved && array_key_exists('enabled', $saved)
        ? ($saved['enabled'] === true)
        : (($file['enabled'] ?? false) === true);

    $settings = [
        'enabled' => $enabled,
        'webhook_secret' => trim((string)($file['webhook_secret'] ?? '')),
        'free_calendars' => planClampInt($saved['free_calendars'] ?? PLAN_FREE_CALENDARS, 1, 50, PLAN_FREE_CALENDARS),
        'paid_days' => planClampInt($saved['paid_days'] ?? DATE_RANGE_MAX_DAYS, 1, DATE_RANGE_MAX_DAYS, DATE_RANGE_MAX_DAYS),
        'pass_months' => planClampInt($saved['pass_months'] ?? 12, 1, 36, 12),
        'grace_days' => planClampInt($saved['grace_days'] ?? PLAN_GRACE_DAYS, 0, 365, PLAN_GRACE_DAYS),
        'points' => planCleanPoints($saved['points'] ?? null),
        'products' => $products,
    ];
    $settings['form'] = [
        'enabled' => $settings['enabled'],
        'free_calendars' => $settings['free_calendars'],
        'paid_days' => $settings['paid_days'],
        'pass_months' => $settings['pass_months'],
        'grace_days' => $settings['grace_days'],
        'extra' => $formProducts['extra'],
        'pass' => $formProducts['pass'],
        'tip' => $formProducts['tip'],
        'points' => $settings['points'],
    ];
    return $settings;
}

/** Public payment numbers and prices. Never includes Stripe links or the webhook secret. */
function plansPublicSettings(PDO $pdo, array $config): array {
    $p = plansConfig($config, $pdo);
    return [
        'free_calendars' => $p['free_calendars'],
        'free_days' => siteMaxRangeDays($pdo),
        'paid_days' => $p['paid_days'],
        'pass_months' => $p['pass_months'],
        'grace_days' => $p['grace_days'],
        'extra_price' => $p['form']['extra']['price'],
        'pass_price' => $p['form']['pass']['price'],
    ];
}

/** Limits apply only when both paid products can actually be bought. */
function plansEnabled(PDO $pdo, array $config): bool {
    $p = plansConfig($config, $pdo);
    return $p['enabled'] && isset($p['products']['extra'], $p['products']['pass']) && plansTablesReady($pdo);
}

function planGraceDays(PDO $pdo, array $config = []): int {
    return plansConfig($config, $pdo)['grace_days'];
}

/** Today in the time zone that is furthest ahead, so nobody loses a day to the server's clock. */
function planToday(): string {
    return gmdate('Y-m-d', time() + 14 * 3600);
}

function planAddDays(string $date, int $days): string {
    return gmdate('Y-m-d', strtotime($date . 'T00:00:00Z') + $days * 86400);
}

/** Whether this Hub's organiser has a pass, which covers every calendar in it. */
function planHubCovered(PDO $pdo, ?int $groupId): bool {
    if ($groupId === null) return false;
    $stmt = $pdo->prepare(
        'SELECT 1 FROM `groups` g JOIN accounts a ON a.id = g.organiser_account_id
         WHERE g.id = :gid AND a.pass_until >= :today LIMIT 1'
    );
    $stmt->execute([':gid' => $groupId, ':today' => gmdate('Y-m-d')]);
    return (bool)$stmt->fetchColumn();
}

/**
 * What an account has and how much of the free allowance it is using.
 * @param bool $lock Lock the account row (inside a transaction) so two requests can't share one
 *                   free place or credit.
 * @param int|null $exceptCalendarId Leave this calendar out of the running count
 * @return array{pass_until: ?string, has_pass: bool, credits: int, running: int}
 */
function planStatus(PDO $pdo, int $accountId, bool $lock = false, ?int $exceptCalendarId = null): array {
    $stmt = $pdo->prepare('SELECT pass_until, extra_credits FROM accounts WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([':id' => $accountId]);
    $row = $stmt->fetch() ?: ['pass_until' => null, 'extra_credits' => 0];
    $utcToday = gmdate('Y-m-d');

    // Finished calendars, paid ones and ones in a pass holder's Hub don't use a free place
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT c.id) FROM users u
         JOIN calendars c ON c.id = u.calendar_id
         LEFT JOIN `groups` g ON g.id = c.group_id
         LEFT JOIN accounts h ON h.id = g.organiser_account_id
         WHERE u.account_id = :aid AND u.role = 'admin' AND c.paid_extra = 0
           AND c.end_date >= :today AND c.id <> :except
           AND (h.pass_until IS NULL OR h.pass_until < :utc)"
    );
    $stmt->execute([':aid' => $accountId, ':today' => planToday(), ':except' => $exceptCalendarId ?? 0, ':utc' => $utcToday]);

    return [
        'pass_until' => $row['pass_until'],
        'has_pass' => $row['pass_until'] !== null && $row['pass_until'] >= $utcToday,
        'credits' => (int)$row['extra_credits'],
        'running' => (int)$stmt->fetchColumn(),
    ];
}

/** Latest last date a free calendar may have. */
function planFreeEnd(PDO $pdo, string $start): string {
    $days = siteMaxRangeDays($pdo);
    return min(planAddDays(planToday(), $days), planAddDays($start, $days), '2030-12-31');
}

/** Latest last date any calendar may have: paid days ahead, and no longer than that in total. */
function planPaidEnd(PDO $pdo, string $start, array $config = []): string {
    $days = plansConfig($config, $pdo)['paid_days'];
    return min(planAddDays(planToday(), $days), planAddDays($start, max(0, $days - 1)), '2030-12-31');
}

/**
 * How a calendar with these dates would be allowed.
 * @param array $status planStatus()
 * @param bool $covered In a pass holder's Hub, or already paid for
 * @param bool $hasPlace It already holds a free place (a running calendar being extended)
 * @return string 'covered' | 'free' | 'credit', or the reason it is refused:
 *                'PLAN_TOO_FAR' | 'PLAN_DATES' | 'PLAN_CALENDARS'
 */
function planDecide(PDO $pdo, array $status, string $start, string $end, bool $covered, bool $hasPlace = false): string {
    if ($end > planPaidEnd($pdo, $start)) return 'PLAN_TOO_FAR';
    if ($covered || $status['has_pass']) return 'covered';
    $freeDates = $end <= planFreeEnd($pdo, $start);
    $freeCalendars = plansConfig([], $pdo)['free_calendars'];
    if ($freeDates && ($hasPlace || $status['running'] < $freeCalendars)) return 'free';
    if ($status['credits'] > 0) return 'credit';
    return $freeDates ? 'PLAN_CALENDARS' : 'PLAN_DATES';
}

/**
 * Refuses (and rolls back) unless the calendar is allowed. Spending a credit needs use_credit = 1
 * in the request, so nobody loses one without the page having told them.
 * @return bool true when a credit must be spent
 */
function planRequireAllowed(PDO $pdo, string $decision): bool {
    if ($decision === 'covered' || $decision === 'free') return false;
    if ($decision === 'credit') {
        if ((string)($_POST['use_credit'] ?? '') === '1') return true;
        $decision = 'PLAN_CREDIT_CONFIRM';
    }
    if ($pdo->inTransaction()) $pdo->rollBack();
    $messages = [
        'PLAN_TOO_FAR' => 'Dates can go up to ' . plansConfig([], $pdo)['paid_days'] . ' days ahead.',
        'PLAN_DATES' => 'Those dates are past the free limit of ' . siteMaxRangeDays($pdo) . ' days from today.',
        'PLAN_CALENDARS' => 'You already have ' . plansConfig([], $pdo)['free_calendars'] . (plansConfig([], $pdo)['free_calendars'] === 1 ? ' calendar' : ' calendars') . ' running. A place opens up when one finishes.',
        'PLAN_CREDIT_CONFIRM' => 'This would use your extra calendar. Reload the page and try again.',
    ];
    respond(403, ['status' => 'error', 'code' => $decision, 'message' => $messages[$decision]]);
}

/** Uses up one credit on this calendar. Call inside the transaction that locked the account. */
function planSpendCredit(PDO $pdo, int $accountId, int $calendarId): void {
    $stmt = $pdo->prepare('UPDATE accounts SET extra_credits = extra_credits - 1 WHERE id = :id AND extra_credits > 0');
    $stmt->execute([':id' => $accountId]);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('No extra calendar left to spend');
    $pdo->prepare('UPDATE calendars SET paid_extra = 1 WHERE id = :id')->execute([':id' => $calendarId]);
    logSecurityEvent('PLAN_CREDIT_SPENT', ['account_id' => $accountId, 'calendar_id' => $calendarId]);
}

/**
 * How far an organiser can move a calendar's last date, for Calendar settings.
 * free_end_date is null when no credit is involved; otherwise dates after it use one.
 * @param array $cal id, group_id, start_date, end_date, paid_extra
 */
function planCalendarLimits(PDO $pdo, array $cal, int $accountId): array {
    $start = (string)$cal['start_date'];
    $end = (string)$cal['end_date'];
    $status = planStatus($pdo, $accountId, false, (int)$cal['id']);
    $paidEnd = max($end, planPaidEnd($pdo, $start));
    if ($status['has_pass'] || (int)$cal['paid_extra'] === 1 || planHubCovered($pdo, $cal['group_id'] !== null ? (int)$cal['group_id'] : null)) {
        return ['max_end_date' => $paidEnd, 'free_end_date' => null, 'credits' => $status['credits']];
    }
    $hasPlace = $end >= planToday() || $status['running'] < plansConfig([], $pdo)['free_calendars'];
    $freeEnd = $hasPlace ? max($end, planFreeEnd($pdo, $start)) : $end;
    return [
        'max_end_date' => $status['credits'] > 0 ? $paidEnd : $freeEnd,
        'free_end_date' => $freeEnd,
        'credits' => $status['credits'],
    ];
}

/** Everything the pages need: what is on sale and, when signed in, what this account has. */
function planPublicInfo(PDO $pdo, array $config, ?array $acct): array {
    if (!plansEnabled($pdo, $config)) return ['enabled' => false];
    $settings = plansConfig($config, $pdo);
    $products = [];
    foreach ($settings['products'] as $key => $p) {
        // Extra calendars and passes belong to an account, so their links are for signed-in people only
        $link = $p['link'];
        if ($key !== 'tip') $link = $acct !== null ? $link . '?client_reference_id=' . (int)$acct['id'] : null;
        $products[$key] = ['price' => $p['price'], 'link' => $link];
    }
    $info = [
        'enabled' => true,
        'products' => $products,
        'free_calendars' => $settings['free_calendars'],
        'free_days' => siteMaxRangeDays($pdo),
        'paid_days' => $settings['paid_days'],
        'pass_months' => $settings['pass_months'],
        'grace_days' => $settings['grace_days'],
        'today' => planToday(),
        'hub_calendars' => hubLimitsConfig($config)['max_calendars_per_hub'],
        'account' => null,
    ];
    $numbers = [];
    foreach (['free_calendars', 'free_days', 'paid_days', 'pass_months', 'grace_days', 'hub_calendars'] as $name) {
        $numbers[$name] = (int)$info[$name];
    }
    $info['points'] = planPointsShown($settings['points'], $numbers);
    if ($acct !== null) $info['account'] = planStatus($pdo, (int)$acct['id']);
    return $info;
}

// -------------------------
// Stripe payment notices
// -------------------------

/** True when the Stripe-Signature header was made with our secret for this exact body, recently. */
function stripeSignatureValid(string $body, string $header, string $secret, int $now): bool {
    if ($secret === '' || $header === '') return false;
    $time = null;
    $signatures = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't' && ctype_digit($v)) $time = (int)$v;
        if ($k === 'v1') $signatures[] = $v;
    }
    if ($time === null || abs($now - $time) > PLAN_WEBHOOK_TOLERANCE) return false;
    $expected = hash_hmac('sha256', $time . '.' . $body, $secret);
    foreach ($signatures as $s) {
        if (hash_equals($expected, $s)) return true;
    }
    return false;
}

/**
 * Records one paid checkout and gives the account what it bought, exactly once.
 * @return string 'done' | 'repeat' | 'ignored'
 */
function planRecordCheckout(PDO $pdo, array $config, array $session): string {
    $sessionId = (string)($session['id'] ?? '');
    if (!preg_match('/^cs_[A-Za-z0-9_]{5,250}$/', $sessionId)) return 'ignored';
    if (($session['payment_status'] ?? '') !== 'paid' || ($session['mode'] ?? '') !== 'payment') return 'ignored';

    // Only our own payment links count, whatever else this Stripe account sells
    $product = null;
    foreach (plansConfig($config, $pdo)['products'] as $key => $p) {
        if (hash_equals($p['link_id'], (string)($session['payment_link'] ?? ''))) $product = $key;
    }
    if ($product === null) return 'ignored';

    $ref = (string)($session['client_reference_id'] ?? '');
    $accountId = $product !== 'tip' && preg_match('/^[1-9]\d{0,17}$/', $ref) ? (int)$ref : null;

    $pdo->beginTransaction();
    try {
        if ($accountId !== null) {
            $stmt = $pdo->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $accountId]);
            if (!$stmt->fetchColumn()) $accountId = null;
        }
        try {
            $pdo->prepare(
                'INSERT INTO purchases (stripe_session, account_id, product, amount_cents, currency, created_at)
                 VALUES (:s, :aid, :p, :amt, :cur, NOW())'
            )->execute([
                ':s' => $sessionId,
                ':aid' => $accountId,
                ':p' => $product,
                ':amt' => max(0, (int)($session['amount_total'] ?? 0)),
                ':cur' => substr(strtolower((string)($session['currency'] ?? '')), 0, 3),
            ]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') throw $e;
            $pdo->rollBack();
            return 'repeat';
        }
        if ($accountId !== null && $product === 'extra') {
            $pdo->prepare('UPDATE accounts SET extra_credits = extra_credits + 1 WHERE id = :id')->execute([':id' => $accountId]);
        } elseif ($accountId !== null && $product === 'pass') {
            // Renewing early adds the pass length to the end of the current pass
            $months = plansConfig($config, $pdo)['pass_months'];
            $pdo->prepare(
                'UPDATE accounts SET pass_until = DATE_ADD(GREATEST(COALESCE(pass_until, :today), :today2), INTERVAL ' . $months . ' MONTH) WHERE id = :id'
            )->execute([':today' => gmdate('Y-m-d'), ':today2' => gmdate('Y-m-d'), ':id' => $accountId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // A paid extra or pass with no account needs the admin: find the session in Stripe, then set it by hand
    logSecurityEvent($accountId === null && $product !== 'tip' ? 'PLAN_PURCHASE_UNMATCHED' : 'PLAN_PURCHASE', [
        'product' => $product, 'account_id' => $accountId, 'stripe_session' => $sessionId,
    ]);
    return 'done';
}
