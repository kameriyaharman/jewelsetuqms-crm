<?php
/* ---------- Back-office controls: proxy QC entry (on behalf of an inspector), qty adjustment, bulk "QC done" (selection or Excel) ---------- */

const PROXY_ROLES = ['super_admin', 'back_office'];
const PROXY_TAGS = ['Field Network Issue', 'Qty Reconciliation', 'Manual Back-Office Entry'];

function proxy_tag(): string { $t = trim((string)in_('tag')); if (!in_array($t, PROXY_TAGS, true)) fail('Choose the reason / source: ' . implode(' / ', PROXY_TAGS) . '.'); return $t; }
/** in batch (bulk / Excel) a bad row must skip, not stop the whole run */
function pfail(string $m, int $c = 422): never { if (!empty($GLOBALS['PROXY_BATCH'])) throw new RuntimeException($m); fail($m, $c); }
function proxy_inspector($v): array {
    $v = trim((string)$v); if ($v === '') pfail('Choose the inspector in whose name the QC is recorded.');
    $u = ctype_digit($v) ? one("SELECT id, name, emp_code FROM users WHERE id=? AND role='inspector'", [(int)$v]) : null;
    $u = $u ?: one("SELECT id, name, emp_code FROM users WHERE role='inspector' AND (UPPER(emp_code)=UPPER(?) OR UPPER(name)=UPPER(?) OR UPPER(email)=UPPER(?))", [$v, $v, $v]);
    if (!$u) pfail("Inspector “{$v}” not found.");
    return $u;
}
function proxy_date($v): string {
    $v = trim((string)$v);
    if (is_numeric($v) && function_exists('excel_date') && ($d = excel_date($v))) $v = $d;
    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y', 'd-M-Y', 'd M Y', 'j/n/Y', 'Y/m/d'] as $f) { $d = DateTime::createFromFormat($f, $v); if ($d && $d->format($f) === $v) { $v = $d->format('Y-m-d'); break; } }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || $v > today()) pfail("QC date “{$v}” is not valid (use dd-mm-yyyy, not in the future).");
    return $v;
}

/**
 * Record one QC entry for a SKU line in the inspector's name: uses the line's open lot (or opens one),
 * splits off a balance lot when fewer pieces were checked than presented, and submits it for review.
 * Job card closing rules are untouched: the line counts only accepted pieces.
 */
