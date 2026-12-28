<?php
/**
 * includes/plans.php - Free limits, extra calendars, the Club Hub pass and Stripe payment notices.
 *
 * Everything here is off until migrations/019_paid_plans.sql has run and config.php has
 * paid.enabled = true. While it is off, no limit applies and nothing is offered for sale.
 *
 * Free: PLAN_FREE_CALENDARS calendars running at once, each ending within the Max range setting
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

/**
 * The 'paid' block of config.php. A product is only offered when both its link and link_id are set.
 * @return array{enabled: bool, webhook_secret: string, products: array<string, array{link: string, link_id: string, price: string}>}
 */
function plansConfig(array $config): array {
    $p = is_array($config['paid'] ?? null) ? $config['paid'] : [];
    $products = [];
    foreach (['extra' => 'A$5', 'pass' => 'A$29', 'tip' => ''] as $key => $defaultPrice) {
        $row = is_array($p[$key] ?? null) ? $p[$key] : [];
        $link = trim((string)($row['link'] ?? ''));
        $linkId = trim((string)($row['link_id'] ?? ''));
        if (!preg_match('#^https://[a-z0-9.-]+/[A-Za-z0-9_/-]+$#', $link) || !str_starts_with($linkId, 'plink_')) continue;
        $products[$key] = ['link' => $link, 'link_id' => $linkId, 'price' => (string)($row['price'] ?? $defaultPrice)];
    }
    return [
        'enabled' => ($p['enabled'] ?? false) === true,
        'webhook_secret' => trim((string)($p['webhook_secret'] ?? '')),
        'products' => $products,
    ];
}

/** Limits apply only when both paid products can actually be bought. */
function plansEnabled(PDO $pdo, array $config): bool {
    $p = plansConfig($config);
    return $p['enabled'] && isset($p['products']['extra'], $p['products']['pass']) && plansTablesReady($pdo);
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

/** Latest last date any calendar may have: DATE_RANGE_MAX_DAYS ahead, and no longer than that in total. */
function planPaidEnd(string $start): string {
    return min(planAddDays(planToday(), DATE_RANGE_MAX_DAYS), planAddDays($start, DATE_RANGE_MAX_DAYS - 1), '2030-12-31');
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
    if ($end > planPaidEnd($start)) return 'PLAN_TOO_FAR';
    if ($covered || $status['has_pass']) return 'covered';
    $freeDates = $end <= planFreeEnd($pdo, $start);
    if ($freeDates && ($hasPlace || $status['running'] < PLAN_FREE_CALENDARS)) return 'free';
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
        'PLAN_TOO_FAR' => 'Dates can go up to ' . DATE_RANGE_MAX_DAYS . ' days ahead.',
        'PLAN_DATES' => 'Those dates are past the free limit of ' . siteMaxRangeDays($pdo) . ' days from today.',
        'PLAN_CALENDARS' => 'You already have ' . PLAN_FREE_CALENDARS . ' calendars running. A place opens up when one finishes.',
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
    $paidEnd = max($end, planPaidEnd($start));
    if ($status['has_pass'] || (int)$cal['paid_extra'] === 1 || planHubCovered($pdo, $cal['group_id'] !== null ? (int)$cal['group_id'] : null)) {
        return ['max_end_date' => $paidEnd, 'free_end_date' => null, 'credits' => $status['credits']];
    }
    $hasPlace = $end >= planToday() || $status['running'] < PLAN_FREE_CALENDARS;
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
    $products = [];
    foreach (plansConfig($config)['products'] as $key => $p) {
        // Extra calendars and passes belong to an account, so their links are for signed-in people only
        $link = $p['link'];
        if ($key !== 'tip') $link = $acct !== null ? $link . '?client_reference_id=' . (int)$acct['id'] : null;
        $products[$key] = ['price' => $p['price'], 'link' => $link];
    }
    $info = [
        'enabled' => true,
        'products' => $products,
        'free_calendars' => PLAN_FREE_CALENDARS,
        'free_days' => siteMaxRangeDays($pdo),
        'paid_days' => DATE_RANGE_MAX_DAYS,
        'today' => planToday(),
        'hub_calendars' => hubLimitsConfig($config)['max_calendars_per_hub'],
        'account' => null,
    ];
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
    foreach (plansConfig($config)['products'] as $key => $p) {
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
            // Renewing early adds a year to the end of the current pass
            $pdo->prepare(
                'UPDATE accounts SET pass_until = DATE_ADD(GREATEST(COALESCE(pass_until, :today), :today2), INTERVAL 1 YEAR) WHERE id = :id'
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
