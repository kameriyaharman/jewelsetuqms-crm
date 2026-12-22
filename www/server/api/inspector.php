<?php
/* ---------- inspector app (PWA) ---------- */
function my_job(array $job): bool { $me = user(); return (int)$job['inspector_id'] === (int)$me['id'] || (int)$job['inspector2_id'] === (int)$me['id']; }
/** Can the current user change this SKU's inspection data? Super Admin: always. Inspector: while open, and after submit (until approved) when allowed. */
function item_editable(array $it, array $job): bool {
    if (is_role('super_admin')) return true;
    $st = ['PENDING', 'IN_PROGRESS', 'COMPLETED', 'RETURNED'];
    if (flag('inspector_edit_after_submit')) array_push($st, 'SUBMITTED', 'UNDER_REVIEW');
    return in_array($it['status'], $st, true) && in_array($job['status'], ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'RETURNED'], true);
}
const ITEM_INFO_FIELDS = ['sku', 'product', 'metal', 'plating', 'target_weight', 'length', 'lock_type', 'stamping', 'width', 'thickness', 'style_ref', 'stone_setting', 'spec_detail', 'instructions'];

api('GET', 'app/home', ['inspector'], function () {
    $me = user();
    $jobs = all("SELECT " . img_job_sql() . " img, j.id, j.job_no, j.po_no, j.status, j.scheduled_date, j.time_slot, j.location, c.code client_code, v.name vendor_name, (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id) skus,
       (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id AND i.status IN ('SUBMITTED','UNDER_REVIEW','APPROVED')) done,
       (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id AND i.status='RETURNED') ret, (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id AND i.status='HOLD') hold
       FROM qc_jobs j JOIN clients c ON c.id=j.client_id JOIN vendors v ON v.id=j.vendor_id
       WHERE (j.inspector_id=? OR j.inspector2_id=?) AND j.status IN ('ASSIGNED','IN_PROGRESS','SUBMITTED','UNDER_REVIEW','RETURNED','PARTIAL')
       ORDER BY CASE WHEN j.status='RETURNED' THEN 0 WHEN j.status='IN_PROGRESS' THEN 1 WHEN j.status='PARTIAL' THEN 3 ELSE 2 END, j.scheduled_date", [$me['id'], $me['id']]);
    $skus = all("SELECT " . img_item_sql() . " img, i.id, i.sku, i.product, i.ready_qty, i.status, j.job_no FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND j.status IN ('ASSIGNED','IN_PROGRESS','SUBMITTED','UNDER_REVIEW','RETURNED')", [$me['id'], $me['id']]);
    // vendor-wise folders: one card per vendor + client + location (1 design = 1 job card makes the job list long)
    $ck = open_checkin((int)$me['id']); $groups = [];
    if ($jobs) {
        $ids = implode(',', array_map(fn($j) => (int)$j['id'], $jobs));
        $meta = []; foreach (all("SELECT id, vendor_id, client_id FROM qc_jobs WHERE id IN ($ids)") as $m) $meta[$m['id']] = $m;
        $it = all("SELECT i.id, i.job_id, i.status, i.ready_qty, i.order_qty, i.parent_id, i.insp_date FROM qc_items i WHERE i.job_id IN ($ids)");
        $jrow = []; foreach (all("SELECT * FROM qc_jobs WHERE id IN ($ids)") as $x) $jrow[$x['id']] = $x;
        $done = ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'];
        foreach ($jobs as $j) {
            $m = $meta[$j['id']]; $k = $m['vendor_id'] . '-' . $m['client_id'];
            $g = &$groups[$k];
            $g = $g ?? ['key' => $k, 'vendor_id' => (int)$m['vendor_id'], 'client_id' => (int)$m['client_id'], 'vendor_name' => $j['vendor_name'], 'client_code' => $j['client_code'], 'location' => $j['location'],
                'img' => $j['img'], 'jobs' => 0, 'designs' => 0, 'open' => 0, 'pending_qty' => 0, 'today' => 0, 'ret' => 0, 'hold' => 0, 'next_date' => $j['scheduled_date'], 'job_ids' => []];
            $g['jobs']++; $g['job_ids'][] = (int)$j['id']; $g['ret'] += (int)$j['ret']; $g['hold'] += (int)$j['hold'];
            if ($j['scheduled_date'] < $g['next_date']) $g['next_date'] = $j['scheduled_date'];
            if (!$g['img'] && $j['img']) $g['img'] = $j['img'];
            unset($g);
        }
        $byJob = []; foreach ($jobs as $j) { $m = $meta[$j['id']]; $byJob[$j['id']] = $m['vendor_id'] . '-' . $m['client_id']; }
        foreach ($it as $i) {
            $g = &$groups[$byJob[$i['job_id']]];
            if (!$i['parent_id']) {   // one SKU line = original + its later lots
                $g['designs']++; $L = line_stats($jrow[$i['job_id']], (int)$i['id']);
                $lineOpen = !$L['complete']; if ($lineOpen) $g['open']++;
                $g['pending_qty'] += $L['order'] > 0 ? ($lineOpen ? $L['pending'] : 0)
                    : array_sum(array_map(fn($x) => in_array($x['status'], $done, true) ? 0 : (int)$x['ready_qty'], array_filter($it, fn($x) => (int)$x['id'] === (int)$i['id'] || (int)$x['parent_id'] === (int)$i['id'])));
            }
            if (in_array($i['status'], $done, true) && $i['insp_date'] === today()) $g['today']++;
            unset($g);
        }
        foreach ($groups as &$g) { $g['onsite'] = $ck && (int)$ck['vendor_id'] === $g['vendor_id'] ? substr($ck['at'], 11, 5) : null; }
        unset($g);
        $groups = array_values($groups);
        usort($groups, fn($a, $b) => [$b['onsite'] ? 1 : 0, $b['ret'], $a['next_date']] <=> [$a['onsite'] ? 1 : 0, $a['ret'], $b['next_date']]);
    }
    // always-on field attendance: today's sessions + every registered vendor for the check-in picker
    $visits = all("SELECT c.id, c.at, c.out_at, c.purpose, c.verified, c.address, COALESCE(v.name, c.place) place FROM checkins c LEFT JOIN vendors v ON v.id=c.vendor_id WHERE c.user_id=? AND c.at>=? ORDER BY c.at", [$me['id'], today() . ' 00:00:00']);
    $mine = array_values(array_unique(array_map(fn($g) => $g['vendor_id'], $groups)));
    $vlist = all("SELECT id, name, location FROM vendors WHERE status='ACTIVE' ORDER BY name");
    usort($vlist, fn($a, $b) => [in_array((int)$b['id'], $mine, true) ? 1 : 0, $a['name']] <=> [in_array((int)$a['id'], $mine, true) ? 1 : 0, $b['name']]);
    foreach ($vlist as &$vv) $vv['mine'] = in_array((int)$vv['id'], $mine, true); unset($vv);
    return ['jobs' => $jobs, 'groups' => $groups, 'skus' => $skus, 'can_new' => flag('inspector_new_job'), 'checkin' => $ck, 'visits' => $visits, 'vendors' => $vlist, 'day' => att_day_calc($visits), 'geo_required' => flag('geo_checkin_required'), 'today' => count(array_filter($jobs, fn($j) => $j['scheduled_date'] === today())),
        'pending' => (int)val("SELECT COUNT(*) FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND i.status IN ('PENDING','IN_PROGRESS','HOLD','RETURNED','COMPLETED') AND j.status NOT IN ('CANCELLED','CLOSED')", [$me['id'], $me['id']]),
        'completed' => (int)val("SELECT COUNT(*) FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND i.status IN ('SUBMITTED','UNDER_REVIEW','APPROVED')", [$me['id'], $me['id']])];
});
/** Level 2 of the vendor folder: every design of my open jobs at this vendor + client (+ location). */
api('GET', 'app/vendor', ['inspector'], function () {
    $me = user(); $vid = (int)in_('v'); $cid = (int)in_('c');
    $jobs = all("SELECT j.*, c.code client_code, v.name vendor_name, v.address vendor_address FROM qc_jobs j JOIN clients c ON c.id=j.client_id JOIN vendors v ON v.id=j.vendor_id
        WHERE (j.inspector_id=? OR j.inspector2_id=?) AND j.vendor_id=? AND j.client_id=? AND j.status IN ('ASSIGNED','IN_PROGRESS','SUBMITTED','UNDER_REVIEW','RETURNED','PARTIAL') ORDER BY j.scheduled_date, j.id", [$me['id'], $me['id'], $vid, $cid]);
    if (!$jobs) fail('No open jobs for this vendor', 404);
    $byId = []; foreach ($jobs as $j) $byId[$j['id']] = $j;
    $ids = implode(',', array_keys($byId));
    $items = all('SELECT ' . img_item_sql() . " img, i.id, i.job_id, i.sku, i.product, i.ready_qty, i.insp_qty, i.order_qty, i.status, i.parent_id, i.lot_seq, i.instructions FROM qc_items i WHERE i.job_id IN ($ids) ORDER BY i.job_id, COALESCE(i.parent_id, i.id), COALESCE(i.lot_seq, 1), i.id");
    $lots = []; foreach ($items as $i) $lots[$i['parent_id'] ?: $i['id']][] = $i;
    $rows = [];
    foreach ($lots as $root => $ls) {
        $r = $ls[0]; $last = end($ls); $j = $byId[$r['job_id']]; $L = line_stats($j, (int)$root);
        $rows[] = ['id' => (int)$last['id'], 'root' => (int)$root, 'job_id' => (int)$j['id'], 'job_no' => $j['job_no'], 'po_no' => $j['po_no'], 'job_status' => $j['status'], 'sku' => $r['sku'], 'product' => $r['product'], 'img' => $r['img'],
            'status' => $last['status'], 'lot' => (int)($last['lot_seq'] ?: 1), 'order' => $L['order'] ?: (int)$r['order_qty'], 'ready' => (int)$last['ready_qty'], 'accepted' => $L['accepted'], 'pending' => $L['order'] ? $L['pending'] : (in_array($last['status'], ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'], true) ? 0 : (int)$last['ready_qty']),
            'lots' => $L['lots'], 'can_add_lot' => $L['can_add_lot'], 'instructions' => $r['instructions']];
    }
    $f = $jobs[0]; $ck = open_checkin((int)$me['id']); $vg = one('SELECT geo_lat, geo_lng, geo_radius FROM vendors WHERE id=?', [$vid]);
    $mans = []; $acked = true;
    foreach ($jobs as $j) { $jm = job_manuals($j); foreach ($jm as $m) $mans[$m['id']] = $m; if (!manual_acked((int)$j['id'], (int)$me['id'], $jm)) $acked = false; }
    $open = array_values(array_filter($jobs, fn($j) => in_array($j['status'], ['ASSIGNED', 'IN_PROGRESS', 'PARTIAL', 'RETURNED'], true)));
    return ['vendor' => ['id' => $vid, 'name' => $f['vendor_name'], 'client_code' => $f['client_code'], 'location' => $f['location'], 'address' => $f['vendor_address']],
        'job' => $open[0] ?? $f, 'jobs' => array_map(fn($j) => ['id' => (int)$j['id'], 'job_no' => $j['job_no'], 'po_no' => $j['po_no'], 'status' => $j['status']], $jobs), 'rows' => $rows,
        'po_docs' => (function () use ($jobs, $cid, $vid) { $o = []; foreach (array_unique(array_column($jobs, 'po_no')) as $po) if ($d = po_docs($cid, $vid, (string)$po)) $o[$po] = $d; return $o ?: new stdClass(); })(),
        'manuals' => array_values($mans), 'acked' => $acked, 'checkin' => $ck && (int)$ck['vendor_id'] === $vid ? $ck : null, 'checkin_other' => $ck && (int)$ck['vendor_id'] !== $vid ? $ck['vendor_name'] : null,
        'geo' => ['pin' => $vg && $vg['geo_lat'] !== null && $vg['geo_lat'] !== '', 'radius' => (int)($vg['geo_radius'] ?? 0 ?: setting('geo_radius', '250')), 'required' => flag('geo_checkin_required')],
        'can_lot' => true];
});
api('GET', 'app/job', ['inspector'], function () {
    $job = job_load((int)in_('id')); if (!$job || !my_job($job)) fail('Job not found', 404);
    $job['scope_label'] = scope_label($job);
    $lines = []; foreach (all('SELECT id FROM qc_items WHERE job_id=? AND parent_id IS NULL', [$job['id']]) as $x) { $L = line_stats($job, (int)$x['id']); unset($L['log']); $lines[$x['id']] = $L; }
    $ck = open_checkin((int)user()['id']); $vg = one('SELECT geo_lat, geo_lng, geo_radius FROM vendors WHERE id=?', [$job['vendor_id']]);
    $mans = job_manuals($job);
    return ['job' => $job, 'manuals' => $mans, 'acked' => manual_acked((int)$job['id'], (int)user()['id'], $mans), 'lines' => $lines, 'checkin' => $ck && (int)$ck['vendor_id'] === (int)$job['vendor_id'] ? $ck : null, 'checkin_other' => $ck && (int)$ck['vendor_id'] !== (int)$job['vendor_id'] ? $ck['vendor_name'] : null,
        'geo' => ['pin' => $vg && $vg['geo_lat'] !== null && $vg['geo_lat'] !== '', 'radius' => (int)($vg['geo_radius'] ?? 0 ?: setting('geo_radius', '250')), 'required' => flag('geo_checkin_required'), 'today' => $job['scheduled_date'] === today() || $job['status'] !== 'ASSIGNED'], 'can_lot' => !in_array($job['status'], ['CLOSED', 'CANCELLED', 'EMAILED'], true),
        'items' => all('SELECT ' . img_item_sql() . ' img, i.id, i.sku, i.product, i.ready_qty, i.insp_qty, i.order_qty, i.status, i.instructions, i.parent_id, i.lot_seq FROM qc_items i WHERE i.job_id=? ORDER BY COALESCE(i.parent_id, i.id), COALESCE(i.lot_seq, 1), i.id', [$job['id']]),
        'attachments' => array_map(fn($a) => $a + ['url' => url('file', ['p' => $a['path']])], all('SELECT * FROM attachments WHERE job_id=?', [$job['id']])),
        'can_add' => flag('inspector_new_job') && in_array($job['status'], ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'RETURNED'], true)];
});
api('GET', 'app/inspect', ['inspector', 'super_admin'], function () {
    $it = one('SELECT * FROM qc_items WHERE id=?', [(int)in_('item')]); $job = $it ? job_load((int)$it['job_id']) : null;
    $admin = is_role('super_admin');
    if (!$job || (!$admin && !my_job($job))) fail('SKU not found in your jobs', 404);
    $job = item_job($job, $it); $job['scope_label'] = scope_label($job);
    $editable = item_editable($it, $job);
    $cpm = all("SELECT * FROM checkpoints WHERE (client_id IS NULL OR client_id=?) AND (category IS NULL OR category=? OR category='') ORDER BY sort, id", [$job['client_id'], $it['product']]);
    $remarks = []; foreach ($cpm as $c) $remarks[$c['name']] = ['PASS' => $c['pass_remark'], 'FAIL' => $c['fail_remark'], 'NA' => $c['na_remark']];
    $checks = jdec($it['checks_json']); if (!$checks) foreach ($cpm as $c) $checks[] = ['name' => $c['name'], 'result' => '', 'remark' => ''];
    $tests = jdec($it['tests_json']); if (!$tests) foreach (all('SELECT name, method FROM onsite_tests ORDER BY sort, id') as $t) $tests[] = ['name' => $t['name'], 'qty' => 2, 'result' => '', 'remark' => (string)$t['method']];
    $meas = jdec($it['meas_json']);
    if (!$meas) { $n = fn($s) => preg_replace('/[^0-9.]/', '', explode('+', (string)$s)[0]) ?: '';
        $meas = [['param' => 'Weight', 'spec' => $n($it['target_weight']), 'tol' => '0.05', 'unit' => 'g', 'qty' => 2, 'actual' => '', 'result' => ''],
            ['param' => 'Length', 'spec' => $n($it['length']), 'tol' => '0.2', 'unit' => str_contains((string)$it['length'], 'mm') ? 'mm' : 'in', 'qty' => 2, 'actual' => '', 'result' => ''],
            ['param' => 'Width', 'spec' => $n($it['width']), 'tol' => '0.2', 'unit' => 'mm', 'qty' => 2, 'actual' => '', 'result' => ''],
            ['param' => 'Thickness', 'spec' => $n($it['thickness']), 'tol' => '0.1', 'unit' => 'mm', 'qty' => 2, 'actual' => '', 'result' => '']]; }
    $dm = []; foreach (all('SELECT d.name, d.severity, c.name cat FROM defect_master d JOIN defect_categories c ON c.id=d.category_id ORDER BY c.sort, d.name') as $d) $dm[$d['cat']][] = ['n' => $d['name'], 's' => $d['severity']];
    $it['img'] = item_img((int)$it['id']);
    $line = line_stats(job_load((int)$it['job_id']), line_root_id($it));
    $ck = $admin ? null : open_checkin((int)user()['id']);
    $needCk = !$admin && flag('geo_checkin_required') && in_array($it['status'], ['PENDING', 'IN_PROGRESS'], true) && (!$ck || (int)$ck['vendor_id'] !== (int)$job['vendor_id']);
    return ['item' => $it, 'line' => $line, 'need_checkin' => $needCk, 'job' => $job, 'editable' => $editable, 'checks' => $checks, 'tests' => $tests, 'meas' => $meas, 'remarks' => $remarks,
        'defects' => all('SELECT category, type, severity, qty, remark FROM item_defects WHERE item_id=?', [$it['id']]),
        'photos' => array_map(fn($p) => ['id' => (int)$p['id'], 'kind' => $p['kind'], 'remark' => $p['remark'], 'url' => url('file', ['p' => $p['path']])], all("SELECT * FROM item_photos WHERE kind<>'ref' AND item_id=? ORDER BY id", [$it['id']])),
        'dm' => $dm, 'plan' => jdec($it['plan_json']), 'steps' => array_values(STEPS), 'threshold' => client_threshold((int)$job['client_id']), 'po_docs' => po_docs((int)$job['client_id'], (int)$job['vendor_id'], (string)$job['po_no']), 'express_allowed' => (bool)(int)val('SELECT express_qc FROM clients WHERE id=?', [$job['client_id']]),
        'aql' => $job['scope'] === 'BULK' && $job['bulk_mode'] === 'AQL', 'locked_qty' => flag('lock_inspected_quantity') && $job['scope'] !== 'SAMPLE' && !$admin, 'short_ok' => $job['scope'] === 'BULK' && !in_array($job['bulk_mode'], ['AQL', 'DEFINED'], true),
        'need_photo' => flag('require_defect_photo'), 'gps' => flag('gps_on_inspection_start'),
        'attachments' => array_map(fn($a) => $a + ['url' => url('file', ['p' => $a['path']])], all('SELECT * FROM attachments WHERE job_id=? AND (item_id IS NULL OR item_id=?)', [$job['id'], $it['id']])),
        'siblings' => all('SELECT ' . img_item_sql() . ' img, i.id, i.sku, i.status FROM qc_items i WHERE i.job_id=? ORDER BY i.id', [$job['id']]),
        'admin' => $admin, 'can_info' => $admin || ($editable && $job['source'] === 'Inspector on-site'), 'after_submit' => in_array($it['status'], ['SUBMITTED', 'UNDER_REVIEW'], true),
        'approved' => $it['status'] === 'APPROVED', 'insp_types' => ['REGULAR', 'RE-INSPECTION', 'INLINE', 'PRE-PRODUCTION', 'FINAL / PRE-SHIPMENT', 'SPECIAL']];
});
api('GET', 'app/history', ['inspector'], function () {
    $me = user(); $f = (string)in_('f', 'ALL'); $map = ['SUBMITTED' => ['SUBMITTED', 'UNDER_REVIEW'], 'RETURNED' => ['RETURNED'], 'APPROVED' => ['APPROVED']];
    $sql = "SELECT " . img_item_sql() . " img, i.id, i.sku, i.status, i.report_no, i.approved_at, i.submitted_at, j.job_no, v.name vendor_name, c.code client_code FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id JOIN vendors v ON v.id=j.vendor_id JOIN clients c ON c.id=j.client_id
        WHERE (j.inspector_id=? OR j.inspector2_id=?) AND i.status IN ('SUBMITTED','UNDER_REVIEW','RETURNED','APPROVED')";
    if (isset($map[$f])) $sql .= " AND i.status IN ('" . implode("','", $map[$f]) . "')";
    return ['rows' => all($sql . ' ORDER BY COALESCE(i.approved_at, i.submitted_at) DESC LIMIT 2000', [$me['id'], $me['id']])];
});

api('POST', 'app/inspect', ['inspector', 'super_admin'], function () {
$in = inp();
$act = (string)($in['action'] ?? '');
$it = one('SELECT * FROM qc_items WHERE id=?', [(int)($in['item_id'] ?? 0)]);
if (!$it) fail('Item not found', 404);
$job = item_job(job_load((int)$it['job_id']), $it);
$me = user(); $admin = is_role('super_admin');
if (!$admin && !my_job($job)) fail('Not your job', 403);
if (!$admin && !in_array($job['status'], ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'RETURNED'], true)) fail('Job is not open for inspection (' . $job['status'] . ')', 409);
$editable = item_editable($it, $job);
$after = in_array($it['status'], ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'], true);

switch ($act) {
case 'express':   // Express / fast-track QC: quantity → straight to photos; steps 3–6 marked skipped
    if (!$editable) json_out(['error' => 'Read-only'], 409);
    $on = !empty($in['on']);
    if ($on && !(int)val('SELECT express_qc FROM clients WHERE id=?', [$job['client_id']])) json_out(['error' => 'Express QC is not switched on for this client.'], 403);
    $up = ['express' => $on ? 1 : 0, 'updated_at' => now()];
    if ($on) {
        // Express: every blank checkpoint / test is filled OK (PASS) in the inspector's name — the inspector confirms this on the switch and can change any point
        $mark = fn($rows) => json_encode(array_values(array_map(fn($c) => ($c['result'] ?? '') === '' ? ['result' => 'PASS'] + $c : $c, $rows)));
        $clean = fn($rows, $q) => array_values(array_map(fn($c) => ['name' => (string)($c['name'] ?? '')] + ($q ? ['qty' => (string)($c['qty'] ?? '')] : []) + ['result' => in_array($c['result'] ?? '', ['PASS', 'FAIL', 'NA'], true) ? $c['result'] : '', 'remark' => (string)($c['remark'] ?? '')], array_filter((array)$rows, 'is_array')));
        $up['checks_json'] = $mark($clean($in['checks'] ?? [], false) ?: jdec($it['checks_json']));
        $up['tests_json'] = $mark($clean($in['tests'] ?? [], true) ?: jdec($it['tests_json']));
        $up['step'] = 7;
    }
    update('qc_items', $up, 'id=?', [$it['id']]);
    audit('item', (int)$it['id'], $on ? 'EXPRESS_ON' : 'EXPRESS_OFF', 'steps', null, $on ? 'Steps 3–6 skipped (Express QC)' : 'Full 8-step flow');
    json_out(['ok' => true]);

case 'start':
    if (!$editable) json_out(['error' => 'Read-only'], 409);
    if (!$admin && flag('geo_checkin_required') && !$it['started_at'] && (!($ck = open_checkin((int)$me['id'])) || (int)$ck['vendor_id'] !== (int)$job['vendor_id']))
        json_out(['error' => 'Please CHECK-IN at the vendor factory first (Job screen → 📍 CHECK-IN AT VENDOR).'], 409);
    if (!$admin && !$it['started_at'] && !manual_acked((int)$job['id'], (int)$me['id'], job_manuals($job)))
        json_out(['error' => 'Please read the client QC manual / special instructions and tick “I have read” on the job screen first.'], 409);
    $d = ['updated_at' => now()];
    if (!$it['started_at']) $d['started_at'] = now();
    if ($it['status'] === 'PENDING') $d['status'] = 'IN_PROGRESS';
    if (!empty($in['gps'])) $d['gps'] = mb_substr((string)$in['gps'], 0, 120);
    if (!$it['insp_date']) $d['insp_date'] = today();
    update('qc_items', $d, 'id=?', [$it['id']]);
    if (in_array($job['status'], ['ASSIGNED'], true)) { q("UPDATE qc_jobs SET status='IN_PROGRESS', started_at=? WHERE id=?", [now(), $job['id']]); audit('job', (int)$job['id'], 'STATUS', 'status', 'ASSIGNED', 'IN_PROGRESS'); }
    json_out(['ok' => true]);

case 'save':
    if (!$editable) json_out(['error' => 'This SKU is locked (' . $it['status'] . ')'], 409);
    $s = (int)($in['step'] ?? 0); $D = (array)($in['data'] ?? []);
    $up = ['updated_at' => now(), 'step' => max((int)$it['step'], $s)];
    if ($it['status'] === 'PENDING') $up['status'] = 'IN_PROGRESS';
    if ($after) audit('item', (int)$it['id'], $admin ? 'ADMIN_EDIT' : 'EDIT_AFTER_SUBMIT', 'step', null, STEPS[$s] ?? (string)$s, (int)$it['rev']);
    if ($s === 1) { $up['reinspection'] = !empty($D['reinspection']) ? 1 : 0; if (isset($D['insp_type'])) $up['insp_type'] = mb_substr((string)$D['insp_type'], 0, 30); if (!empty($D['insp_date'])) $up['insp_date'] = $D['insp_date']; if (!empty($D['gps'])) $up['gps'] = mb_substr((string)$D['gps'], 0, 120);
        foreach (['lot_no', 'xrf_machine', 'master_sample'] as $k) if (isset($D[$k])) $up[$k] = mb_substr(trim((string)$D[$k]), 0, 120); }
    if ($s === 2) {
        $insp = (int)($D['inspected_qty'] ?? 0); $acc = (int)($D['accepted_qty'] ?? 0); $rej = (int)($D['rejected_qty'] ?? 0);
        $locked = flag('lock_inspected_quantity') && $job['scope'] !== 'SAMPLE';
        // 100% inspection: the inspector may check FEWER pieces than presented today (short count) — the rest stays pending for the next lot; never more
        $is100 = $job['scope'] === 'BULK' && !in_array($job['bulk_mode'], ['AQL', 'DEFINED'], true);
        if ($locked && !$admin && !($is100 && $insp > 0 && $insp < (int)$it['insp_qty'])) $insp = (int)$it['insp_qty'];
        if ($is100 && $insp > 0 && $insp < (int)$it['insp_qty'] && $insp !== (int)$it['inspected_qty']) audit('item', (int)$it['id'], 'SHORT_COUNT', 'Inspected qty', (string)$it['insp_qty'], "$insp of {$it['insp_qty']} checked — balance pending", (int)$it['rev']);
        if ($insp <= 0) json_out(['error' => 'Inspection quantity must be more than 0'], 422);
        if ($insp !== (int)$it['inspected_qty'] && $insp !== (int)$it['insp_qty']) audit('item', (int)$it['id'], 'UPDATE', 'Inspected qty', $it['inspected_qty'] ?: $it['insp_qty'], $insp, (int)$it['rev']);
        if ($insp > (int)$it['ready_qty'] && !$job['allow_excess']) json_out(['error' => 'Inspection qty cannot exceed Ready qty'], 422);
        if (setting('block_qty_mismatch', '1') === '1' && $acc + $rej !== $insp) json_out(['error' => "Accepted + Rejected (" . ($acc + $rej) . ") ≠ Inspected ($insp). Please check before proceeding."], 422);
        $up += ['inspected_qty' => $insp, 'accepted_qty' => $acc, 'rejected_qty' => $rej];
    }
    if ($s === 3) $up['checks_json'] = json_encode(array_values(array_map(fn($c) => ['name' => (string)$c['name'], 'result' => in_array($c['result'] ?? '', ['PASS', 'FAIL', 'NA'], true) ? $c['result'] : '', 'remark' => (string)($c['remark'] ?? '')], (array)($D['checks'] ?? []))));
    if ($s === 4) {
        $m = [];
        foreach ((array)($D['meas'] ?? []) as $x) {
            if (trim((string)($x['param'] ?? '')) === '') continue;
            $spec = (float)preg_replace('/[^0-9.\-]/', '', (string)$x['spec']); $tol = abs((float)preg_replace('/[^0-9.]/', '', (string)$x['tol'])); $act2 = trim((string)$x['actual']);
            $res = $act2 === '' ? '' : (abs((float)$act2 - $spec) <= $tol + 1e-9 ? 'PASS' : 'FAIL');
            $m[] = ['param' => (string)$x['param'], 'spec' => (string)$x['spec'], 'tol' => (string)$x['tol'], 'unit' => (string)($x['unit'] ?? ''), 'qty' => (string)($x['qty'] ?? 2), 'actual' => $act2, 'result' => $res];
        }
        $up['meas_json'] = json_encode($m);
    }
    if ($s === 5) $up['tests_json'] = json_encode(array_values(array_map(fn($c) => ['name' => (string)$c['name'], 'qty' => (string)($c['qty'] ?? ''), 'result' => in_array($c['result'] ?? '', ['PASS', 'FAIL', 'NA'], true) ? $c['result'] : '', 'remark' => (string)($c['remark'] ?? '')], (array)($D['tests'] ?? []))));
    if ($s === 6) {
        q('DELETE FROM item_defects WHERE item_id=?', [$it['id']]);
        foreach ((array)($D['defects'] ?? []) as $d) if ((int)($d['qty'] ?? 0) > 0 && trim((string)($d['type'] ?? '')) !== '')
            insert('item_defects', ['item_id' => $it['id'], 'category' => (string)$d['category'], 'type' => (string)$d['type'],
                'severity' => in_array($d['severity'] ?? '', ['CRITICAL', 'MAJOR', 'MINOR'], true) ? $d['severity'] : 'MAJOR', 'qty' => (int)$d['qty'], 'remark' => (string)($d['remark'] ?? '')]);
    }
    if ($s === 8) { $up['inspector_result'] = in_array($D['result'] ?? '', ['PASS', 'FAIL', 'PENDING', 'CONDITIONAL'], true) ? $D['result'] : null; $up['remark'] = (string)($D['remark'] ?? ''); $up['action_required'] = (string)($D['action_required'] ?? '');
        foreach (['factory_coop', 'factory_line', 'factory_ready'] as $k) $up[$k] = in_array($D[$k] ?? '', ['GOOD', 'AVERAGE', 'POOR'], true) ? $D[$k] : null;
        $up['spec_check'] = in_array($D['spec_check'] ?? '', ['OK', 'NOT OK', 'NA'], true) ? $D['spec_check'] : null; $up['spec_remark'] = (string)($D['spec_remark'] ?? '');
        $up['factory_rep'] = mb_substr(trim((string)($D['factory_rep'] ?? '')), 0, 200); }
    update('qc_items', $up, 'id=?', [$it['id']]);
    $fresh = one('SELECT * FROM qc_items WHERE id=?', [$it['id']]);
    $sys = system_result($job + ['client_fail_threshold' => client_threshold((int)$job['client_id'])], $fresh, all('SELECT * FROM item_defects WHERE item_id=?', [$it['id']]), jdec($fresh['checks_json']), jdec($fresh['meas_json']), jdec($fresh['tests_json']));
    q('UPDATE qc_items SET system_result=? WHERE id=?', [$sys, $it['id']]);
    json_out(['ok' => true, 'system_result' => $sys, 'saved_at' => date('h:i A'), 'regen' => $admin && (int)$it['locked'] === 1]);

case 'item_info':
    $canInfo = $admin || ($editable && $job['source'] === 'Inspector on-site');
    if (!$canInfo) json_out(['error' => 'Only Super Admin can change product details'], 403);
    $D = (array)($in['data'] ?? []); $up = [];
    foreach (ITEM_INFO_FIELDS as $k) if (array_key_exists($k, $D) && (string)$D[$k] !== (string)$it[$k]) $up[$k] = $k === 'sku' ? strtoupper(trim((string)$D[$k])) : (string)$D[$k];
    if (isset($up['sku']) && $up['sku'] === '') json_out(['error' => 'SKU cannot be empty'], 422);
    foreach (['order_qty', 'ready_qty'] as $k) if (isset($D[$k]) && (int)$D[$k] !== (int)$it[$k]) $up[$k] = max(0, (int)$D[$k]);
    if (isset($up['ready_qty']) && $job['scope'] !== 'SAMPLE') { $plan = item_plan($job, (int)$up['ready_qty']); $up['insp_qty'] = $plan['insp_qty']; $up['plan_json'] = json_encode($plan['plan']); }
    foreach ($up as $k => $v) audit('item', (int)$it['id'], $admin ? 'ADMIN_EDIT' : 'UPDATE', $k, $it[$k], $v, (int)$it['rev']);
    if ($up) update('qc_items', $up + ['updated_at' => now()], 'id=?', [$it['id']]);
    $jup = [];
    foreach (['po_no', 'qc_type', 'location'] as $k) if ($admin && isset($D['job_' . $k]) && trim((string)$D['job_' . $k]) !== '' && (string)$D['job_' . $k] !== (string)$job[$k]) $jup[$k] = trim((string)$D['job_' . $k]);
    foreach ($jup as $k => $v) audit('job', (int)$job['id'], 'ADMIN_EDIT', $k, $job[$k], $v);
    if ($jup) update('qc_jobs', $jup, 'id=?', [$job['id']]);
    json_out(['ok' => true, 'changed' => count($up) + count($jup), 'regen' => $admin && (int)$it['locked'] === 1]);

case 'regen':
    if (!$admin) json_out(['error' => 'Only Super Admin'], 403);
    if (!(int)$it['locked']) json_out(['error' => 'Report not approved yet — nothing to regenerate'], 409);
    require_once ROOT . '/app/workflow.php'; require_once ROOT . '/app/pdf.php'; require_once ROOT . '/app/mailer.php';
    $reason = trim((string)($in['reason'] ?? '')) ?: 'Corrected by Super Admin';
    if (in_array($in['final'] ?? '', ['PASS', 'FAIL', 'CONDITIONAL'], true) && $in['final'] !== $it['final_result']) { audit('item', (int)$it['id'], 'REVISION', 'Final Result', $it['final_result'], $in['final'], (int)$it['rev'] + 1); q('UPDATE qc_items SET final_result=? WHERE id=?', [$in['final'], $it['id']]); }
    $rev = (int)$it['rev'] + 1;
    update('qc_items', ['rev' => $rev, 'updated_at' => now()], 'id=?', [$it['id']]);
    audit('item', (int)$it['id'], 'UNLOCK', 'Reason', null, $reason, $rev);
    [, , $file] = item_pdf((int)$it['id'], true);
    if (!empty($in['email'])) email_report($job, one('SELECT * FROM qc_items WHERE id=?', [$it['id']]), $file, 'REVISED QC Report ' . sprintf('REV %02d', $rev) . " | {$it['report_no']}",
        "Dear Sir/Madam,\n\nThe QC report {$it['report_no']} has been revised (Revision " . sprintf('%02d', $rev) . ").\nReason: $reason\n\nPlease refer to the attached revised report.");
    if ($job['po_pdf'] ?? null) job_pdf((int)$job['id'], true);
    json_out(['ok' => true, 'message' => 'Revision ' . sprintf('%02d', $rev) . ' saved — new PDF generated' . (!empty($in['email']) ? ' and re-sent.' : '.') . ' Old PDF kept.']);

case 'photo':
    if (!$editable) json_out(['error' => 'Read-only'], 409);
    $data = (string)($in['data'] ?? '');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $data, $m)) json_out(['error' => 'Bad image'], 422);
    $bin = base64_decode(substr($data, strpos($data, ',') + 1));
    if (!$bin || strlen($bin) > 8 * 1024 * 1024) json_out(['error' => 'Image too large'], 422);
    $dir = UPLOAD_DIR . '/photos/' . date('Ym'); if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = 'photos/' . date('Ym') . '/' . $it['id'] . '_' . bin2hex(random_bytes(5)) . '.' . ($m[1] === 'jpeg' ? 'jpg' : $m[1]);
    file_put_contents(UPLOAD_DIR . '/' . $name, $bin);
    $pid = insert('item_photos', ['item_id' => $it['id'], 'kind' => in_array($in['kind'] ?? '', ['defect', 'product', 'xrf', 'weight', 'dimension', 'packaging', 'spec', 'other'], true) ? $in['kind'] : 'other',
        'path' => $name, 'remark' => mb_substr((string)($in['remark'] ?? ''), 0, 200), 'created_at' => now()]);
    json_out(['ok' => true, 'id' => $pid, 'url' => url('file', ['p' => $name])]);

case 'photo_delete':
    if (!$editable) json_out(['error' => 'Read-only'], 409);
    $ph = one('SELECT * FROM item_photos WHERE id=? AND item_id=?', [(int)($in['photo_id'] ?? 0), $it['id']]);
    if ($ph && $ph['kind'] === 'ref') json_out(['error' => 'The reference / master product image is read-only for inspection. Back Office, QC Manager or Super Admin can change it via Edit design.'], 403);
    if ($ph) { if (!(int)val('SELECT COUNT(*) FROM item_photos WHERE path=? AND id<>?', [$ph['path'], $ph['id']])) @unlink(UPLOAD_DIR . '/' . $ph['path']); q('DELETE FROM item_photos WHERE id=?', [$ph['id']]); }
    json_out(['ok' => true]);

case 'hold':
    if (!$editable) json_out(['error' => 'Read-only'], 409);
    $for = ($in['hold_for'] ?? '') === 'vendor' ? 'vendor' : 'client';
    $reason = trim((string)($in['reason'] ?? ''));
    if ($reason === '') json_out(['error' => 'Please write what needs approval'], 422);
    update('qc_items', ['status' => 'HOLD', 'hold_for' => $for, 'hold_reason' => $reason, 'hold_status' => 'PENDING', 'hold_response' => null,
        'hold_by' => $me['emp_code'] . ' · ' . $me['name'], 'hold_at' => now(), 'hold_resp_at' => null], 'id=?', [$it['id']]);
    audit('item', (int)$it['id'], 'HOLD_FOR_APPROVAL', 'hold_for', null, "$for: $reason");
    $msg = "SKU {$it['sku']} on HOLD for your approval · PO {$job['po_no']} — $reason";
    if ($for === 'client') notify_role('client', $msg, 'approvals', ['client_id' => $job['client_id']]); else notify_role('vendor', $msg, 'approvals', ['vendor_id' => $job['vendor_id']]);
    notify_managers($job, "Inspector put {$it['sku']} on hold for $for approval", 'request/' . $job['id']);
    json_out(['ok' => true]);

case 'submit':
    if (!$editable || $it['status'] === 'APPROVED') json_out(['error' => $it['status'] === 'APPROVED' ? 'Report already approved — use Regenerate PDF' : 'Already submitted'], 409);
    $f = one('SELECT * FROM qc_items WHERE id=?', [$it['id']]);
    $def = all('SELECT * FROM item_defects WHERE item_id=?', [$it['id']]);
    $miss = [];
    if ((int)$f['inspected_qty'] <= 0) $miss[] = 'Quantity';
    if ((int)$f['accepted_qty'] + (int)$f['rejected_qty'] !== (int)$f['inspected_qty']) $miss[] = 'Quantity balance (Accepted + Rejected ≠ Inspected)';
    $xp = (int)($f['express'] ?? 0) === 1;
    if (!$xp) {
        foreach (jdec($f['checks_json']) as $c) if (($c['result'] ?? '') === '') { $miss[] = 'Quality checks'; break; }
        if (!jdec($f['checks_json'])) $miss[] = 'Quality checks';
        if (!jdec($f['tests_json'])) $miss[] = 'On-site tests';
    }
    $dq = array_sum(array_column($def, 'qty'));
    if (!$xp && (int)$f['rejected_qty'] > 0 && !$def) $miss[] = 'Defect details (rejected qty > 0)';
    if (flag('require_defect_photo') && ($xp ? (int)$f['rejected_qty'] : $dq) > 0 && !val("SELECT COUNT(*) FROM item_photos WHERE item_id=? AND kind='defect'", [$it['id']])) $miss[] = 'At least 1 defect photo';
    if ($xp && !$f['inspector_result']) { q('UPDATE qc_items SET inspector_result=system_result WHERE id=?', [$it['id']]); $f['inspector_result'] = $f['system_result'] ?: 'PASS'; }
    if (!$f['inspector_result']) $miss[] = 'Final result';
    if ($miss) json_out(['error' => 'Cannot submit — complete: ' . implode(', ', array_unique($miss))], 422);
    $wasReturned = in_array($f['status'], ['RETURNED', 'SUBMITTED', 'UNDER_REVIEW'], true);
    // short count on 100% inspection (e.g. 20 of 100 presented): this lot becomes the 20 checked, the 80 balance is saved at once as the next lot
    // so the design stays on the inspector's list with its balance — the job card is never closed by a part entry
    $short = 0;
    if (!$wasReturned && $job['scope'] === 'BULK' && !in_array($job['bulk_mode'], ['AQL', 'DEFINED'], true) && (int)$f['inspected_qty'] > 0 && (int)$f['inspected_qty'] < (int)$f['ready_qty']) {
        $short = (int)$f['ready_qty'] - (int)$f['inspected_qty'];
        update('qc_items', ['ready_qty' => (int)$f['inspected_qty'], 'insp_qty' => (int)$f['inspected_qty']], 'id=?', [$it['id']]);
        audit('item', (int)$it['id'], 'SHORT_COUNT', 'Ready qty', (string)$f['ready_qty'], "{$f['inspected_qty']} checked · balance $short pcs moved to next lot");
    }
    update('qc_items', ['status' => 'SUBMITTED', 'submitted_at' => now(), 'return_sections' => null, 'inspected_by' => $admin && $it['inspected_by'] ? $it['inspected_by'] : $me['id']], 'id=?', [$it['id']]);
    audit('item', (int)$it['id'], $wasReturned ? 'RESUBMITTED' : 'SUBMITTED', 'status', $f['status'], 'SUBMITTED');
    $balLot = $short ? add_lot((int)$it['id'], $short, today(), true) : null;
    refresh_job_status((int)$job['id']);
    if (!val('SELECT submitted_at FROM qc_jobs WHERE id=?', [$job['id']])) q('UPDATE qc_jobs SET submitted_at=? WHERE id=?', [now(), $job['id']]);
    foreach (manager_ids($job) as $m) notify($m, ($wasReturned ? 'Resubmitted' : 'Submitted') . " for review · {$it['sku']} · {$job['job_no']} ({$me['emp_code']})", 'review/' . $it['id']);
    $next = val("SELECT id FROM qc_items WHERE job_id=? AND status IN ('PENDING','IN_PROGRESS','RETURNED','COMPLETED') AND id<>? AND id<>? ORDER BY id LIMIT 1", [$job['id'], $it['id'], (int)$balLot]);
    json_out(['ok' => true, 'next' => $next ? (int)$next : null, 'balance' => $short ?: null, 'balance_lot' => $balLot]);
}
fail('Unknown action', 400);

});

/* ----- on-site job creation by the inspector (vendor hands over files at the factory) ----- */
function save_data_image(string $data, string $sub): ?string {
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $data, $m)) return null;
    $bin = base64_decode(substr($data, strpos($data, ',') + 1));
    if (!$bin || strlen($bin) > 8 * 1024 * 1024) return null;
    $dir = UPLOAD_DIR . "/$sub/" . date('Ym'); if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = "$sub/" . date('Ym') . '/' . bin2hex(random_bytes(6)) . '.' . ($m[1] === 'jpeg' ? 'jpg' : $m[1]);
    return file_put_contents(UPLOAD_DIR . '/' . $name, $bin) ? $name : null;
}
/** Insert SKUs (with optional product photo as data URL) into a job. Returns ids. */
function add_onsite_items(array $job, array $rows): array {
    $ids = []; $seen = array_map('strtoupper', array_column(all('SELECT sku FROM qc_items WHERE job_id=?', [$job['id']]), 'sku'));
    foreach ($rows as $r) {
        $sku = strtoupper(trim((string)($r['sku'] ?? ''))); if ($sku === '') continue;
        if (in_array($sku, $seen, true)) fail("SKU $sku is already in this job.");
        $seen[] = $sku;
        $ready = max(1, (int)($r['ready_qty'] ?? 0)); $order = max($ready, (int)($r['order_qty'] ?? 0));
        $plan = item_plan($job, $ready);
        $iid = insert('qc_items', ['job_id' => $job['id'], 'sku' => $sku, 'product' => (string)($r['product'] ?? 'Jewellery'), 'metal' => (string)($r['metal'] ?? ''),
            'plating' => (string)($r['plating'] ?? ''), 'target_weight' => (string)($r['target_weight'] ?? ''), 'length' => (string)($r['length'] ?? ''), 'lock_type' => (string)($r['lock_type'] ?? ''),
            'stamping' => (string)($r['stamping'] ?? ''), 'style_ref' => (string)($r['style_ref'] ?? ''), 'stone_setting' => (string)($r['stone_setting'] ?? ''), 'instructions' => (string)($r['instructions'] ?? ''),
            'master_sample' => 'Approved Master Sample Available', 'order_qty' => $order, 'ready_qty' => $ready, 'insp_qty' => $plan['insp_qty'], 'plan_json' => json_encode($plan['plan']),
            'status' => 'PENDING', 'updated_at' => now()]);
        if (!empty($r['img']) && ($p = save_data_image((string)$r['img'], 'photos'))) insert('item_photos', ['item_id' => $iid, 'kind' => 'ref', 'path' => $p, 'remark' => 'On-site', 'created_at' => now()]);
        audit('item', $iid, 'CREATE', 'source', null, 'Inspector on-site');
        $ids[] = $iid;
    }
    if (!$ids) fail('Add at least one SKU / design no.');
    return $ids;
}
api('GET', 'app/newjob', ['inspector'], function () {
    if (!flag('inspector_new_job')) fail('Creating jobs on site is switched off. Ask Super Admin.', 403);
    return ['clients' => all("SELECT id, code, name FROM clients WHERE status='ACTIVE' ORDER BY code"),
        'vendors' => all("SELECT m.client_id, v.id, v.name, v.location FROM client_vendor m JOIN vendors v ON v.id=m.vendor_id WHERE v.status='ACTIVE' ORDER BY v.name"),
        'qc_types' => array_column(all('SELECT name FROM qc_types ORDER BY id'), 'name'), 'products' => array_column(all('SELECT name FROM product_categories ORDER BY name'), 'name')];
});
api('POST', 'app/newjob', ['inspector'], function () {
    $me = user(); $in = inp();
    if (!(int)($in['lot_of'] ?? 0) && !flag('inspector_new_job')) fail('Creating jobs on site is switched off. Ask Super Admin.', 403);
    // next QC lot / re-inspection of an existing SKU line in my job
    if ($lot = (int)($in['lot_of'] ?? 0)) {
        $r = one('SELECT * FROM qc_items WHERE id=?', [$lot]); $job = $r ? job_load((int)$r['job_id']) : null;
        if (!$job || !my_job($job)) fail('SKU not found in your jobs', 404);
        $nid = add_lot($lot, (int)($in['ready_qty'] ?? 0), today());
        notify_managers($job, "QC lot added on site by {$me['emp_code']} · {$r['sku']} · {$job['job_no']}", 'request/' . $job['id']);
        return ['ok' => true, 'job_id' => (int)$job['id'], 'first' => $nid, 'message' => 'New QC lot created — specs copied, enter today\'s quantities.'];
    }
    // add SKUs to one of my open jobs
    if ($jid = (int)($in['job_id'] ?? 0)) {
        $job = job_load($jid); if (!$job || !my_job($job)) fail('Job not found', 404);
        if (!in_array($job['status'], ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'RETURNED'], true)) fail('This job is closed for new SKUs.');
        $ids = add_onsite_items($job, (array)($in['items'] ?? []));
        if ($job['status'] !== 'ASSIGNED') refresh_job_status($jid);
        notify_managers($job, count($ids) . " SKU(s) added on site by {$me['emp_code']} · {$job['job_no']} · PO {$job['po_no']}", 'request/' . $jid);
        return ['ok' => true, 'job_id' => $jid, 'first' => $ids[0], 'message' => count($ids) . ' SKU(s) added.'];
    }
    $cid = (int)($in['client_id'] ?? 0); $vid = (int)($in['vendor_id'] ?? 0); $po = trim((string)($in['po_no'] ?? ''));
    if (!$cid || !$vid || $po === '') fail('Select client, vendor and enter PO no.');
    if (!one('SELECT 1 FROM client_vendor WHERE client_id=? AND vendor_id=?', [$cid, $vid])) fail('This vendor is not mapped to the client.');
    $sc = parse_scope((string)($in['scope'] ?? '')) ?? ['scope' => 'BULK', 'bulk_mode' => '100', 'aql_major' => 2.5, 'defined_qty' => 0, 'label' => 'Bulk 100%'];
    $loc = trim((string)($in['location'] ?? '')) ?: explode(',', (string)val('SELECT location FROM vendors WHERE id=?', [$vid]))[0];
    $job = ['req_no' => next_req_no(), 'job_no' => next_job_no(), 'source' => 'Inspector on-site', 'client_id' => $cid, 'vendor_id' => $vid, 'po_no' => $po,
        'qc_type' => (string)($in['qc_type'] ?? 'Pre-shipment'), 'location' => $loc, 'requested_date' => today(), 'scheduled_date' => today(), 'time_slot' => date('h:i A'),
        'scope' => $sc['scope'], 'bulk_mode' => $sc['bulk_mode'], 'insp_level' => 'II', 'aql_critical' => 0, 'aql_major' => $sc['aql_major'], 'aql_minor' => 4.0,
        'defined_qty' => $sc['defined_qty'], 'allow_excess' => 0, 'specs' => trim((string)($in['specs'] ?? '')) ?: 'Created on site by inspector', 'special_req' => trim((string)($in['special_req'] ?? '')),
        'status' => 'ASSIGNED', 'inspector_id' => $me['id'], 'assigned_at' => now(), 'scheduled_at' => now(), 'created_by' => $me['id'], 'created_at' => now()];
    $jid = insert('qc_jobs', $job); $job['id'] = $jid;
    audit('job', $jid, 'CREATE', 'source', null, 'Inspector on-site');
    foreach ((array)($in['files'] ?? []) as $f) if (!empty($f['data']) && ($p = save_data_image((string)$f['data'], 'attachments'))) insert('attachments', ['job_id' => $jid, 'item_id' => null, 'path' => $p, 'name' => mb_substr((string)($f['name'] ?? 'Spec photo'), 0, 120), 'created_at' => now()]);
    $ids = add_onsite_items($job, (array)($in['items'] ?? []));
    $full = job_load($jid);
    notify_managers($full, "On-site QC job {$job['job_no']} created by {$me['emp_code']} · {$full['client_code']} – {$full['vendor_name']} · PO $po", 'request/' . $jid);
    notify_role('back_office', "On-site QC job {$job['job_no']} created by {$me['emp_code']} · PO $po", 'request/' . $jid);
    return ['ok' => true, 'job_id' => $jid, 'first' => $ids[0], 'message' => "Job {$job['job_no']} created — start inspection."];
});

