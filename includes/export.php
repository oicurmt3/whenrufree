<?php
/**
 * includes/export.php - Organisers download their calendar results as CSV.
 *
 * Open and Hidden calendars list each person's answers. Blind calendars list totals only.
 * With limits on, export comes with a Corporate plan, including the grace days after it ends.
 * Calendars already marked as extra calendars can still be exported.
 */

declare(strict_types=1);

const EXPORT_MAX_CALENDARS = 200;

/** @return array{all: bool, any: bool, tokens: array<string, true>} */
function exportAccess(PDO $pdo, array $config, int $accountId): array {
    if (!plansEnabled($pdo, $config)) return ['all' => true, 'any' => true, 'tokens' => []];
    $stmt = $pdo->prepare('SELECT pass_until FROM accounts WHERE id = :id');
    $stmt->execute([':id' => $accountId]);
    $until = $stmt->fetchColumn();
    if (is_string($until) && $until !== '' && planAddDays($until, planGraceDays($pdo, $config)) >= gmdate('Y-m-d')) {
        return ['all' => true, 'any' => true, 'tokens' => []];
    }
    $stmt = $pdo->prepare(
        "SELECT c.token FROM users u JOIN calendars c ON c.id = u.calendar_id
         WHERE u.account_id = :aid AND u.role = 'admin' AND c.paid_extra = 1"
    );
    $stmt->execute([':aid' => $accountId]);
    $tokens = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    return ['all' => false, 'any' => $tokens !== [], 'tokens' => $tokens];
}

/** One CSV cell, made safe to open in a spreadsheet. */
function exportCell(mixed $value): string {
    $s = (string)$value;
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) $s = "'" . $s;
    return '"' . str_replace('"', '""', $s) . '"';
}

function exportLine(array $cells): string {
    return implode(',', array_map('exportCell', $cells)) . "\r\n";
}

function exportFileName(string $title): string {
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
    return substr($slug !== '' ? $slug : 'results', 0, 40) . '-' . gmdate('Y-m-d') . '.csv';
}

/**
 * @return array{filename: string, csv: string, calendars: int, skipped: int}
 */
