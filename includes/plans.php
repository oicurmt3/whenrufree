<?php
/**
 * includes/plans.php - Free limits, extra calendars, the Monthly pass and Stripe payment notices.
 *
 * Everything here is off until migrations/019_paid_plans.sql has run and payments are switched on
 * in Admin > Setup (or, until that is saved, config.php paid.enabled). While it is off, no limit
 * applies and nothing is offered for sale.
 *
 * Free: a set number of calendars running at once, each ending within the Max range setting
 * (Admin > Setup) from today. An extra calendar credit pays for one more, or for one with later
 * dates, and must be used within credit_days of buying. A pass covers the calendars its holder
 * organises and the calendars in their Hubs, up to pass_calendars running at once, with dates no
 * later than the pass end plus grace_days.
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
        'Hubs you can organise: {free_hubs}',
    ],
    'extra' => [
        'One more calendar on top of your free {free_calendars}',
        'Dates up to {paid_days} days ahead',
        'Use within {credit_days} days of buying',
        'Hubs you can organise: {free_hubs}',
        'Export your results to a spreadsheet',
    ],
    'pass' => [
        'Up to {pass_calendars} calendars running across up to {pass_hubs} Hubs, whoever made them',
        'Calendars others add to your Hubs do not use up their free places',
        'Dates up to {paid_days} days ahead',
        'No automatic deletion while it runs, or for {grace_days} days after',
        'Export your results to a spreadsheet',
    ],
];

const PLAN_PER_MAX = 60;
/** Wording after the Monthly pass price. Same placeholders as PLAN_POINTS. */
const PLAN_PASS_PER = 'for {pass_months} months';

/** Earlier default wording. A saved bullet still equal to this follows the new default. */
const PLAN_POINTS_OLD = [
    'extra' => [2 => ['Only used when you need it, with no expiry']],
    'pass' => [
        0 => ['No set limit on the calendars you organise'],
        1 => [
            'Covers every calendar in your Hubs, whoever made it (up to {hub_calendars} in each Hub)',
            'Calendars others add to your Hubs get {paid_days} days ahead too',
        ],
    ],
];

