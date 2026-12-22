<?php
/* =============================================================================
 * Complete data export (Admin) — one Excel workbook of every job, design, QC
 * lot and defect for a date range, plus a "Data checks" sheet that lists
 * gaps: missing image files, open jobs with nothing pending, approved lots
 * without a saved PDF, lots stuck in review, unassigned jobs, etc.
 * ========================================================================== */

const DX_ROLES = ['super_admin', 'back_office', 'qc_manager'];

function dx_filters(): array {
    $from = (string)in_('from'); $to = (string)in_('to');
    $ok = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    return ['from' => $ok($from) ? $from : '2000-01-01', 'to' => $ok($to) ? $to : '2099-12-31', 'client' => (int)in_('client'), 'vendor' => (int)in_('vendor'),
        'all' => !$ok($from) && !$ok($to)];
}
/** jobs in range: created, scheduled or QC'd in the period */
function dx_jobs(array $F): array {
    $w = ["(substr(j.created_at,1,10) BETWEEN ? AND ? OR j.scheduled_date BETWEEN ? AND ? OR EXISTS (SELECT 1 FROM qc_items x WHERE x.job_id=j.id AND x.insp_date BETWEEN ? AND ?))"];
    $p = [$F['from'], $F['to'], $F['from'], $F['to'], $F['from'], $F['to']];
    if ($F['client']) { $w[] = 'j.client_id=?'; $p[] = $F['client']; }
    if ($F['vendor']) { $w[] = 'j.vendor_id=?'; $p[] = $F['vendor']; }
    return all('SELECT j.*, c.code client_code, c.name client_name, v.name vendor_name, u1.name insp1, u1.emp_code insp1_code, u2.name insp2
        FROM qc_jobs j LEFT JOIN clients c ON c.id=j.client_id LEFT JOIN vendors v ON v.id=j.vendor_id LEFT JOIN users u1 ON u1.id=j.inspector_id LEFT JOIN users u2 ON u2.id=j.inspector2_id
        WHERE ' . implode(' AND ', $w) . ' ORDER BY j.id', $p);
}

api('GET', 'data/export', DX_ROLES, function () {
    @set_time_limit(300); @ini_set('memory_limit', '512M');
    require_once ROOT . '/app/xlsx.php';
    $F = dx_filters(); $jobs = dx_jobs($F);
    $J = []; foreach ($jobs as $j) $J[(int)$j['id']] = $j;
    $items = []; $defs = []; $imgs = []; $adj = [];
    foreach (array_chunk(array_keys($J), 400) as $ch) {
        $in = implode(',', $ch);
        $items = array_merge($items, all("SELECT i.*, ub.name insp_by, up.name proxy_name FROM qc_items i LEFT JOIN users ub ON ub.id=i.inspected_by LEFT JOIN users up ON up.id=i.proxy_by WHERE i.job_id IN ($in) ORDER BY i.job_id, COALESCE(i.parent_id, i.id), i.id"));
        foreach (all("SELECT d.* FROM item_defects d JOIN qc_items i ON i.id=d.item_id WHERE i.job_id IN ($in) ORDER BY d.item_id, d.id") as $d) $defs[] = $d;
        foreach (all("SELECT ph.item_id, ph.kind, ph.path FROM item_photos ph JOIN qc_items i ON i.id=ph.item_id WHERE i.job_id IN ($in) AND ph.kind IN ('ref','product') ORDER BY ph.id") as $p) $imgs[(int)$p['item_id']][] = $p;
        try { foreach (all("SELECT root_id, SUM(qty) q FROM qty_adjust WHERE job_id IN ($in) GROUP BY root_id") as $a) $adj[(int)$a['root_id']] = (int)$a['q']; } catch (Throwable $e) {}
    }
    $I = []; foreach ($items as $it) $I[(int)$it['id']] = $it;
    // per design (root line) totals
    $L = [];
    foreach ($items as $it) {
        $root = (int)($it['parent_id'] ?: $it['id']); $L[$root] ??= ['lots' => 0, 'acc' => 0, 'rej' => 0, 'insp' => 0, 'open' => 0, 'review' => 0, 'last' => null];
        $x = &$L[$root]; $x['lots']++;
        if ($it['status'] === 'APPROVED') { $x['acc'] += (int)$it['accepted_qty']; $x['rej'] += (int)$it['rejected_qty']; }
        if (in_array($it['status'], ['SUBMITTED', 'UNDER_REVIEW'], true)) $x['review']++;
        if (in_array($it['status'], ['PENDING', 'IN_PROGRESS', 'HOLD', 'RETURNED'], true)) $x['open']++;
        $x['insp'] += (int)$it['inspected_qty']; if ($it['insp_date'] && $it['insp_date'] > ($x['last'] ?? '')) $x['last'] = $it['insp_date'];
        unset($x);
    }
    foreach ($adj as $r => $q) if (isset($L[$r])) $L[$r]['acc'] += $q;
    // image state of a design: the root line's picture (same rule as the app)
    $imgState = function (int $root) use ($imgs): array {
        $p = null; foreach (['ref', 'product'] as $k) foreach ($imgs[$root] ?? [] as $ph) if ($ph['kind'] === $k) { $p = $ph['path']; if ($k === 'ref') break 2; }
        if (!$p) return ['No image', ''];
        return [is_file(UPLOAD_DIR . '/' . $p) ? 'OK' : 'FILE MISSING', $p];
    };
    $d = fn($v) => $v ? substr((string)$v, 0, 10) : '';
    $checks = [];
    $chk = function (string $type, array $j, string $sku, string $detail) use (&$checks) { $checks[] = [$type, $j['job_no'], $j['client_code'], $j['vendor_name'], $j['po_no'], $sku, $detail]; };

    // ---- Jobs
    $S1 = [['Job no', 'Client', 'Vendor', 'PO no', 'QC type', 'Status', 'Inspector', '2nd inspector', 'Created', 'Scheduled', 'Submitted', 'Approved', 'Closed', 'Designs', 'Order qty', 'Accepted', 'Pending', 'Lots in review', 'Open lots']];
    $byJob = []; foreach ($items as $it) if (!$it['parent_id']) $byJob[(int)$it['job_id']][] = $it;
    foreach ($J as $jid => $j) {
        $ord = 0; $acc = 0; $rev = 0; $open = 0; $ds = $byJob[$jid] ?? [];
        foreach ($ds as $r) { $x = $L[(int)$r['id']]; $ord += (int)$r['order_qty']; $acc += $x['acc']; $rev += $x['review']; $open += $x['open']; }
        $pend = max(0, $ord - $acc);
        $S1[] = [$j['job_no'], $j['client_code'], $j['vendor_name'], $j['po_no'], $j['qc_type'], $j['status'], trim(($j['insp1_code'] ? $j['insp1_code'] . ' · ' : '') . ($j['insp1'] ?? '')), $j['insp2'] ?? '',
            $d($j['created_at']), $d($j['scheduled_date']), $d($j['submitted_at']), $d($j['approved_at']), $d($j['closed_at']), count($ds), $ord, $acc, $pend, $rev, $open];
        $closed = in_array($j['status'], ['CLOSED', 'CANCELLED', 'COMPLETED', 'EMAILED'], true);
        if (!$ds) $chk('Job without designs', $j, '', 'No design / SKU lines in this job');
        if (!$j['inspector_id'] && !$closed) $chk('Unassigned job', $j, '', 'No inspector assigned · status ' . $j['status']);
        if (!$closed && $ds && $pend === 0 && !$rev && !$open) $chk('Job can be closed', $j, '', 'Full order qty accepted but job is still ' . $j['status']);
        if ($closed && $pend > 0 && $j['status'] !== 'CANCELLED') $chk('Closed with balance', $j, '', "$pend pcs not accepted (closed by admin?)");
    }
    // ---- Designs
    $S2 = [['Job no', 'Client', 'Vendor', 'PO no', 'Design / SKU', 'Product', 'Order qty', 'Accepted (approved)', 'Rejected / repair', 'Pending', 'Lots', 'Lots in review', 'Open lots', 'Last QC date', 'Line closed', 'Image', 'Image file']];
    foreach ($items as $it) {
        if ($it['parent_id']) continue; $j = $J[(int)$it['job_id']]; $x = $L[(int)$it['id']]; [$st, $path] = $imgState((int)$it['id']);
        $pend = max(0, (int)$it['order_qty'] - $x['acc']);
        $S2[] = [$j['job_no'], $j['client_code'], $j['vendor_name'], $j['po_no'], $it['sku'], $it['product'], (int)$it['order_qty'], $x['acc'], $x['rej'], $pend, $x['lots'], $x['review'], $x['open'], $x['last'] ?? '', $it['line_closed'] ? 'Yes' : '', $st, $path];
        if ($st === 'FILE MISSING') $chk('Image file missing', $j, $it['sku'], "Picture saved in data but file not on server: $path — re-upload via Edit design");
        if ($st === 'No image') $chk('No image', $j, $it['sku'], 'Design has no main picture');
        if ($pend > 0 && !$x['open'] && !$x['review'] && !$it['line_closed'] && !in_array($j['status'], ['CLOSED', 'CANCELLED'], true)) $chk('Balance without open lot', $j, $it['sku'], "$pend pcs pending but no open QC lot — use “Add next QC lot”");
        if (!(int)$it['order_qty']) $chk('Order qty missing', $j, $it['sku'], 'Order qty is 0 / blank');
    }
    // ---- QC lots
    $S3 = [['Job no', 'Client', 'Vendor', 'PO no', 'Design / SKU', 'Lot', 'Status', 'QC date', 'Inspector', 'Ready / offered', 'Inspection qty', 'Inspected', 'Accepted', 'Rejected / repair', 'System result', 'Final result', 'Express', 'Back-office entry', 'Report no', 'PDF saved', 'Submitted', 'Approved']];
    $now = time();
    foreach ($items as $it) {
        $j = $J[(int)$it['job_id']]; $root = $I[(int)($it['parent_id'] ?: $it['id'])] ?? $it;
        $S3[] = [$j['job_no'], $j['client_code'], $j['vendor_name'], $j['po_no'], $root['sku'], (int)($it['lot_seq'] ?: 1), $it['status'], $it['insp_date'] ?? '', $it['insp_by'] ?? '',
            (int)$it['ready_qty'], (int)$it['insp_qty'], (int)$it['inspected_qty'], (int)$it['accepted_qty'], (int)$it['rejected_qty'], $it['system_result'] ?? '', $it['final_result'] ?? '', $it['express'] ? 'Yes' : '',
            $it['proxy_by'] ? trim(($it['proxy_name'] ?? '') . ' · ' . ($it['proxy_tag'] ?? '')) : '', $it['report_no'] ?? '', $it['pdf_path'] ? (is_file(UPLOAD_DIR . '/' . $it['pdf_path']) ? 'Yes' : 'FILE MISSING') : '', $d($it['submitted_at']), $d($it['approved_at'])];
        if ($it['status'] === 'APPROVED' && !$it['pdf_path']) $chk('Approved without PDF', $j, $root['sku'], 'Lot ' . ($it['lot_seq'] ?: 1) . ' approved but no saved report PDF');
        if ($it['pdf_path'] && !is_file(UPLOAD_DIR . '/' . $it['pdf_path'])) $chk('PDF file missing', $j, $root['sku'], 'Lot ' . ($it['lot_seq'] ?: 1) . ': ' . $it['pdf_path']);
        if (in_array($it['status'], ['SUBMITTED', 'UNDER_REVIEW'], true) && $it['submitted_at'] && $now - strtotime($it['submitted_at']) > 2 * 86400) $chk('Waiting in review > 2 days', $j, $root['sku'], 'Lot ' . ($it['lot_seq'] ?: 1) . ' submitted ' . $d($it['submitted_at']));
        if ($it['status'] === 'APPROVED' && (int)$it['inspected_qty'] > 0 && (int)$it['accepted_qty'] + (int)$it['rejected_qty'] !== (int)$it['inspected_qty']) $chk('Qty mismatch', $j, $root['sku'], "Lot " . ($it['lot_seq'] ?: 1) . ": inspected {$it['inspected_qty']} ≠ accepted {$it['accepted_qty']} + rejected {$it['rejected_qty']}");
        if ($it['status'] === 'APPROVED' && !$it['insp_date']) $chk('QC date missing', $j, $root['sku'], 'Lot ' . ($it['lot_seq'] ?: 1) . ' approved without QC date');
    }
    // ---- Defects
    $S4 = [['Job no', 'Vendor', 'PO no', 'Design / SKU', 'Lot', 'QC date', 'Category', 'Defect', 'Severity', 'Qty', 'Remark']];
    foreach ($defs as $df) { $it = $I[(int)$df['item_id']] ?? null; if (!$it) continue; $j = $J[(int)$it['job_id']]; $root = $I[(int)($it['parent_id'] ?: $it['id'])] ?? $it;
        $S4[] = [$j['job_no'], $j['vendor_name'], $j['po_no'], $root['sku'], (int)($it['lot_seq'] ?: 1), $it['insp_date'] ?? '', $df['category'], $df['type'], $df['severity'], (int)$df['qty'], $df['remark']]; }
    // ---- Data checks first
    usort($checks, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    $cnt = []; foreach ($checks as $c) $cnt[$c[0]] = ($cnt[$c[0]] ?? 0) + 1;
    $S0 = [['Check', 'Count']]; foreach ($cnt as $k => $v) $S0[] = [$k, $v]; if (!$cnt) $S0[] = ['No gaps found', 0];
    $S0[] = []; $S0[] = ['DETAILS']; $S0[] = ['Check', 'Job no', 'Client', 'Vendor', 'PO no', 'Design / SKU', 'Detail']; foreach ($checks as $c) $S0[] = $c;
    $S0[] = []; $S0[] = ['TOTALS']; $S0[] = ['Item', 'Count'];
    foreach ([['Jobs', count($J)], ['Designs', count($S2) - 1], ['QC lots', count($S3) - 1], ['Defect rows', count($S4) - 1]] as $r) $S0[] = $r;
    $label = $F['all'] ? 'All data' : date('d M Y', strtotime($F['from'])) . ' – ' . date('d M Y', strtotime($F['to']));
    $title = 'JEWELSETU Q-TRACK · Complete data export · ' . $label . ' · generated ' . date('d M Y h:i A');
    $sheets = ['Data checks' => $S0, 'Jobs' => $S1, 'Designs' => $S2, 'QC lots' => $S3, 'Defects' => $S4];
    foreach ($sheets as $n => $rows) $sheets[$n] = array_merge([[$title], []], $rows);
    audit('export', 0, 'DATA_EXPORT', null, null, "$label · " . count($J) . ' jobs');
    $bin = xlsx_book($sheets, 2);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="JEWELSETU_Complete_Data_' . ($F['all'] ? 'All' : $F['from'] . '_to_' . $F['to']) . '.xlsx"'); echo $bin; exit;
});