function proxy_entry(int $rootOrLot, array $insp, string $date, int $checked, int $ok, int $rej, string $tag, string $note): array {
    $it = one('SELECT * FROM qc_items WHERE id=?', [$rootOrLot]); if (!$it) pfail('SKU not found', 404);
    $root = $it['parent_id'] ? (int)$it['parent_id'] : (int)$it['id'];
    $job = job_load((int)$it['job_id']);
    if (in_array($job['status'], ['CLOSED', 'CANCELLED'], true)) pfail("Job {$job['job_no']} is closed.");
    if ($checked <= 0) pfail("{$it['sku']}: checked qty must be more than 0.");
    if ($ok + $rej !== $checked) pfail("{$it['sku']}: OK ($ok) + Repair/Reject ($rej) ≠ Checked ($checked).");
    $L = line_stats($job, $root); if ($L['complete']) pfail("{$it['sku']}: already complete ({$L['accepted']}/{$L['order']}).");
    // still open = order − approved OK − OK already waiting in review (other lots)
    $inRev = (int)val("SELECT COALESCE(SUM(accepted_qty),0) FROM qc_items WHERE (id=? OR parent_id=?) AND status IN ('SUBMITTED','UNDER_REVIEW')", [$root, $root]);
    $outst = max(0, $L['order'] - $L['accepted'] - $inRev);
    if (!(int)$job['allow_excess'] && $ok > $outst) pfail("{$it['sku']}: OK $ok is more than the open qty $outst (order {$L['order']}, approved {$L['accepted']}, in review $inRev).");
    // the open lot of this line (not yet submitted)
    $lot = one("SELECT * FROM qc_items WHERE (id=? OR parent_id=?) AND status IN ('PENDING','IN_PROGRESS','RETURNED','COMPLETED') ORDER BY id LIMIT 1", [$root, $root]);
    if (!$lot) $lot = one('SELECT * FROM qc_items WHERE id=?', [add_lot($root, $checked, $date, true)]);   // e.g. a later date of the same design
    $bal = min((int)$lot['ready_qty'] - $checked, $outst - $ok);
    $sysJob = $job + ['client_fail_threshold' => client_threshold((int)$job['client_id'])];
    $up = ['ready_qty' => $checked, 'insp_qty' => $checked, 'inspected_qty' => $checked, 'accepted_qty' => $ok, 'rejected_qty' => $rej,
        'insp_date' => $date, 'inspected_by' => $insp['id'], 'proxy_by' => user()['id'], 'proxy_tag' => $tag, 'proxy_note' => $note ?: null, 'proxy_at' => now(),
        'status' => 'SUBMITTED', 'submitted_at' => now(), 'started_at' => $lot['started_at'] ?: now(), 'step' => 8, 'updated_at' => now()];
    update('qc_items', $up, 'id=?', [$lot['id']]);
    $fresh = one('SELECT * FROM qc_items WHERE id=?', [$lot['id']]);
    $sys = system_result($sysJob, $fresh, all('SELECT * FROM item_defects WHERE item_id=?', [$lot['id']]), jdec($fresh['checks_json']), jdec($fresh['meas_json']), jdec($fresh['tests_json']));
    update('qc_items', ['system_result' => $sys, 'inspector_result' => $fresh['inspector_result'] ?: $sys], 'id=?', [$lot['id']]);
    // dual attribution in the log only (reports show the inspector)
    audit('item', (int)$lot['id'], 'PROXY_ENTRY', 'qty', null, "Entered by " . user()['name'] . " (proxy) for inspector {$insp['name']} ({$insp['emp_code']}) · $date · checked $checked, OK $ok, repair/reject $rej · $tag" . ($note ? " · $note" : ''));
    $balLot = $bal > 0 ? add_lot($root, $bal, today(), true) : null;
    refresh_job_status((int)$job['id']);
    return ['lot' => (int)$lot['id'], 'sku' => $it['sku'], 'balance_lot' => $balLot, 'balance' => max(0, $bal), 'result' => $sys];
}

api('GET', 'proxy/meta', PROXY_ROLES, fn() => ['tags' => PROXY_TAGS,
    'inspectors' => all("SELECT id, name, emp_code FROM users WHERE role='inspector' AND status='ACTIVE' ORDER BY name")]);

/** One SKU (from the job screen): entry in an inspector's name, with date, photos and reason. */
api('POST', 'proxy/entry', PROXY_ROLES, function () {
    $tag = proxy_tag(); $insp = proxy_inspector(in_('inspector_id')); $date = proxy_date(in_('date', today()));
    $r = proxy_entry((int)in_('item_id'), $insp, $date, (int)in_('checked'), (int)in_('ok'), (int)in_('rej'), $tag, trim((string)in_('note')));
    $n = 0; foreach (files_array('photos') as $f) if ($s = save_upload($f, 'item_photos', ['jpg', 'jpeg', 'png', 'webp'])) {
        insert('item_photos', ['item_id' => $r['lot'], 'kind' => in_('photo_kind') === 'defect' ? 'defect' : 'product', 'path' => $s['path'], 'remark' => 'Back-office entry', 'created_at' => now()]); $n++; }
    return ['ok' => true, 'message' => "QC saved for {$r['sku']} in {$insp['name']}'s name" . ($r['balance'] ? " · balance {$r['balance']} pcs kept as next lot" : '') . ($n ? " · $n photo(s)" : '') . ' — sent for review.'] + $r;
});

