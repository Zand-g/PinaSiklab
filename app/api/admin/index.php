<?php
// City Admin app. Adds the admin dashboard that Demo Controls only stood in for.
require_once __DIR__ . '/../_shared/bootstrap.php';
$action = api_start();
$in = body();

// ---- Sign-in (demo PIN from settings; replace with real accounts before use) ----
if ($action === 'login') {
    $pin = clean_text($in['pin'] ?? '', 10);
    $expected = (string) setting('admin_pin');
    if ($expected === '' || $pin === '' || !hash_equals($expected, $pin)) {
        fail('bad_pin');
    }
    session_regenerate_id(true);
    $_SESSION['admin'] = ['name' => setting('admin_name') ?: 'City Admin'];
    audit('admin', 'sign_in', 'City Admin signed in', 'session', null);
    json_out(['ok' => true, 'admin' => $_SESSION['admin']]);
}

if ($action === 'logout') {
    if (!empty($_SESSION['admin'])) {
        audit('admin ' . $_SESSION['admin']['name'], 'sign_out', 'City Admin signed out', 'session', null);
    }
    unset($_SESSION['admin']);
    json_out(['ok' => true]);
}

if ($action === 'state' && empty($_SESSION['admin'])) {
    json_out(['ok' => true, 'logged_in' => false]);
}

$admin = require_admin();
$actor = 'admin ' . ($admin['name'] ?? 'City Admin');

function admin_new_supplier_id(): string
{
    $max = db()->query('SELECT MAX(CAST(SUBSTRING(id, 3) AS UNSIGNED)) FROM suppliers')->fetchColumn();
    return 'S-' . sprintf('%04d', (int) $max + 1);
}

function like_q(string $q): string
{
    return '%' . $q . '%';
}

function list_out(array $rows, int $total, int $page, int $per = 25): never
{
    json_out([
        'ok' => true,
        'rows' => $rows,
        'total' => $total,
        'page' => $page,
        'per' => $per,
        'pages' => max(1, (int) ceil($total / $per)),
    ]);
}

function valid_date(string $value): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

function setting_guard(string $key, string $value): void
{
    if (in_array($key, ['baseline_mode', 'funding_active'], true) && !in_array($value, ['0', '1'], true)) {
        fail('bad_setting');
    }
    if ($key === 'payout_threshold' && (!is_numeric($value) || (float) $value < 0)) {
        fail('bad_setting');
    }
    if ($key === 'flag_jump_multiple' && (!is_numeric($value) || (float) $value <= 0)) {
        fail('bad_setting');
    }
    if ($key === 'admin_pin' && (strlen($value) < 4 || strlen($value) > 10)) {
        fail('bad_setting');
    }
    if ($key === 'carbon_factor_kg_co2e_per_kg' && (!is_numeric($value) || (float) $value <= 0 || (float) $value > 10)) {
        fail('bad_setting');
    }
}