/** Limits added later: name => [default, min, max]. */
const PLAN_LIMITS = [
    'credit_days' => [30, 1, 365],
    'free_hubs' => [1, 1, 50],
    'pass_hubs' => [10, 1, 100],
    'pass_calendars' => [50, 1, 500],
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

/** @return array<string, int> PLAN_LIMITS values from a saved or submitted paid block. */
function planLimitValues(array $raw, array $fallback = []): array {
    $out = [];
    foreach (PLAN_LIMITS as $name => [$default, $min, $max]) {
        $out[$name] = planClampInt($raw[$name] ?? ($fallback[$name] ?? $default), $min, $max, $default);
    }
    return $out;
}

/**
 * True when extra_credits exists, creating it on first use. Never creates it inside a
 * transaction, because DDL would commit that transaction early.
 */
function planCreditsReady(PDO $pdo): bool {
    static $cache = [];
    $key = spl_object_id($pdo);
    if (isset($cache[$key])) return $cache[$key];
    try {
        $pdo->query('SELECT expires_on FROM extra_credits LIMIT 0');
        return $cache[$key] = true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) return false;
    }
    try {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `extra_credits` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `account_id` BIGINT UNSIGNED NOT NULL,
                `expires_on` DATE NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_extra_credits_account` (`account_id`, `expires_on`),
                CONSTRAINT `fk_extra_credits_account`
                    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        return $cache[$key] = true;
    } catch (PDOException $e) {
        return $cache[$key] = false;
    }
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
            if (in_array($text, PLAN_POINTS_OLD[$plan][$i] ?? [], true)) $text = '';
            $out[$plan][] = [
                'text' => $text !== '' ? $text : $default,
                'show' => ($row['show'] ?? true) !== false,
            ];
        }
    }
    return $out;
}

/**
 * The saved wording after the Monthly pass price. Blank text falls back to the default.
 * @return array{text: string, show: bool}
 */
function planCleanPassPer(mixed $raw): array {
    $raw = is_array($raw) ? $raw : [];
    $text = is_string($raw['text'] ?? null) ? $raw['text'] : '';
    $text = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '');
    $text = trim(mb_substr($text, 0, PLAN_PER_MAX));
    return ['text' => $text !== '' ? $text : PLAN_PASS_PER, 'show' => ($raw['show'] ?? true) !== false];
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
        'pass_per' => planCleanPassPer($saved['pass_per'] ?? null),
        'products' => $products,
    ] + planLimitValues($saved);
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
        'pass_per' => $settings['pass_per'],
    ] + planLimitValues($settings);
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
    ] + planLimitValues($p);
}

/** Limits apply only when both paid products can actually be bought. */
function plansEnabled(PDO $pdo, array $config): bool {
    $p = plansConfig($config, $pdo);
    if (!$p['enabled'] || !isset($p['products']['extra'], $p['products']['pass']) || !plansTablesReady($pdo)) return false;
    planCreditsReady($pdo);
    return true;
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

/** The pass holder's account id for a covered Hub, or null. */
function planHubOwner(PDO $pdo, ?int $groupId): ?int {
    if ($groupId === null) return null;
    $stmt = $pdo->prepare(
        'SELECT a.id FROM `groups` g JOIN accounts a ON a.id = g.organiser_account_id
         WHERE g.id = :gid AND a.pass_until >= :today LIMIT 1'
    );
    $stmt->execute([':gid' => $groupId, ':today' => gmdate('Y-m-d')]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

/** Running calendars a pass holder organises or has in their Hubs, leaving out paid extras. */
function planPassRunning(PDO $pdo, int $ownerId, ?int $exceptCalendarId = null): int {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM calendars c
         WHERE c.paid_extra = 0 AND c.end_date >= :today AND c.id <> :except
           AND (EXISTS (SELECT 1 FROM users u WHERE u.calendar_id = c.id AND u.account_id = :aid AND u.role = 'admin')
             OR c.group_id IN (SELECT g.id FROM `groups` g WHERE g.organiser_account_id = :aid2))"
    );
    $stmt->execute([':today' => planToday(), ':except' => $exceptCalendarId ?? 0, ':aid' => $ownerId, ':aid2' => $ownerId]);
    return (int)$stmt->fetchColumn();
}

/** Refuses (and rolls back) when the pass holder's allowance is full. */
function planRequirePassRoom(PDO $pdo, int $ownerId, ?int $exceptCalendarId = null): void {
    if (planPassRunning($pdo, $ownerId, $exceptCalendarId) >= plansConfig([], $pdo)['pass_calendars']) {
        planRequireAllowed($pdo, 'PLAN_PASS_FULL');
    }
}

/**
 * Locks the caller's account and any pass holder behind this Hub in id order, then returns
 * the caller's locked planStatus().
 */
function planLockStatus(PDO $pdo, int $accountId, ?int $groupId, ?int $exceptCalendarId = null): array {
    $owner = planHubOwner($pdo, $groupId);
    if ($owner !== null && $owner !== $accountId) {
        $ids = [$accountId, $owner];
        sort($ids);
        $lock = $pdo->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE');
        foreach ($ids as $id) $lock->execute([':id' => $id]);
    }
    return planStatus($pdo, $accountId, true, $exceptCalendarId);
}

/** Hubs this account organises. */
function planHubCount(PDO $pdo, int $accountId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM `groups` WHERE organiser_account_id = :aid');
    $stmt->execute([':aid' => $accountId]);
    return (int)$stmt->fetchColumn();
}

function planHubLimit(bool $hasPass, PDO $pdo): int {
    $p = plansConfig([], $pdo);
    return $hasPass ? $p['pass_hubs'] : $p['free_hubs'];
}

/** Last day a credit bought now can be used. */
function planCreditExpiry(PDO $pdo): string {
    return planAddDays(gmdate('Y-m-d'), plansConfig([], $pdo)['credit_days']);
}

/**
 * Brings the extra_credits rows in line with accounts.extra_credits and drops expired ones.
 * Call with the account row locked. Returns the usable credits.
 */
function planSyncCredits(PDO $pdo, int $accountId, int $total): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM extra_credits WHERE account_id = :aid');
    $stmt->execute([':aid' => $accountId]);
    $rows = (int)$stmt->fetchColumn();
    if ($rows < $total) {
        // Credits from before expiry existed never expire
        $ins = $pdo->prepare('INSERT INTO extra_credits (account_id, expires_on, created_at) VALUES (:aid, NULL, NOW())');
        for ($i = $rows; $i < $total; $i++) $ins->execute([':aid' => $accountId]);
    } elseif ($rows > $total) {
        planDropCredits($pdo, $accountId, $rows - $total);
    }
    $left = $total;
    if (plansEnabled($pdo, $GLOBALS['config'] ?? [])) {
        $del = $pdo->prepare('DELETE FROM extra_credits WHERE account_id = :aid AND expires_on < :today');
        $del->execute([':aid' => $accountId, ':today' => calendarFinishedBefore()]);
        $left -= $del->rowCount();
    }
    $pdo->prepare('UPDATE accounts SET extra_credits = :n WHERE id = :id')->execute([':n' => $left, ':id' => $accountId]);
    return $left;
}

/** Removes credits, the latest-expiring first. */
function planDropCredits(PDO $pdo, int $accountId, int $count): void {
    if ($count < 1) return;
    $stmt = $pdo->prepare('SELECT id FROM extra_credits WHERE account_id = :aid ORDER BY expires_on IS NULL DESC, expires_on DESC, id DESC');
    $stmt->execute([':aid' => $accountId]);
    $del = $pdo->prepare('DELETE FROM extra_credits WHERE id = :id');
    foreach (array_slice($stmt->fetchAll(PDO::FETCH_COLUMN), 0, $count) as $id) $del->execute([':id' => (int)$id]);
}

/** Removes every expired credit while payments are on. Returns how many went. */
function planExpireCredits(PDO $pdo, array $config): int {
    if (!plansEnabled($pdo, $config) || !planCreditsReady($pdo)) return 0;
    $stmt = $pdo->prepare('SELECT DISTINCT account_id FROM extra_credits WHERE expires_on < :today');
    $stmt->execute([':today' => calendarFinishedBefore()]);
    $gone = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->beginTransaction();
        $held = $pdo->prepare('SELECT extra_credits FROM accounts WHERE id = :id FOR UPDATE');
        $held->execute([':id' => (int)$id]);
        $count = $held->fetchColumn();
        if ($count !== false) $gone += (int)$count - planSyncCredits($pdo, (int)$id, (int)$count);
        $pdo->commit();
    }
    return $gone;
}

function planAddCredit(PDO $pdo, int $accountId, ?string $expiresOn): void {
    $pdo->prepare('INSERT INTO extra_credits (account_id, expires_on, created_at) VALUES (:aid, :exp, NOW())')
        ->execute([':aid' => $accountId, ':exp' => $expiresOn]);
}

/**
 * What an account has and how much of the free allowance it is using.
 * @param bool $lock Lock the account row (inside a transaction) so two requests can't share one
 *                   free place or credit.
 * @param int|null $exceptCalendarId Leave this calendar out of the running count
 * @return array{pass_until: ?string, has_pass: bool, credits: int, credit_expires: ?string, running: int, organised: int, pass_running: int}
 */
function planStatus(PDO $pdo, int $accountId, bool $lock = false, ?int $exceptCalendarId = null): array {
    $creditsReady = planCreditsReady($pdo);
    $stmt = $pdo->prepare('SELECT pass_until, extra_credits FROM accounts WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([':id' => $accountId]);
    $found = $stmt->fetch();
    $row = $found ?: ['pass_until' => null, 'extra_credits' => 0];
    $credits = (int)$row['extra_credits'];
    $creditExpires = null;
    if ($creditsReady && $found && $credits > 0) {
        $floor = '1000-01-01';
        if (plansEnabled($pdo, $GLOBALS['config'] ?? [])) $floor = calendarFinishedBefore();
        if ($lock) {
            $credits = planSyncCredits($pdo, $accountId, $credits);
        } else {
            $old = $pdo->prepare('SELECT COUNT(*) FROM extra_credits WHERE account_id = :aid AND expires_on < :today');
            $old->execute([':aid' => $accountId, ':today' => $floor]);
            $credits = max(0, $credits - (int)$old->fetchColumn());
        }
        $exp = $pdo->prepare('SELECT MIN(expires_on) FROM extra_credits WHERE account_id = :aid AND expires_on >= :today');
        $exp->execute([':aid' => $accountId, ':today' => $floor]);
        $creditExpires = $credits > 0 ? ($exp->fetchColumn() ?: null) : null;
    }
    $utcToday = gmdate('Y-m-d');
    $hasPass = $row['pass_until'] !== null && $row['pass_until'] >= $utcToday;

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
    $running = (int)$stmt->fetchColumn();

    // Every running calendar this account organises, in covered Hubs too
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT c.id) FROM users u JOIN calendars c ON c.id = u.calendar_id
         WHERE u.account_id = :aid AND u.role = 'admin' AND c.paid_extra = 0 AND c.end_date >= :today AND c.id <> :except"
    );
    $stmt->execute([':aid' => $accountId, ':today' => planToday(), ':except' => $exceptCalendarId ?? 0]);

    return [
        'pass_until' => $row['pass_until'],
        'has_pass' => $hasPass,
        'credits' => $credits,
        'credit_expires' => $creditExpires !== null ? (string)$creditExpires : null,
        'running' => $running,
        'organised' => (int)$stmt->fetchColumn(),
        'pass_running' => $hasPass ? planPassRunning($pdo, $accountId, $exceptCalendarId) : 0,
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

/** Latest last date a pass covers: the pass end plus the grace days. */
function planPassEnd(PDO $pdo, string $passUntil): string {
    return planAddDays($passUntil, planGraceDays($pdo));
}

/** planPassEnd() for the pass holder behind this Hub, or null when it isn't covered. */
function planHubEnd(PDO $pdo, ?int $ownerId): ?string {
    if ($ownerId === null) return null;
    $stmt = $pdo->prepare('SELECT pass_until FROM accounts WHERE id = :id');
    $stmt->execute([':id' => $ownerId]);
    $until = $stmt->fetchColumn();
    return is_string($until) && $until !== '' ? planPassEnd($pdo, $until) : null;
}

/** Whether the free allowance can stand in past a pass's cover: counts every running calendar organised. */
function planFreeSpare(PDO $pdo, array $status): bool {
    return $status['organised'] < plansConfig([], $pdo)['free_calendars'];
}

/** The latest last date allowed without an extra calendar when a pass is involved, or null. */
function planCoverEnd(PDO $pdo, array $status, string $start, ?string $hubEnd): ?string {
    if (!$status['has_pass'] && $hubEnd === null) return null;
    $free = planFreeEnd($pdo, $start);
    $limit = $status['has_pass'] ? planPassEnd($pdo, (string)$status['pass_until']) : '1000-01-01';
    if ($hubEnd !== null) $limit = max($limit, min($hubEnd, $free));
    if (planFreeSpare($pdo, $status)) $limit = max($limit, $free);
    return min($limit, planPaidEnd($pdo, $start));
}

/**
 * How a calendar with these dates would be allowed.
 * @param array $status planStatus()
 * @param bool $paid Already paid for with an extra calendar
 * @param bool $hasPlace It already holds a free place (a running calendar being extended)
 * @param string|null $hubEnd planHubEnd() when in a pass holder's Hub, which supplies a place but not the longer dates
 * @return string 'covered' | 'free' | 'credit', or the reason it is refused:
 *                'PLAN_TOO_FAR' | 'PLAN_PASS_DATES' | 'PLAN_DATES' | 'PLAN_CALENDARS'
 */
function planDecide(PDO $pdo, array $status, string $start, string $end, bool $paid, bool $hasPlace = false, ?string $hubEnd = null): string {
    if ($end > planPaidEnd($pdo, $start)) return 'PLAN_TOO_FAR';
    if ($paid) return 'covered';
    $passEnd = $status['has_pass'] ? planPassEnd($pdo, (string)$status['pass_until']) : null;
    if ($passEnd !== null && $end <= $passEnd) return 'covered';
    $freeDates = $end <= planFreeEnd($pdo, $start);
    if ($freeDates && $hubEnd !== null && $end <= $hubEnd) return 'covered';
    // Past a pass's cover, the free allowance or an extra calendar can still apply
    $freeCalendars = plansConfig([], $pdo)['free_calendars'];
    $spare = ($passEnd !== null || $hubEnd !== null)
        ? planFreeSpare($pdo, $status)
        : ($hasPlace || $status['running'] < $freeCalendars);
    if ($freeDates && $spare) return 'free';
    if ($status['credits'] > 0) return 'credit';
    if ($passEnd !== null || ($hubEnd !== null && $freeDates)) return 'PLAN_PASS_DATES';
    return $freeDates ? 'PLAN_CALENDARS' : 'PLAN_DATES';
}

/**
 * Refuses (and rolls back) unless the calendar is allowed. Spending a credit needs use_credit = 1
 * in the request, so nobody loses one without the page having told them.
 * @return bool true when a credit must be spent
 */
function planRequireAllowed(PDO $pdo, string $decision, ?string $passEnd = null): bool {
    if ($decision === 'covered' || $decision === 'free') return false;
    if ($decision === 'credit') {
        if ((string)($_POST['use_credit'] ?? '') === '1') return true;
        $decision = 'PLAN_CREDIT_CONFIRM';
    }
    if ($pdo->inTransaction()) $pdo->rollBack();
    $messages = [
        'PLAN_TOO_FAR' => 'Dates can go up to ' . plansConfig([], $pdo)['paid_days'] . ' days ahead.',
        'PLAN_PASS_DATES' => 'This Monthly pass covers dates up to '
            . ($passEnd !== null ? gmdate('j M Y', (int)strtotime($passEnd . 'T00:00:00Z')) : 'its end plus the grace days') . '.',
        'PLAN_DATES' => 'Those dates are past the free limit of ' . siteMaxRangeDays($pdo) . ' days from today.',
        'PLAN_CALENDARS' => 'You already have ' . plansConfig([], $pdo)['free_calendars'] . (plansConfig([], $pdo)['free_calendars'] === 1 ? ' calendar' : ' calendars') . ' running. A place opens up when one finishes.',
        'PLAN_PASS_FULL' => 'This Monthly pass already has ' . plansConfig([], $pdo)['pass_calendars'] . ' calendars running. A place opens up when one finishes or is deleted.',
        'PLAN_CREDIT_CONFIRM' => 'This would use your extra calendar. Reload the page and try again.',
    ];
    respond(403, ['status' => 'error', 'code' => $decision, 'message' => $messages[$decision]]);
}

/** Uses up one credit on this calendar. Call inside the transaction that locked the account. */
function planSpendCredit(PDO $pdo, int $accountId, int $calendarId): void {
    $stmt = $pdo->prepare('UPDATE accounts SET extra_credits = extra_credits - 1 WHERE id = :id AND extra_credits > 0');
    $stmt->execute([':id' => $accountId]);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('No extra calendar left to spend');
    if (planCreditsReady($pdo)) {
        $pdo->prepare(
            'DELETE FROM extra_credits WHERE account_id = :aid ORDER BY expires_on IS NULL, expires_on, id LIMIT 1'
        )->execute([':aid' => $accountId]);
    }
    $pdo->prepare('UPDATE calendars SET paid_extra = 1 WHERE id = :id')->execute([':id' => $calendarId]);
    logSecurityEvent('PLAN_CREDIT_SPENT', ['account_id' => $accountId, 'calendar_id' => $calendarId]);
}

/**
 * How far an organiser can move a calendar's last date, for Calendar settings.
 * free_end_date is null when no credit is involved; otherwise dates after it use one.
 * pass_end is set while a pass's cover decides the limit.
 * @param array $cal id, group_id, start_date, end_date, paid_extra
 */
function planCalendarLimits(PDO $pdo, array $cal, int $accountId): array {
    $start = (string)$cal['start_date'];
    $end = (string)$cal['end_date'];
    $status = planStatus($pdo, $accountId, false, (int)$cal['id']);
    $paidEnd = max($end, planPaidEnd($pdo, $start));
    if ((int)$cal['paid_extra'] === 1) {
        return ['max_end_date' => $paidEnd, 'free_end_date' => null, 'credits' => $status['credits']];
    }
    $freeLimit = planFreeEnd($pdo, $start);
    $hubEnd = planHubEnd($pdo, planHubOwner($pdo, $cal['group_id'] !== null ? (int)$cal['group_id'] : null));
    $hasPlace = $end >= planToday() || $status['running'] < plansConfig([], $pdo)['free_calendars'];
    $limit = planCoverEnd($pdo, $status, $start, $hubEnd) ?? ($hasPlace ? $freeLimit : $end);
    $capped = $status['has_pass'] || ($hubEnd !== null && !planFreeSpare($pdo, $status) && $hubEnd < $freeLimit);
    $limit = min($paidEnd, max($end, $limit));
    if ($capped && $limit >= $paidEnd) {
        return ['max_end_date' => $paidEnd, 'free_end_date' => null, 'credits' => $status['credits']];
    }
    return [
        'max_end_date' => $status['credits'] > 0 ? $paidEnd : $limit,
        'free_end_date' => $limit,
        'credits' => $status['credits'],
        'pass_end' => $capped ? $limit : null,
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
    ] + planLimitValues($settings);
    $numbers = [];
    foreach (array_merge(['free_calendars', 'free_days', 'paid_days', 'pass_months', 'grace_days', 'hub_calendars'], array_keys(PLAN_LIMITS)) as $name) {
        $numbers[$name] = (int)$info[$name];
    }
    $info['points'] = planPointsShown($settings['points'], $numbers);
    $info['pass_per'] = planPointsShown(['per' => [$settings['pass_per']]], $numbers)['per'][0] ?? null;
    if ($acct !== null) {
        $status = planStatus($pdo, (int)$acct['id']);
        $status['hubs'] = planHubCount($pdo, (int)$acct['id']);
        $status['hub_limit'] = planHubLimit($status['has_pass'], $pdo);
        $status['pass_end'] = $status['has_pass'] ? planPassEnd($pdo, (string)$status['pass_until']) : null;
        $info['account'] = $status;
    }
    return $info;
}

/** Adds purchases.payment_ref (migrations/021) on first use. Call outside a transaction. */
function planPaymentRefReady(PDO $pdo): bool {
    static $cache = [];
    $key = spl_object_id($pdo);
    if (isset($cache[$key])) return $cache[$key];
    try {
        $pdo->query('SELECT payment_ref FROM purchases LIMIT 0');
        return $cache[$key] = true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) return false;
    }
    try {
        $pdo->exec('ALTER TABLE `purchases` ADD COLUMN IF NOT EXISTS `payment_ref` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL');
        return $cache[$key] = true;
    } catch (PDOException $e) {
        return $cache[$key] = false;
    }
}

/**
 * This account's own purchases, newest first. ref is the Stripe Payment Intent id the buyer
 * can quote, or the Checkout Session id for purchases recorded before that was saved.
 * @return list<array{product: string, amount_cents: int, currency: string, at: int, ref: string}>
 */
function planPurchases(PDO $pdo, int $accountId): array {
    if (!plansTablesReady($pdo)) return [];
    $stmt = planPaymentRefReady($pdo)
        ? $pdo->prepare(
            "SELECT product, amount_cents, currency, UNIX_TIMESTAMP(created_at) AS at,
                    COALESCE(NULLIF(payment_ref, ''), stripe_session) AS ref FROM purchases
             WHERE account_id = :aid ORDER BY created_at DESC, id DESC LIMIT 100")
        : $pdo->prepare(
            'SELECT product, amount_cents, currency, UNIX_TIMESTAMP(created_at) AS at, stripe_session AS ref FROM purchases
             WHERE account_id = :aid ORDER BY created_at DESC, id DESC LIMIT 100');
    $stmt->execute([':aid' => $accountId]);
    return array_map(static fn (array $r): array => [
        'product' => (string)$r['product'],
        'amount_cents' => (int)$r['amount_cents'],
        'currency' => strtoupper((string)$r['currency']),
        'at' => (int)$r['at'],
        'ref' => (string)$r['ref'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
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

    $creditsReady = planCreditsReady($pdo);
    $refReady = planPaymentRefReady($pdo);
    $intent = $session['payment_intent'] ?? null;
    if (is_array($intent)) $intent = $intent['id'] ?? null;
    $paymentRef = is_string($intent) && preg_match('/^pi_[A-Za-z0-9_]{1,252}$/', $intent) ? $intent : null;
    $onSale = plansEnabled($pdo, $config);
    $pdo->beginTransaction();
    try {
        if ($accountId !== null) {
            $stmt = $pdo->prepare('SELECT extra_credits FROM accounts WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $accountId]);
            $held = $stmt->fetchColumn();
            if ($held === false) $accountId = null;
            elseif ($creditsReady) planSyncCredits($pdo, $accountId, (int)$held);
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
            // A resent notice can fill in the reference of a purchase recorded before it was saved
            if ($refReady && $paymentRef !== null) {
                $pdo->prepare('UPDATE purchases SET payment_ref = :ref WHERE stripe_session = :s AND payment_ref IS NULL')
                    ->execute([':ref' => $paymentRef, ':s' => $sessionId]);
            }
            return 'repeat';
        }
        if ($refReady && $paymentRef !== null) {
            $pdo->prepare('UPDATE purchases SET payment_ref = :ref WHERE stripe_session = :s')
                ->execute([':ref' => $paymentRef, ':s' => $sessionId]);
        }
        if ($accountId !== null && $product === 'extra') {
            $pdo->prepare('UPDATE accounts SET extra_credits = extra_credits + 1 WHERE id = :id')->execute([':id' => $accountId]);
            if ($creditsReady) planAddCredit($pdo, $accountId, $onSale ? planCreditExpiry($pdo) : null);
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