/** Admin / Back Office: + / − pieces on a SKU line with a mandatory reason (PO vs checked mismatch). */
api('POST', 'proxy/adjust', PROXY_ROLES, function () {
    $it = one('SELECT * FROM qc_items WHERE id=?', [(int)in_('item_id')]); if (!$it) fail('SKU not found', 404);
    $root = $it['parent_id'] ? (int)$it['parent_id'] : (int)$it['id']; $qty = (int)in_('qty'); $why = trim((string)in_('reason'));
    if (!$qty) fail('Enter the adjustment qty (+ or −).'); if (mb_strlen($why) < 5) fail('Write the reason for this adjustment.');
    insert('qty_adjust', ['root_id' => $root, 'job_id' => $it['job_id'], 'qty' => $qty, 'reason' => mb_substr($why, 0, 500), 'created_by' => user()['id'], 'created_at' => now()]);
    audit('item', $root, 'QTY_ADJUST', 'accepted qty', null, ($qty > 0 ? '+' : '') . "$qty pcs · $why · by " . user()['name']);
    refresh_job_status((int)$it['job_id']);
    $L = line_stats(job_load((int)$it['job_id']), $root);
    return ['ok' => true, 'message' => "Adjusted {$it['sku']} by " . ($qty > 0 ? '+' : '') . "$qty pcs — now {$L['accepted']}/{$L['order']} accepted, {$L['pending']} pending.", 'line' => $L];
});

/** Selected jobs → every open lot marked QC done with its full presented qty accepted (date, inspector, reason). */
/** open lots of the selected jobs, for the qty table in "Mark QC done" */
api('GET', 'proxy/lots', PROXY_ROLES, function () {
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)in_('ids'))))); if (!$ids) return ['rows' => []];
    $rows = all('SELECT ' . img_item_sql() . " img, i.id, i.job_id, i.sku, i.lot_seq, i.ready_qty, i.parent_id, j.job_no, j.po_no FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id
        WHERE i.job_id IN (" . implode(',', array_slice($ids, 0, 500)) . ") AND i.status IN ('PENDING','IN_PROGRESS','RETURNED','COMPLETED') ORDER BY j.id, COALESCE(i.parent_id, i.id), i.id LIMIT 1500");
    $jc = []; foreach ($rows as &$r) { $jc[$r['job_id']] ??= job_load((int)$r['job_id']); $L = line_stats($jc[$r['job_id']], (int)($r['parent_id'] ?: $r['id'])); $r['order'] = $L['order']; $r['pending'] = $L['pending']; $r['ready_qty'] = (int)$r['ready_qty']; } unset($r);
    return ['rows' => $rows];
});
api('POST', 'proxy/bulk-done', PROXY_ROLES, function () {
    $tag = proxy_tag(); $date = proxy_date(in_('date', today())); @set_time_limit(300);
    $ids = array_values(array_filter(array_map('intval', (array)in_('ids', [])))); if (!$ids) fail('Select jobs first.');
    $fixed = trim((string)in_('inspector_id')) !== '' ? proxy_inspector(in_('inspector_id')) : null;
    $done = []; $skip = []; $GLOBALS['PROXY_BATCH'] = true;
    foreach ($ids as $jid) {
        $job = one('SELECT * FROM qc_jobs WHERE id=?', [$jid]); if (!$job) continue;
        $insp = $fixed ?: ($job['inspector_id'] ? one('SELECT id, name, emp_code FROM users WHERE id=?', [$job['inspector_id']]) : null);
        if (!$insp) { $skip[] = ['ref' => $job['job_no'] ?: $job['req_no'], 'why' => 'no inspector — choose one']; continue; }
        foreach (all("SELECT * FROM qc_items WHERE job_id=? AND status IN ('PENDING','IN_PROGRESS','RETURNED','COMPLETED')", [$jid]) as $l) {
            $qm = (array)in_('qty', []); $own = $qm[$l['id']] ?? $qm[(string)$l['id']] ?? null;
            if ($own !== null) { $c = (int)($own['c'] ?? 0); $ok = (int)($own['ok'] ?? $c); $rj = (int)($own['rej'] ?? max(0, $c - $ok)); if ($c <= 0) continue; }
            else { $c = $ok = (int)$l['ready_qty']; $rj = 0; }
            try { $r = proxy_entry((int)$l['id'], $insp, $date, $c, $ok, $rj, $tag, trim((string)in_('note'))); $done[] = $r['sku']; }
            catch (Throwable $e) { $skip[] = ['ref' => $l['sku'], 'why' => preg_replace('/^.*?: /', '', $e->getMessage())]; }
        }
    }
    return ['ok' => true, 'message' => count($done) . ' design lot(s) marked QC done' . ($skip ? ', ' . count($skip) . ' skipped' : '') . ' — sent for review (job cards close only when the full qty is accepted).', 'done' => $done, 'skipped' => $skip];
});