switch ($action) {
    // ---- Overview and form options ----
    case 'state':
        $count = fn(string $sql): int => (int) db()->query($sql)->fetchColumn();
        $sum = fn(string $sql): float => round((float) db()->query($sql)->fetchColumn(), 4);
        $counts = [
            'suppliers' => $count('SELECT COUNT(*) FROM suppliers'),
            'active_suppliers' => $count("SELECT COUNT(*) FROM suppliers WHERE status = 'active'"),
            'pending_suppliers' => $count("SELECT COUNT(*) FROM suppliers WHERE status = 'pending'"),
            'crates' => $count('SELECT COUNT(*) FROM crates'),
            'active_crates' => $count("SELECT COUNT(*) FROM crates WHERE status = 'active'"),
            'staff' => $count('SELECT COUNT(*) FROM staff WHERE is_active = 1'),
            'stations' => $count('SELECT COUNT(*) FROM stations WHERE is_active = 1'),
            'pending_payouts' => $count("SELECT COUNT(*) FROM payouts WHERE status = 'pending'"),
            'carbon_draft' => $count("SELECT COUNT(*) FROM carbon_credits WHERE status = 'draft'"),
            'carbon_verified' => $count("SELECT COUNT(*) FROM carbon_credits WHERE status = 'verified'"),
            'carbon_issued' => $count("SELECT COUNT(*) FROM carbon_credits WHERE status = 'issued'"),
            'carbon_retired' => $count("SELECT COUNT(*) FROM carbon_credits WHERE status = 'retired'"),
            'carbon_issued_tonnes' => $sum("SELECT COALESCE(SUM(tonnes_co2e), 0) FROM carbon_credits WHERE status IN ('issued', 'retired')"),
            'carbon_retired_tonnes' => $sum("SELECT COALESCE(SUM(tonnes_co2e), 0) FROM carbon_credits WHERE status = 'retired'"),
            'carbon_basis_kg' => $sum("SELECT COALESCE(SUM(basis_kg), 0) FROM carbon_credits WHERE status IN ('issued', 'retired')"),
        ];
        json_out([
            'ok' => true,
            'logged_in' => true,
            'admin' => $admin,
            'counts' => $counts,
            'supplier_options' => db()->query('SELECT id, name, status, type FROM suppliers ORDER BY name')->fetchAll(),
            'station_options' => db()->query('SELECT id, name, is_active FROM stations ORDER BY name')->fetchAll(),
            'settings' => db()->query('SELECT * FROM settings ORDER BY k')->fetchAll(),
            'rates' => rate_at(now()),
            'recent' => db()->query('SELECT id, actor, action, entity_type, entity_id, detail, created_at FROM audit_log ORDER BY id DESC LIMIT 8')->fetchAll(),
            'carbon_recent' => db()->query('SELECT id, credit_no, period_start, period_end, basis_kg, tonnes_co2e, status, created_at FROM carbon_credits ORDER BY id DESC LIMIT 5')->fetchAll(),
        ]);

    // ---- Searchable lists ----
    case 'list':
        $entity = (string) ($in['entity'] ?? '');
        $q = clean_text($in['q'] ?? '', 80);
        $like = like_q($q);
        $page = max(1, (int) ($in['page'] ?? 1));
        $per = 25;
        $offset = ($page - 1) * $per;

        if ($entity === 'suppliers') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (s.id LIKE ? OR s.name LIKE ? OR s.mobile LIKE ? OR s.section LIKE ?)';
                array_push($params, $like, $like, $like, $like);
            }
            if (!empty($in['status'])) {
                $where .= ' AND s.status = ?';
                $params[] = $in['status'];
            }
            $total = db()->prepare("SELECT COUNT(*) FROM suppliers s WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT s.*, (SELECT COUNT(*) FROM crates c WHERE c.supplier_id = s.id) AS crate_count FROM suppliers s WHERE $where ORDER BY s.created_at DESC, s.id DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$row) {
                $row['balance'] = balance($row['id']);
            }
            unset($row);
            list_out($rows, (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'crates') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (c.code LIKE ? OR c.status LIKE ? OR s.name LIKE ?)';
                array_push($params, $like, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM crates c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT c.*, s.name AS supplier_name FROM crates c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE $where ORDER BY c.code LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'staff') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (s.name LIKE ? OR t.name LIKE ?)';
                array_push($params, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM staff s JOIN stations t ON t.id = s.station_id WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT s.*, t.name AS station FROM staff s JOIN stations t ON t.id = s.station_id WHERE $where ORDER BY s.name LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'stations') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND t.name LIKE ?';
                $params[] = $like;
            }
            $total = db()->prepare("SELECT COUNT(*) FROM stations t WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT t.*,
                    (SELECT COUNT(*) FROM staff s WHERE s.station_id = t.id AND s.is_active = 1) AS staff_count,
                    (SELECT COUNT(*) FROM dropoffs d WHERE d.station_id = t.id) AS dropoff_count
                FROM stations t WHERE $where ORDER BY t.name LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'rates') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (changed_by LIKE ? OR CAST(clean AS CHAR) LIKE ?)';
                array_push($params, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM rates WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT * FROM rates WHERE $where ORDER BY effective_at DESC, id DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'payouts') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (p.ref LIKE ? OR s.name LIKE ? OR p.status LIKE ?)';
                array_push($params, $like, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM payouts p JOIN suppliers s ON s.id = p.supplier_id WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT p.*, s.name, s.payout_channel FROM payouts p JOIN suppliers s ON s.id = p.supplier_id WHERE $where ORDER BY p.id DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'carbon') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (credit_no LIKE ? OR status LIKE ? OR registry_ref LIKE ? OR notes LIKE ?)';
                array_push($params, $like, $like, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM carbon_credits WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT * FROM carbon_credits WHERE $where ORDER BY id DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'logs') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (actor LIKE ? OR action LIKE ? OR entity_type LIKE ? OR entity_id LIKE ? OR detail LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like);
            }
            if (!empty($in['log_action'])) {
                $where .= ' AND action = ?';
                $params[] = clean_text($in['log_action'], 40);
            }
            if (!empty($in['log_entity'])) {
                $where .= ' AND entity_type = ?';
                $params[] = clean_text($in['log_entity'], 40);
            }
            if (!empty($in['from']) && valid_date((string) $in['from'])) {
                $where .= ' AND created_at >= ?';
                $params[] = $in['from'] . ' 00:00:00';
            }
            if (!empty($in['to']) && valid_date((string) $in['to'])) {
                $where .= ' AND created_at <= ?';
                $params[] = $in['to'] . ' 23:59:59';
            }
            $total = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT * FROM audit_log WHERE $where ORDER BY id DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            list_out($stmt->fetchAll(), (int) $total->fetchColumn(), $page, $per);
        }

        if ($entity === 'settings') {
            $where = '1=1';
            $params = [];
            if ($q !== '') {
                $where .= ' AND (k LIKE ? OR v LIKE ? OR note LIKE ?)';
                array_push($params, $like, $like, $like);
            }
            $total = db()->prepare("SELECT COUNT(*) FROM settings WHERE $where");
            $total->execute($params);
            $stmt = db()->prepare("SELECT * FROM settings WHERE $where ORDER BY k");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            list_out($rows, (int) $total->fetchColumn(), 1, max(1, count($rows)));
        }

        fail('unknown_entity', 404);

    // ---- Supplier create/update. Activation stays with station staff (FR11). ----
    case 'supplier_save':
        $id = clean_text($in['id'] ?? '', 10);
        $before = $id !== '' ? get_supplier($id) : null;
        if ($id !== '' && !$before) {
            fail('not_found', 404);
        }
        $type = (string) ($in['type'] ?? 'vendor');
        $name = clean_text($in['name'] ?? '');
        $section = clean_text($in['section'] ?? '');
        $mobile = clean_text($in['mobile'] ?? '', 11);
        $channel = (string) ($in['payout_channel'] ?? 'gcash');
        $account = clean_text($in['payout_account'] ?? '', 40);
        $tag = $in['tag'] ?? null;
        if ($tag === '') {
            $tag = null;
        }
        $lang = (string) ($in['lang'] ?? 'fil');
        if ($name === '' || $section === '' || $account === '') {
            fail('missing_fields');
        }
        if (!in_array($type, ['vendor', 'coop', 'household'], true) || !in_array($channel, ['gcash', 'bank'], true) || !in_array($lang, ['fil', 'ilo', 'en'], true)) {
            fail('missing_fields');
        }
        if ($tag !== null && !in_array($tag, ['additional', 'existing'], true)) {
            fail('bad_tag');
        }
        if (!valid_mobile($mobile)) {
            fail('bad_mobile');
        }
        $dup = db()->prepare('SELECT id FROM suppliers WHERE mobile = ? AND id <> ?');
        $dup->execute([$mobile, $id]);
        if ($dup->fetchColumn() !== false) {
            fail('mobile_taken', 409);
        }

        if ($id === '') {
            $id = admin_new_supplier_id();
            db()->prepare('INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, tag, ubak, lang, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $type, $name, $section, $mobile, $channel, $account, 'pending', $tag, !empty($in['ubak']) ? 1 : 0, $lang, now()]);
            $after = get_supplier($id);
            audit_change($actor, 'supplier_create', 'supplier', $id, null, $after, 'Supplier created as pending');
            json_out(['ok' => true, 'id' => $id]);
        }

        $status = (string) ($in['status'] ?? $before['status']);
        if (!in_array($status, ['pending', 'active', 'rejected', 'inactive'], true)) {
            fail('bad_status');
        }
        if ($status !== $before['status']) {
            if (in_array($before['status'], ['pending', 'rejected'], true)) {
                fail('use_station_activation');
            }
            if ($status === 'active' && empty($before['consent_at'])) {
                fail('consent_required');
            }
            if ($status === 'rejected') {
                fail('use_station_rejection');
            }
        }
        db()->prepare('UPDATE suppliers SET type = ?, name = ?, section = ?, mobile = ?, payout_channel = ?, payout_account = ?, status = ?, tag = ?, ubak = ?, lang = ? WHERE id = ?')
            ->execute([$type, $name, $section, $mobile, $channel, $account, $status, $tag, !empty($in['ubak']) ? 1 : 0, $lang, $id]);
        $after = get_supplier($id);
        audit_change($actor, 'supplier_update', 'supplier', $id, $before, $after, 'Supplier updated');
        json_out(['ok' => true, 'id' => $id]);

    // ---- Crates: create/update, then reassign/retire/lost. No deletes (FR6). ----
    case 'crate_save':
        $code = strtoupper(clean_text($in['code'] ?? '', 12));
        $supplierId = clean_text($in['supplier_id'] ?? '', 10) ?: null;
        $tare = round((float) ($in['tare_kg'] ?? 0), 1);
        $capacity = round((float) ($in['capacity_kg'] ?? 0), 1);
        if (!preg_match('/^[A-Z0-9-]{3,12}$/', $code)) {
            fail('bad_code');
        }
        if ($tare <= 0 || $capacity <= $tare) {
            fail('bad_crate');
        }
        if ($supplierId !== null) {
            $s = get_supplier($supplierId);
            if (!$s || $s['status'] !== 'active') {
                fail('supplier_not_active');
            }
        }
        $stmt = db()->prepare('SELECT * FROM crates WHERE code = ?');
        $stmt->execute([$code]);
        $before = $stmt->fetch() ?: null;
        if (!$before) {
            db()->prepare('INSERT INTO crates (code, supplier_id, tare_kg, capacity_kg, status) VALUES (?, ?, ?, ?, ?)')
                ->execute([$code, $supplierId, $tare, $capacity, 'active']);
            db()->prepare('INSERT INTO crate_events (crate_code, action, detail, staff_id, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$code, 'created', $supplierId ? 'To ' . $supplierId : 'Unassigned', null, now()]);
            $after = ['code' => $code, 'supplier_id' => $supplierId, 'tare_kg' => $tare, 'capacity_kg' => $capacity, 'status' => 'active'];
            audit_change($actor, 'crate_create', 'crate', $code, null, $after, 'Crate created');
            json_out(['ok' => true, 'code' => $code]);
        }
        db()->prepare('UPDATE crates SET supplier_id = ?, tare_kg = ?, capacity_kg = ? WHERE code = ?')
            ->execute([$supplierId, $tare, $capacity, $code]);
        if ((string) $before['supplier_id'] !== (string) $supplierId) {
            db()->prepare('INSERT INTO crate_events (crate_code, action, detail, staff_id, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$code, 'reassigned', $supplierId ? 'To ' . $supplierId : 'Unassigned', null, now()]);
        }
        $after = ['code' => $code, 'supplier_id' => $supplierId, 'tare_kg' => $tare, 'capacity_kg' => $capacity, 'status' => $before['status']];
        audit_change($actor, 'crate_update', 'crate', $code, $before, $after, 'Crate updated');
        json_out(['ok' => true, 'code' => $code]);

    case 'crate_op':
        $code = strtoupper(clean_text($in['code'] ?? '', 12));
        $op = (string) ($in['op'] ?? '');
        $stmt = db()->prepare('SELECT * FROM crates WHERE code = ?');
        $stmt->execute([$code]);
        $before = $stmt->fetch();
        if (!$before) {
            fail('not_found', 404);
        }
        if (in_array($op, ['retire', 'lost'], true)) {
            db()->prepare('UPDATE crates SET status = ? WHERE code = ?')->execute([$op === 'retire' ? 'retired' : 'lost', $code]);
            $detail = '';
        } elseif ($op === 'activate') {
            if (empty($before['supplier_id'])) {
                fail('supplier_required');
            }
            db()->prepare("UPDATE crates SET status = 'active' WHERE code = ?")->execute([$code]);
            $detail = '';
        } elseif ($op === 'reassign') {
            $target = get_supplier(clean_text($in['supplier_id'] ?? '', 10));
            if (!$target || $target['status'] !== 'active') {
                fail('supplier_not_active');
            }
            db()->prepare("UPDATE crates SET supplier_id = ?, status = 'active' WHERE code = ?")->execute([$target['id'], $code]);
            $detail = 'To ' . $target['id'];
        } else {
            fail('bad_op');
        }
        db()->prepare('INSERT INTO crate_events (crate_code, action, detail, staff_id, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$code, $op, $detail, null, now()]);
        $stmt->execute([$code]);
        $after = $stmt->fetch();
        audit_change($actor, 'crate_' . $op, 'crate', $code, $before, $after, $detail);
        json_out(['ok' => true]);

    // ---- Staff accounts (FR76, FR78) ----
    case 'staff_save':
        $id = (int) ($in['id'] ?? 0);
        $stationId = (int) ($in['station_id'] ?? 0);
        $name = clean_text($in['name'] ?? '');
        $pin = clean_text($in['pin'] ?? '', 10);
        $active = !empty($in['is_active']) ? 1 : 0;
        $station = db()->prepare('SELECT * FROM stations WHERE id = ?');
        $station->execute([$stationId]);
        $stationRow = $station->fetch();
        if (!$stationRow) {
            fail('bad_station');
        }
        if ($name === '') {
            fail('missing_fields');
        }
        if ($pin !== '' && !preg_match('/^\d{4,10}$/', $pin)) {
            fail('bad_pin');
        }
        // Sign-in is by PIN alone, so two staff with one PIN would log each other's drop-offs.
        if ($pin !== '') {
            $taken = db()->prepare('SELECT COUNT(*) FROM staff WHERE pin = ? AND id <> ?');
            $taken->execute([$pin, $id]);
            if ((int) $taken->fetchColumn() > 0) {
                fail('pin_taken', 409);
            }
        }
        if ($id === 0) {
            if ($pin === '') {
                fail('missing_fields');
            }
            db()->prepare('INSERT INTO staff (station_id, name, pin, is_active) VALUES (?, ?, ?, 1)')->execute([$stationId, $name, $pin]);
            $id = (int) db()->lastInsertId();
            $after = ['id' => $id, 'station_id' => $stationId, 'name' => $name, 'is_active' => 1];
            audit_change($actor, 'staff_create', 'staff', (string) $id, null, $after, 'Staff account created');
            json_out(['ok' => true, 'id' => $id]);
        }
        $stmt = db()->prepare('SELECT * FROM staff WHERE id = ?');
        $stmt->execute([$id]);
        $before = $stmt->fetch();
        if (!$before) {
            fail('not_found', 404);
        }
        $leavesStation = (int) $before['is_active'] === 1 && (!$active || $stationId !== (int) $before['station_id']);
        if ($leavesStation) {
            $activeCount = db()->prepare('SELECT COUNT(*) FROM staff WHERE station_id = ? AND is_active = 1');
            $activeCount->execute([(int) $before['station_id']]);
            if ((int) $activeCount->fetchColumn() <= 1) {
                fail('last_staff');
            }
        }
        if ($pin !== '') {
            db()->prepare('UPDATE staff SET station_id = ?, name = ?, pin = ?, is_active = ? WHERE id = ?')->execute([$stationId, $name, $pin, $active, $id]);
        } else {
            db()->prepare('UPDATE staff SET station_id = ?, name = ?, is_active = ? WHERE id = ?')->execute([$stationId, $name, $active, $id]);
        }
        $stmt->execute([$id]);
        $after = $stmt->fetch();
        audit_change($actor, 'staff_update', 'staff', (string) $id, $before, $after, 'Staff account updated');
        json_out(['ok' => true, 'id' => $id]);

    // ---- Stations (FR77, FR78) ----
    case 'station_save':
        $id = (int) ($in['id'] ?? 0);
        $name = clean_text($in['name'] ?? '');
        $active = !empty($in['is_active']) ? 1 : 0;
        if ($name === '') {
            fail('missing_fields');
        }
        if ($id === 0) {
            db()->prepare('INSERT INTO stations (name, is_active) VALUES (?, 1)')->execute([$name]);
            $id = (int) db()->lastInsertId();
            audit_change($actor, 'station_create', 'station', (string) $id, null, ['id' => $id, 'name' => $name, 'is_active' => 1], 'Station created');
            json_out(['ok' => true, 'id' => $id]);
        }
        $stmt = db()->prepare('SELECT * FROM stations WHERE id = ?');
        $stmt->execute([$id]);
        $before = $stmt->fetch();
        if (!$before) {
            fail('not_found', 404);
        }
        if (!$active && (int) $before['is_active'] === 1) {
            $staffCount = db()->prepare('SELECT COUNT(*) FROM staff WHERE station_id = ? AND is_active = 1');
            $staffCount->execute([$id]);
            if ((int) $staffCount->fetchColumn() > 0) {
                fail('station_has_staff');
            }
        }
        db()->prepare('UPDATE stations SET name = ?, is_active = ? WHERE id = ?')->execute([$name, $active, $id]);
        $stmt->execute([$id]);
        $after = $stmt->fetch();
        audit_change($actor, 'station_update', 'station', (string) $id, $before, $after, 'Station updated');
        json_out(['ok' => true, 'id' => $id]);

    // ---- Rates are versioned. A change adds a row; past values stay (FR36, FR41). ----
    case 'rate_save':
        $effective = clean_text($in['effective_at'] ?? '', 19);
        $effective = str_replace('T', ' ', $effective);
        if ($effective === '' || strtotime($effective) === false) {
            $effective = now();
        } else {
            $effective = date('Y-m-d H:i:s', strtotime($effective));
        }
        // Clean is required. Minor and existing bonus may stay blank, which means [TBD] and pays nothing.
        $num = function ($v): ?float {
            $v = trim((string) ($v ?? ''));
            if ($v === '') {
                return null;
            }
            if (!is_numeric($v) || (float) $v < 0) {
                fail('bad_rate');
            }
            return round((float) $v, 2);
        };
        $clean = $num($in['clean'] ?? '');
        $minor = $num($in['minor'] ?? '');
        $bonus = $num($in['existing_bonus'] ?? '');
        if ($clean === null) {
            fail('bad_rate');
        }
        // A mixed load never earns more than a clean one, and waste that already reached Irisan
        // earns only a quality bonus, never more than the full rate (rules: rates).
        if (($minor !== null && $minor > $clean) || ($bonus !== null && $bonus > $clean)) {
            fail('rate_order');
        }
        db()->prepare('INSERT INTO rates (effective_at, clean, minor, existing_bonus, changed_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$effective, $clean, $minor, $bonus, $admin['name'] ?? 'City Admin']);
        $id = (int) db()->lastInsertId();
        $after = ['id' => $id, 'effective_at' => $effective, 'clean' => $clean, 'minor' => $minor, 'existing_bonus' => $bonus, 'changed_by' => $admin['name'] ?? 'City Admin'];
        audit_change($actor, 'rate_create', 'rate', (string) $id, null, $after, 'New rate version');
        json_out(['ok' => true, 'id' => $id]);

    // ---- Settings (NFR13) ----
    case 'setting_save':
        $key = clean_text($in['k'] ?? '', 40);
        $value = clean_text($in['v'] ?? '', 100);
        $stmt = db()->prepare('SELECT * FROM settings WHERE k = ?');
        $stmt->execute([$key]);
        $before = $stmt->fetch();
        if (!$before) {
            fail('not_found', 404);
        }
        setting_guard($key, $value);
        db()->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([$value, $key]);
        $after = ['k' => $key, 'v' => $value, 'note' => $before['note']];
        audit_change($actor, 'setting_update', 'setting', $key, $before, $after, $key . ' changed');
        json_out(['ok' => true]);

    // ---- Payout list, approval and channel result (FR43-FR47) ----
    case 'payout_op':
        $op = (string) ($in['op'] ?? '');
        $pdo = db();
        if ($op === 'generate') {
            if (setting('funding_active') !== '1') {
                fail('no_funding');
            }
            $threshold = (float) setting('payout_threshold');
            $made = 0;
            $pdo->beginTransaction();
            foreach ($pdo->query("SELECT id FROM suppliers WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $supplierId) {
                $open = $pdo->prepare("SELECT COUNT(*) FROM payouts WHERE supplier_id = ? AND status = 'pending'");
                $open->execute([$supplierId]);
                $bal = balance($supplierId);
                if ((int) $open->fetchColumn() === 0 && $bal >= $threshold) {
                    $pdo->prepare('INSERT INTO payouts (supplier_id, amount, created_at, updated_at) VALUES (?, ?, ?, ?)')->execute([$supplierId, $bal, now(), now()]);
                    $made++;
                }
            }
            audit($actor, 'payout_list', $made . ' suppliers', 'payout', null);
            $pdo->commit();
            json_out(['ok' => true, 'made' => $made]);
        }
        if ($op === 'approve') {
            if (setting('funding_active') !== '1') {
                fail('no_funding');
            }
            $pdo->beginTransaction();
            $rows = $pdo->query("SELECT * FROM payouts WHERE status = 'pending' AND approved_at IS NULL FOR UPDATE")->fetchAll();
            foreach ($rows as $p) {
                $ref = 'PO-' . date('ymd') . '-' . sprintf('%04d', $p['id']);
                $pdo->prepare('UPDATE payouts SET approved_at = ?, ref = ?, updated_at = ? WHERE id = ?')->execute([now(), $ref, now(), $p['id']]);
                add_ledger($p['supplier_id'], 'debit', -(float) $p['amount'], null, (int) $p['id'], 'Payout ' . $ref);
            }
            audit($actor, 'payout_approve', count($rows) . ' payouts', 'payout', null);
            $pdo->commit();
            json_out(['ok' => true, 'approved' => count($rows)]);
        }
        if ($op === 'mark') {
            $id = (int) ($in['id'] ?? 0);
            $status = (string) ($in['status'] ?? '');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT p.*, s.name, s.payout_channel FROM payouts p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $p = $stmt->fetch();
            if (!$p) {
                $pdo->rollBack();
                fail('not_found', 404);
            }
            $allowed = ($p['status'] === 'pending' && $p['approved_at'] && in_array($status, ['sent', 'failed'], true))
                || ($p['status'] === 'sent' && $status === 'returned');
            if (!$allowed) {
                $pdo->rollBack();
                fail('bad_status');
            }
            $pdo->prepare('UPDATE payouts SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, now(), $id]);
            $supplier = get_supplier($p['supplier_id']);
            $amount = number_format((float) $p['amount'], 2);
            if ($status === 'sent') {
                send_sms($supplier, 'sent', ['amt' => $amount, 'channel' => $p['payout_channel'] === 'gcash' ? 'GCash' : 'bank', 'ref' => $p['ref']]);
            } else {
                add_ledger($p['supplier_id'], 'adjustment', (float) $p['amount'], null, $id, 'Payout ' . $p['ref'] . ' ' . $status . '; back to balance');
                send_sms($supplier, 'failed', ['amt' => $amount]);
            }
            audit($actor, 'payout_' . $status, (string) $p['ref'], 'payout', (string) $id);
            $pdo->commit();
            json_out(['ok' => true]);
        }
        fail('bad_op');

    // ---- Carbon credits (FR83) ----
    case 'carbon_generate':
        $start = clean_text($in['period_start'] ?? '', 10);
        $end = clean_text($in['period_end'] ?? '', 10);
        if (!valid_date($start) || !valid_date($end) || $start > $end) {
            fail('bad_period');
        }
        $factor = round((float) ($in['factor'] ?? setting('carbon_factor_kg_co2e_per_kg')), 4);
        if ($factor <= 0 || $factor > 10) {
            fail('bad_factor');
        }
        $notes = clean_text($in['notes'] ?? '', 240);
        $pdo = db();
        $pdo->beginTransaction();
        // Accepted, facility-confirmed loads from additional suppliers. Each drop-off can be used once.
        $stmt = $pdo->prepare(
            "SELECT d.id, COALESCE((SELECT c.new_net_kg FROM corrections c WHERE c.dropoff_id = d.id ORDER BY c.id DESC LIMIT 1), d.net_kg) AS net_now
             FROM dropoffs d
             JOIN suppliers s ON s.id = d.supplier_id
             LEFT JOIN carbon_credit_dropoffs l ON l.dropoff_id = d.id
             WHERE l.dropoff_id IS NULL AND d.grade <> 'rejected' AND d.composted = 1 AND s.tag = 'additional'
               AND d.occurred_at >= ? AND d.occurred_at <= ?
             ORDER BY d.id FOR UPDATE"
        );
        $stmt->execute([$start . ' 00:00:00', $end . ' 23:59:59']);
        $rows = $stmt->fetchAll();
        if (!$rows) {
            $pdo->rollBack();
            fail('nothing_to_credit');
        }
        $basis = 0.0;
        foreach ($rows as $row) {
            $basis += (float) $row['net_now'];
        }
        $basis = round($basis, 1);
        if ($basis <= 0) {
            $pdo->rollBack();
            fail('nothing_to_credit');
        }
        $tonnes = round($basis * $factor / 1000, 4);
        $pdo->prepare('INSERT INTO carbon_credits (credit_no, period_start, period_end, basis_kg, factor_kg_co2e_per_kg, tonnes_co2e, status, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['PENDING', $start, $end, $basis, $factor, $tonnes, 'draft', $notes, $admin['name'] ?? 'City Admin', now()]);
        $id = (int) $pdo->lastInsertId();
        $creditNo = 'CC-' . date('Ym') . '-' . sprintf('%04d', $id);
        $pdo->prepare('UPDATE carbon_credits SET credit_no = ? WHERE id = ?')->execute([$creditNo, $id]);
        $link = $pdo->prepare('INSERT INTO carbon_credit_dropoffs (credit_id, dropoff_id) VALUES (?, ?)');
        foreach ($rows as $row) {
            $link->execute([$id, $row['id']]);
        }
        $pdo->prepare('INSERT INTO carbon_credit_events (credit_id, action, detail, actor, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, 'generated', $basis . ' kg basis from ' . count($rows) . ' verified drop-offs', $admin['name'] ?? 'City Admin', now()]);
        audit_change($actor, 'carbon_generate', 'carbon_credit', $creditNo, null, [
            'credit_no' => $creditNo, 'period_start' => $start, 'period_end' => $end,
            'basis_kg' => $basis, 'factor_kg_co2e_per_kg' => $factor, 'tonnes_co2e' => $tonnes, 'status' => 'draft',
        ], 'Carbon credit batch generated');
        $pdo->commit();
        json_out(['ok' => true, 'id' => $id, 'credit_no' => $creditNo, 'basis_kg' => $basis, 'tonnes_co2e' => $tonnes]);

    case 'carbon_op':
        $id = (int) ($in['id'] ?? 0);
        $op = (string) ($in['op'] ?? '');
        $stmt = db()->prepare('SELECT * FROM carbon_credits WHERE id = ?');
        $stmt->execute([$id]);
        $before = $stmt->fetch();
        if (!$before) {
            fail('not_found', 404);
        }
        $registryRef = clean_text($in['registry_ref'] ?? '', 60);
        $note = clean_text($in['note'] ?? '', 240);
        $detail = '';
        if ($op === 'verify') {
            if ($before['status'] !== 'draft') {
                fail('bad_status');
            }
            db()->prepare("UPDATE carbon_credits SET status = 'verified', verified_by = ?, verified_at = ? WHERE id = ?")
                ->execute([$admin['name'] ?? 'City Admin', now(), $id]);
        } elseif ($op === 'issue') {
            if ($before['status'] !== 'verified') {
                fail('bad_status');
            }
            if ($registryRef === '') {
                fail('registry_ref_required');
            }
            db()->prepare("UPDATE carbon_credits SET status = 'issued', issued_by = ?, issued_at = ?, registry_ref = ? WHERE id = ?")
                ->execute([$admin['name'] ?? 'City Admin', now(), $registryRef, $id]);
            $detail = 'Registry ref ' . $registryRef;
        } elseif ($op === 'retire') {
            if ($before['status'] !== 'issued') {
                fail('bad_status');
            }
            if ($note === '') {
                fail('note_required');
            }
            db()->prepare("UPDATE carbon_credits SET status = 'retired', retired_by = ?, retired_at = ? WHERE id = ?")
                ->execute([$admin['name'] ?? 'City Admin', now(), $id]);
            $detail = 'Retired: ' . $note;
        } elseif ($op === 'void') {
            if (!in_array($before['status'], ['draft', 'verified'], true)) {
                fail('bad_status');
            }
            if ($note === '') {
                fail('note_required');
            }
            db()->prepare("UPDATE carbon_credits SET status = 'void' WHERE id = ?")->execute([$id]);
            $detail = 'Voided: ' . $note;
        } else {
            fail('bad_op');
        }
        db()->prepare('INSERT INTO carbon_credit_events (credit_id, action, detail, actor, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $op, $detail, $admin['name'] ?? 'City Admin', now()]);
        $stmt->execute([$id]);
        $after = $stmt->fetch();
        audit_change($actor, 'carbon_' . $op, 'carbon_credit', $before['credit_no'], $before, $after, $detail);
        json_out(['ok' => true]);

    case 'carbon_csv':
        $id = (int) ($_GET['id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM carbon_credits WHERE id = ?');
        $stmt->execute([$id]);
        $credit = $stmt->fetch();
        if (!$credit) {
            fail('not_found', 404);
        }
        $stmt = db()->prepare(
            "SELECT d.record_no, d.occurred_at, d.supplier_id, s.name AS supplier_name, d.net_kg,
                    COALESCE((SELECT c.new_net_kg FROM corrections c WHERE c.dropoff_id = d.id ORDER BY c.id DESC LIMIT 1), d.net_kg) AS net_now,
                    d.grade, d.composted, t.name AS station
             FROM carbon_credit_dropoffs l
             JOIN dropoffs d ON d.id = l.dropoff_id
             JOIN suppliers s ON s.id = d.supplier_id
             JOIN stations t ON t.id = d.station_id
             WHERE l.credit_id = ? ORDER BY d.occurred_at, d.id"
        );
        $stmt->execute([$id]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="carbon-credit-' . preg_replace('/[^A-Za-z0-9-]/', '', $credit['credit_no']) . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['WasteLedger PH carbon credit export']);
        fputcsv($out, ['Credit number', $credit['credit_no']]);
        fputcsv($out, ['Period', $credit['period_start'] . ' to ' . $credit['period_end']]);
        fputcsv($out, ['Basis kg', $credit['basis_kg']]);
        fputcsv($out, ['Factor kg CO2e per kg', $credit['factor_kg_co2e_per_kg']]);
        fputcsv($out, ['Tonnes CO2e', $credit['tonnes_co2e']]);
        fputcsv($out, ['Status', $credit['status']]);
        fputcsv($out, ['Registry reference', $credit['registry_ref']]);
        fputcsv($out, []);
        fputcsv($out, ['Record', 'Date', 'Supplier ID', 'Supplier', 'Net kg', 'Corrected kg', 'Grade', 'Composted', 'Station']);
        while ($row = $stmt->fetch()) {
            fputcsv($out, [$row['record_no'], $row['occurred_at'], $row['supplier_id'], $row['supplier_name'], $row['net_kg'], $row['net_now'], $row['grade'], $row['composted'] ? 'yes' : 'no', $row['station']]);
        }
        fclose($out);
        exit;
}

fail('unknown_action', 404);