/* ----- geo-fenced factory check-in ----- */
/** Standalone field attendance: check-in at any registered vendor or a typed place (market, office, new supplier), independent of PO / job card. */
api('POST', 'app/visit', ['inspector'], function () {
    $me = user(); $in = inp();
    $lat = (float)($in['lat'] ?? 0); $lng = (float)($in['lng'] ?? 0); $acc = (int)($in['acc'] ?? 0);
    $addr = mb_substr(trim((string)($in['address'] ?? '')), 0, 480) ?: null;
    if (!empty($in['out'])) {
        $c = open_checkin((int)$me['id']); if (!$c) fail('You are not checked in right now.');
        $set = ['out_at' => now()];
        if ($lat || $lng) { $set += ['out_lat' => (string)$lat, 'out_lng' => (string)$lng, 'out_address' => $addr];
            $vv = $c['vendor_id'] ? one('SELECT * FROM vendors WHERE id=?', [$c['vendor_id']]) : null;
            if ($vv && $vv['geo_lat'] !== null && $vv['geo_lat'] !== '') { $dd = geo_dist($lat, $lng, (float)$vv['geo_lat'], (float)$vv['geo_lng']);
                $set += ['out_dist' => $dd, 'out_verified' => $dd <= (int)($vv['geo_radius'] ?: setting('geo_radius', '250')) + min(max($acc, 0), 100) ? 1 : 0]; } }
        update('checkins', $set, 'id=?', [$c['id']]); audit('checkin', (int)$c['id'], 'CHECK_OUT', 'place', null, $c['vendor_name']);
        $min = (int)round((time() - strtotime($c['at'])) / 60);
        return ['ok' => true, 'message' => 'Checked out from ' . $c['vendor_name'] . ' at ' . date('h:i A') . ' · session ' . intdiv($min, 60) . 'h ' . ($min % 60) . 'm.'];
    }
    if (!$lat && !$lng) fail('Location not received — allow location permission for this app and switch on GPS, then try again.');
    $vid = (int)($in['vendor_id'] ?? 0); $place = trim((string)($in['place'] ?? '')); $purpose = trim((string)($in['purpose'] ?? ''));
    if (!in_array($purpose, ['', 'QC Inspection', 'Sample / Development', 'Vendor Audit', 'Office / Meeting'], true)) $purpose = '';
    $v = $vid ? one("SELECT * FROM vendors WHERE id=? AND status='ACTIVE'", [$vid]) : null;
    if ($vid && !$v) fail('Vendor not found.');
    if (!$v && mb_strlen($place) < 2) fail('Choose a vendor or type the vendor / location name.');
    $row = ['user_id' => $me['id'], 'vendor_id' => $v ? $v['id'] : null, 'place' => $v ? null : mb_substr($place, 0, 200), 'purpose' => $purpose ?: null,
        'lat' => (string)$lat, 'lng' => (string)$lng, 'acc' => $acc, 'address' => $addr, 'at' => now(), 'verified' => 0, 'dist_m' => null];
    if ($v) {
        if ($v['geo_lat'] !== null && $v['geo_lat'] !== '') {
            $dist = geo_dist($lat, $lng, (float)$v['geo_lat'], (float)$v['geo_lng']); $radius = (int)($v['geo_radius'] ?: setting('geo_radius', '250'));
            if ($dist > $radius + min(max($acc, 0), 100)) fail('You are ' . geo_fmt($dist) . ' away from ' . $v['name'] . ' factory pin. Reach the factory to check-in there, or choose "Other / unlisted" and type where you are.');
            $row['dist_m'] = $dist; $row['verified'] = 1;
        }
        $job = one("SELECT id FROM qc_jobs WHERE vendor_id=? AND (inspector_id=? OR inspector2_id=?) AND status IN ('ASSIGNED','IN_PROGRESS','PARTIAL','RETURNED') ORDER BY scheduled_date LIMIT 1", [$v['id'], $me['id'], $me['id']]);
        if ($job) $row['job_id'] = $job['id'];
    }
    if ($c = open_checkin((int)$me['id'])) {
        if ($v && (int)$c['vendor_id'] === (int)$v['id']) return ['ok' => true, 'already' => true, 'message' => 'Already checked in at ' . $v['name'] . ' since ' . date('h:i A', strtotime($c['at'])) . '.'];
        update('checkins', ['out_at' => now()], 'id=?', [$c['id']]);   // moved on: close the previous session
    }
    $id = insert('checkins', $row);
    $name = $v ? $v['name'] : $row['place'];
    if ($v && !$row['verified']) { update('vendors', ['geo_pending_lat' => (string)$lat, 'geo_pending_lng' => (string)$lng, 'geo_pending_by' => $me['id'], 'geo_pending_at' => now()], 'id=?', [$v['id']]); }
    audit('checkin', $id, 'CHECK_IN', 'place', null, $name . ($purpose ? ' · ' . $purpose : ''));
    $t = date('h:i A');
    foreach (array_map('intval', array_column(all("SELECT id FROM users WHERE role IN ('super_admin','qc_manager') AND status='ACTIVE'"), 'id')) as $u)
        notify($u, "📍 {$me['emp_code']} checked in at $name · $t" . ($purpose ? " · $purpose" : ''), 'attendance');
    return ['ok' => true, 'id' => $id, 'message' => 'Checked in at ' . $name . ' · ' . $t . ($row['verified'] ? ' · GPS verified ✓' : ' · location saved')];
});