/* ---- Excel: PO + SKU + QC date + inspector + checked / OK / repair → date-wise entries ---- */
const PROXY_COLS = ['PO No', 'SKU / Design No', 'QC Date', 'Inspector (code or name)', 'Checked Qty', 'OK Qty', 'Repair / Reject Qty', 'Remark'];

api('GET', 'proxy/template', PROXY_ROLES, function () {
    require_once ROOT . '/app/xlsx.php';
    $row = all("SELECT j.po_no, i.sku, i.ready_qty FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE i.status IN ('PENDING','IN_PROGRESS') ORDER BY i.id DESC LIMIT 2");
    $ins = val("SELECT emp_code FROM users WHERE role='inspector' AND status='ACTIVE' ORDER BY id LIMIT 1") ?: 'JS-INS-01';
    $rows = [PROXY_COLS]; foreach ($row ?: [['po_no' => 'WO3315', 'sku' => 'RNG-40520-R', 'ready_qty' => 100]] as $r) $rows[] = [$r['po_no'], $r['sku'], date('d-m-Y'), $ins, 20, 18, 2, ''];
    $bin = xlsx_write($rows, 'Bulk QC done');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="QTRACK_bulk_QC_done_template.xlsx"'); echo $bin; exit;
});

api('POST', 'proxy/excel', PROXY_ROLES, function () {
    require_once ROOT . '/app/xlsx.php';
    $f = $_FILES['file'] ?? null; if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Choose the Excel file.');
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    $rows = $ext === 'csv' ? csv_read($f['tmp_name']) : xlsx_read($f['tmp_name']);
    $hdr = null; $map = [];
    foreach ($rows as $i => $r) { $low = array_map(fn($x) => strtolower(preg_replace('/[^a-z]/i', '', (string)$x)), $r);
        if (in_array('pono', $low, true) || in_array('po', $low, true)) { $hdr = $i; foreach ($low as $k => $h) {
            $key = str_starts_with($h, 'po') ? 'po' : (str_starts_with($h, 'sku') || str_contains($h, 'design') ? 'sku' : (str_contains($h, 'date') ? 'date' : (str_contains($h, 'inspector') ? 'insp'
                : (str_starts_with($h, 'checked') || str_starts_with($h, 'inspected') ? 'checked' : (str_starts_with($h, 'ok') || str_starts_with($h, 'accepted') ? 'ok' : (str_contains($h, 'repair') || str_contains($h, 'reject') ? 'rej' : (str_contains($h, 'remark') ? 'note' : null)))))));
            if ($key && !isset($map[$key])) $map[$key] = $k; } break; } }
    if ($hdr === null || !isset($map['po'], $map['sku'], $map['checked'])) fail('Header row not found — use the template (PO No, SKU / Design No, QC Date, Inspector, Checked, OK, Repair / Reject).');
    $out = []; $GLOBALS['PROXY_BATCH'] = true;
    foreach (array_slice($rows, $hdr + 1) as $n => $r) {
        $g = fn($k) => isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : '';
        if ($g('po') === '' && $g('sku') === '') continue;
        $line = ['n' => $hdr + $n + 2, 'po' => $g('po'), 'sku' => strtoupper($g('sku')), 'date' => $g('date'), 'insp' => $g('insp'),
            'checked' => (int)preg_replace('/\D/', '', $g('checked')), 'ok' => (int)preg_replace('/\D/', '', $g('ok')), 'rej' => (int)preg_replace('/\D/', '', $g('rej')), 'note' => $g('note'), 'error' => null];
        if ($line['ok'] === 0 && $line['rej'] === 0) $line['ok'] = $line['checked'];
        if (!$line['rej'] && $line['ok'] < $line['checked']) $line['rej'] = $line['checked'] - $line['ok'];
        try {
            $line['date'] = proxy_date($line['date'] ?: today());
            $u = proxy_inspector($line['insp']); $line['insp_id'] = $u['id']; $line['insp_name'] = $u['name'];
            $root = one("SELECT i.id, i.job_id FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE j.po_no=? AND UPPER(i.sku)=? AND i.parent_id IS NULL AND j.status NOT IN ('CANCELLED','CLOSED') ORDER BY i.id DESC LIMIT 1", [$line['po'], $line['sku']]);
            if (!$root) throw new RuntimeException('PO + SKU not found in open jobs');
            $L = line_stats(job_load((int)$root['job_id']), (int)$root['id']); $line['root'] = (int)$root['id']; $line['pending'] = $L['pending'];
            if ($L['complete']) throw new RuntimeException('already complete');
            if ($line['checked'] <= 0) throw new RuntimeException('checked qty missing');
            if ($line['ok'] + $line['rej'] !== $line['checked']) throw new RuntimeException('OK + repair ≠ checked');
        } catch (Throwable $e) { $line['error'] = preg_replace('/^.*?: (?=[a-z])/', '', $e->getMessage()); }
        $out[] = $line;
    }
    if (!$out) fail('No rows found under the header.');
    // date-wise: older dates first so lots follow the real order
    usort($out, fn($a, $b) => [$a['root'] ?? PHP_INT_MAX, $a['date']] <=> [$b['root'] ?? PHP_INT_MAX, $b['date']]);
    $_SESSION['proxy_xl'] = ['file' => $f['name'], 'rows' => $out];
    return ['ok' => true, 'file' => $f['name'], 'rows' => $out];
});