function exportBuild(PDO $pdo, array $config, int $accountId, array $input): array {
    $access = exportAccess($pdo, $config, $accountId);
    if (!$access['any']) {
        respond(403, ['status' => 'error', 'code' => 'EXPORT_PLAN', 'message' => 'Exporting results comes with a Corporate plan.']);
    }
    $scope = (string)($input['scope'] ?? '');
    $capacity = bookingColumnsReady($pdo) ? 'c.slot_capacity' : 'NULL AS slot_capacity';
    $sql = "SELECT DISTINCT c.id, c.token, c.title, c.slots_json, c.statuses_json, c.start_date, c.end_date,
                   c.exclude_weekends, c.date_filter_mode, c.date_filter_dates, c.is_private, c.chosen_date, c.chosen_slot,
                   {$capacity}, g.title AS hub_title
            FROM users u JOIN calendars c ON c.id = u.calendar_id
            LEFT JOIN `groups` g ON g.id = c.group_id
            WHERE u.account_id = :aid AND u.role = 'admin'";
    $params = [':aid' => $accountId];
    $skipped = 0;
    $name = 'whenrufree-results';
    if ($scope === 'calendar') {
        $token = is_string($input['calendar'] ?? null) ? $input['calendar'] : '';
        $sql .= ' AND c.token = :t';
        $params[':t'] = $token;
    } elseif ($scope === 'hub') {
        $grp = getGroupByToken($pdo, is_string($input['hub'] ?? null) ? $input['hub'] : '');
        if (!$grp || (int)($grp['organiser_account_id'] ?? 0) !== $accountId) {
            respond(403, ['status' => 'error', 'message' => 'Only the Hub organiser can export its results.']);
        }
        $sql .= ' AND c.group_id = :gid';
        $params[':gid'] = (int)$grp['id'];
        $name = (string)$grp['title'];
        $all = $pdo->prepare('SELECT COUNT(*) FROM calendars WHERE group_id = :gid');
        $all->execute([':gid' => (int)$grp['id']]);
        $skipped = (int)$all->fetchColumn();
    } elseif ($scope !== 'all') {
        respond(400, ['status' => 'error', 'message' => 'Choose what to export']);
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY hub_title, c.start_date, c.id');
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($scope === 'hub') $skipped -= count($rows);
    $rows = array_values(array_filter($rows, fn ($r) => $access['all'] || isset($access['tokens'][(string)$r['token']])));
    if (!$rows) respond(404, ['status' => 'error', 'message' => 'There are no calendars here that you can export.']);
    if (count($rows) > EXPORT_MAX_CALENDARS) {
        respond(400, ['status' => 'error', 'message' => 'One export holds up to ' . EXPORT_MAX_CALENDARS . ' calendars. Export a Hub at a time.']);
    }
    if ($scope === 'calendar') $name = (string)$rows[0]['title'];

    $csv = "\xEF\xBB\xBF" . exportLine(['Hub', 'Calendar', 'Date', 'Time slot', 'Person', 'Answer', 'Count', 'Decided']);
    foreach ($rows as $cal) $csv .= exportCalendarRows($pdo, $cal);
    logSecurityEvent('RESULTS_EXPORTED', ['account_id' => $accountId, 'calendars' => count($rows)]);
    return ['filename' => exportFileName($name), 'csv' => $csv, 'calendars' => count($rows), 'skipped' => max(0, $skipped)];
}

function exportCalendarRows(PDO $pdo, array $cal): string {
    $hub = $cal['hub_title'] !== null ? ((string)$cal['hub_title'] ?: 'Untitled Hub') : '';
    $title = (string)$cal['title'] !== '' ? (string)$cal['title'] : 'Untitled calendar';
    [$okS, $statuses] = validateStatusesArray(json_decode((string)($cal['statuses_json'] ?? ''), true));
    if (!$okS) [, $statuses] = validateStatusesArray(null);
    $slots = json_decode((string)($cal['slots_json'] ?? ''), true);
    $slotOrder = array_flip(array_values(array_filter(is_array($slots) ? $slots : [], 'is_string')));
    $filter = calendarFilter($cal);
    $booking = bookingSettingsFromRow($cal)['capacity'] !== null;
    $blind = !in_array((int)$cal['is_private'], [0, 1], true);
    $skipBlocked = !$booking && membersTablesReady($pdo);
    $blocked = $skipBlocked ? ' AND u.blocked = 0' : '';
    $calId = (int)$cal['id'];

    if ($blind) {
        $stmt = $pdo->prepare(
            "SELECT a.day, a.slot, a.status, '' AS person, COUNT(*) AS cnt FROM availability a
             JOIN users u ON u.id = a.user_id
             WHERE a.calendar_id = :cid AND a.status > 0{$blocked}
             GROUP BY a.day, a.slot, a.status ORDER BY a.day, a.status"
        );
    } else {
        $stmt = $pdo->prepare(
            "SELECT a.day, a.slot, a.status, u.display_name AS person, 1 AS cnt FROM availability a
             JOIN users u ON u.id = a.user_id
             WHERE a.calendar_id = :cid AND a.status > 0{$blocked}
             ORDER BY a.day, u.display_name"
        );
    }
    $stmt->execute([':cid' => $calId]);
    $answers = $stmt->fetchAll();
    usort($answers, fn ($a, $b) => [$a['day'], $slotOrder[$a['slot']] ?? 99] <=> [$b['day'], $slotOrder[$b['slot']] ?? 99]);

    $out = '';
    $chosenSeen = false;
    foreach ($answers as $a) {
        $day = (string)$a['day'];
        if (calendarFilterHides($filter, $day)) continue;
        if (!empty($cal['start_date']) && !empty($cal['end_date']) && ($day < $cal['start_date'] || $day > $cal['end_date'])) continue;
        $dow = (int)gmdate('w', strtotime($day . 'T00:00:00Z'));
        if ((int)$cal['exclude_weekends'] === 1 && ($dow === 0 || $dow === 6)) continue;
        $label = $statuses[(int)$a['status'] - 1]['label'] ?? '';
        $chosen = $cal['chosen_date'] === $day && $cal['chosen_slot'] === $a['slot'];
        $chosenSeen = $chosenSeen || $chosen;
        $out .= exportLine([$hub, $title, $day, $a['slot'], $blind ? 'Everyone' : $a['person'], $label, (int)$a['cnt'], $chosen ? 'Yes' : '']);
    }
    if (!$chosenSeen && !empty($cal['chosen_date']) && !empty($cal['chosen_slot'])) {
        $out .= exportLine([$hub, $title, $cal['chosen_date'], $cal['chosen_slot'], '', '', 0, 'Yes']);
    }
    if ($out === '') $out = exportLine([$hub, $title, '', '', '', 'No answers yet', 0, '']);
    return $out;
}