api('POST', 'app/checkin', ['inspector'], function () {
    $me = user(); $in = inp();
    // from the home screen: no job chosen → pick the vendor of my open jobs whose factory pin is nearest (within its radius)
    if (empty($in['job_id']) && empty($in['out']) && isset($in['lat'])) {
        $cand = all("SELECT j.id, v.id vid, v.geo_lat, v.geo_lng, v.geo_radius FROM qc_jobs j JOIN vendors v ON v.id=j.vendor_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND j.status IN ('ASSIGNED','IN_PROGRESS','PARTIAL','RETURNED') ORDER BY j.scheduled_date", [$me['id'], $me['id']]);
        $best = null; $vids = [];
        foreach ($cand as $c) { $vids[$c['vid']] = $c['id'];
            if ($c['geo_lat'] === null || $c['geo_lat'] === '') continue;
            $dd = geo_dist((float)$in['lat'], (float)$in['lng'], (float)$c['geo_lat'], (float)$c['geo_lng']);
            if ($dd <= (int)($c['geo_radius'] ?: setting('geo_radius', '250')) + 100 && (!$best || $dd < $best[1])) $best = [$c['id'], $dd]; }
        if ($best) $in['job_id'] = $best[0];
        elseif (count($vids) === 1) $in['job_id'] = reset($vids);
        else fail('You are not at any of your assigned factories — choose the vendor from the list and try again.');
    }
    if (!empty($in['out']) && empty($in['job_id']) && ($c0 = open_checkin((int)$me['id']))) $in['job_id'] = $c0['job_id'];
    $job = job_load((int)($in['job_id'] ?? 0)); if (!$job || !my_job($job)) fail('Job not found in your list', 404);
    $v = one('SELECT * FROM vendors WHERE id=?', [$job['vendor_id']]);
    if (!empty($in['out'])) {
        $c = open_checkin((int)$me['id']); if (!$c) fail('You are not checked in.');
        $vv = one('SELECT * FROM vendors WHERE id=?', [$c['vendor_id']]) ?: $v;
        $set = ['out_at' => now()];
        $olat = (float)($in['lat'] ?? 0); $olng = (float)($in['lng'] ?? 0);
        if ($olat || $olng) {   // GPS at check-out, verified against the factory pin when there is one
            $set += ['out_lat' => (string)$olat, 'out_lng' => (string)$olng];
            if ($vv['geo_lat'] !== null && $vv['geo_lat'] !== '') { $dd = geo_dist($olat, $olng, (float)$vv['geo_lat'], (float)$vv['geo_lng']);
                $set += ['out_dist' => $dd, 'out_verified' => $dd <= (int)($vv['geo_radius'] ?: setting('geo_radius', '250')) + min(max((int)($in['acc'] ?? 0), 0), 100) ? 1 : 0]; }
        }
        update('checkins', $set, 'id=?', [$c['id']]); audit('job', (int)$c['job_id'], 'CHECK_OUT', 'factory', null, $vv['name']);
        $min = (int)round((time() - strtotime($c['at'])) / 60);
        return ['ok' => true, 'message' => 'Checked out from ' . $vv['name'] . ' at ' . date('h:i A') . ' · time at factory ' . intdiv($min, 60) . 'h ' . ($min % 60) . 'm.'];
    }
    $lat = (float)($in['lat'] ?? 0); $lng = (float)($in['lng'] ?? 0); $acc = (int)($in['acc'] ?? 0);
    if (!$lat && !$lng) fail('Location not received — allow location permission for this app and switch on GPS, then try again.');
    if ($c = open_checkin((int)$me['id'])) {
        if ((int)$c['vendor_id'] === (int)$v['id']) return ['ok' => true, 'already' => true, 'message' => 'Already checked in at ' . $v['name'] . ' since ' . date('h:i A', strtotime($c['at'])) . '.'];
        q('UPDATE checkins SET out_at=? WHERE id=?', [now(), $c['id']]);   // moved to another factory: close the old one
    }
    $radius = (int)($v['geo_radius'] ?: setting('geo_radius', '250'));
    $row = ['job_id' => $job['id'], 'user_id' => $me['id'], 'vendor_id' => $v['id'], 'lat' => (string)$lat, 'lng' => (string)$lng, 'acc' => $acc, 'at' => now()];
    if ($v['geo_lat'] !== null && $v['geo_lat'] !== '') {
        $dist = geo_dist($lat, $lng, (float)$v['geo_lat'], (float)$v['geo_lng']);
        $slack = min(max($acc, 0), 100);   // allow for phone GPS accuracy, max 100 m
        if ($dist > $radius + $slack) {
            audit('job', (int)$job['id'], 'CHECK_IN_BLOCKED', 'distance', null, geo_fmt($dist));
            fail('You are ' . geo_fmt($dist) . ' away from ' . $v['name'] . ' factory. Please reach the factory gate to Check-In.' . ($acc > 100 ? ' (GPS accuracy is low: ±' . $acc . ' m — step outside / wait a few seconds and retry.)' : ''));
        }
        $id = insert('checkins', $row + ['dist_m' => $dist, 'verified' => 1]);
        $msg = "Check-in verified ✓ at {$v['name']} (" . geo_fmt($dist) . ' from factory pin).';
    } else {
        // no factory pin yet: record the location and ask Admin to verify it as the factory pin
        $id = insert('checkins', $row + ['dist_m' => null, 'verified' => 0, 'note' => 'Factory pin not set — location sent for admin verification']);
        update('vendors', ['geo_pending_lat' => (string)$lat, 'geo_pending_lng' => (string)$lng, 'geo_pending_by' => $me['id'], 'geo_pending_at' => now()], 'id=?', [$v['id']]);
        foreach (array_merge(manager_ids($job), array_map('intval', array_column(all("SELECT id FROM users WHERE role IN ('super_admin','back_office') AND status='ACTIVE'"), 'id'))) as $u)
            notify($u, "Factory GPS pin for {$v['name']} captured by {$me['emp_code']} — please verify in Vendors", 'vendors?id=' . $v['id']);
        $msg = "Checked in at {$v['name']}. This factory has no GPS pin yet — your location was sent to Admin to save as the factory pin.";
    }
    audit('job', (int)$job['id'], 'CHECK_IN', 'factory', null, $v['name'] . (isset($dist) ? ' · ' . geo_fmt($dist) : ' · pin pending'));
    $t = date('h:i A');
    notify_role('vendor', "🟢 Inspector {$me['emp_code']} ({$me['name']}) arrived at factory at $t · PO {$job['po_no']}", 'dashboard', ['vendor_id' => $v['id']]);
    foreach (manager_ids($job) as $u) notify($u, "{$me['emp_code']} checked in at {$v['name']} · $t", 'request/' . $job['id']);
    return ['ok' => true, 'id' => $id, 'verified' => isset($dist), 'message' => $msg];
});