api('POST', 'proxy/excel/commit', PROXY_ROLES, function () {
    $tag = proxy_tag(); $x = $_SESSION['proxy_xl'] ?? null; if (!$x) fail('Upload the Excel first.'); @set_time_limit(300);
    $done = 0; $skip = []; $ok = []; $GLOBALS['PROXY_BATCH'] = true;
    foreach ($x['rows'] as $r) {
        if ($r['error']) { $skip[] = "Row {$r['n']} {$r['sku']}: {$r['error']}"; continue; }
        try {
            proxy_entry((int)$r['root'], ['id' => $r['insp_id'], 'name' => $r['insp_name'], 'emp_code' => ''], $r['date'], $r['checked'], $r['ok'], $r['rej'], $tag, trim(($r['note'] ?: '') . ' · Excel ' . $x['file']));
            $done++; $ok[] = $r['sku'];
        } catch (Throwable $e) { $skip[] = "Row {$r['n']} {$r['sku']}: " . preg_replace('/^.*?: (?=[a-z])/', '', $e->getMessage()); }
    }
    unset($_SESSION['proxy_xl']);
    return ['ok' => true, 'message' => "$done row(s) saved as QC entries" . ($skip ? ', ' . count($skip) . ' skipped' : '') . ' — sent for review.', 'skipped' => $skip];
});
