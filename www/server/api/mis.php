<?php
/* =============================================================================
 * MIS & Business Intelligence hub (Analytics): global filters, 5 views, exports.
 * One row = one inspected QC lot (SKU / design session). Date = inspection date.
 * QC visit = unique (date + vendor + client + inspector) — 25 SKUs of one PO on one
 * day at one factory by one inspector is 1 visit.
 * ========================================================================== */

const MIS_SCOPES = ['SAMPLE' => 'Sample QC', 'BULK100' => 'Bulk 100%', 'AQL' => 'Bulk AQL', 'DEFINED' => 'Bulk defined qty', 'REINSP' => 'Re-inspection'];

/** Filters from the query string; client logins are locked to their own client. */
function mis_filters(): array {
    $p = (string)in_('preset', 'this');
    $ex = (string)in_('exec'); if ($ex !== '') { $p = ['week' => 'week', 'month' => 'this', 'year' => 'ytd'][$ex] ?? $p; }
    if ($p === 'last') { $from = date('Y-m-01', strtotime('first day of last month')); $to = date('Y-m-t', strtotime('last day of last month')); }
    elseif ($p === 'custom' && in_('from')) { $from = (string)in_('from'); $to = (string)(in_('to') ?: today()); if ($to < $from) [$from, $to] = [$to, $from]; }
    elseif ($p === 'week') { $from = date('Y-m-d', strtotime('monday this week')); $to = today(); }
    elseif ($p === 'ytd') { $from = date('Y-01-01'); $to = today(); }
    else { $p = 'this'; $from = date('Y-m-01'); $to = date('Y-m-t'); }
    $F = ['preset' => $p, 'from' => $from, 'to' => $to, 'client' => (int)in_('client'), 'vendor' => (int)in_('vendor'), 'insp' => (int)in_('insp'),
        'scope' => (string)in_('scope'), 'q' => trim((string)in_('q'))];
    if (role() === 'client') $F['client'] = (int)user()['client_id'];
    if (role() === 'vendor') $F['vendor'] = (int)user()['vendor_id'];
    if (!is_internal()) $F['insp'] = 0;
    return $F;
}
function mis_label(array $F): string {
    $parts = [fdate($F['from'], 'd M Y') . ' – ' . fdate($F['to'], 'd M Y')];
    if ($F['client']) $parts[] = 'Client ' . val('SELECT code FROM clients WHERE id=?', [$F['client']]);
    if ($F['vendor']) $parts[] = 'Vendor ' . val('SELECT name FROM vendors WHERE id=?', [$F['vendor']]);
    if ($F['insp']) $parts[] = 'Inspector ' . val('SELECT emp_code FROM users WHERE id=?', [$F['insp']]);
    if ($F['scope']) $parts[] = MIS_SCOPES[$F['scope']] ?? $F['scope'];
    if ($F['q'] !== '') $parts[] = '“' . $F['q'] . '”';
    return implode(' · ', $parts);
}
function mis_scope_key(array $r): string {
    if ($r['parent_id'] || (int)$r['reinspection'] === 1) return 'REINSP';
    $j = item_job($r, $r);
    if ($j['scope'] === 'SAMPLE') return 'SAMPLE';
    return $j['bulk_mode'] === 'AQL' ? 'AQL' : ($j['bulk_mode'] === 'DEFINED' ? 'DEFINED' : 'BULK100');
}
/** Inspected lots in range matching the filters. */
function mis_rows(array $F, ?string $from = null, ?string $to = null): array {
    $D = "COALESCE(i.insp_date, SUBSTR(i.submitted_at,1,10), SUBSTR(i.approved_at,1,10))";
    $sql = "SELECT i.*, $D d, j.job_no, j.po_no, j.client_id, j.vendor_id, COALESCE(i.inspected_by, j.inspector_id) inspector_id, j.scope, j.bulk_mode, j.aql_major, j.defined_qty, j.insp_level,
        c.code client_code, c.name client_name, v.name vendor_name, u.emp_code insp_code, u.name insp_name
        FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id JOIN clients c ON c.id=j.client_id JOIN vendors v ON v.id=j.vendor_id LEFT JOIN users u ON u.id=COALESCE(i.inspected_by, j.inspector_id)
        WHERE i.status IN ('SUBMITTED','UNDER_REVIEW','RETURNED','APPROVED') AND j.status<>'CANCELLED' AND $D BETWEEN ? AND ?";
    $p = [$from ?? $F['from'], $to ?? $F['to']];
    foreach (['client' => 'j.client_id', 'vendor' => 'j.vendor_id', 'insp' => 'COALESCE(i.inspected_by, j.inspector_id)'] as $k => $col) if ($F[$k]) { $sql .= " AND $col=?"; $p[] = $F[$k]; }
    if ($F['q'] !== '') { $sql .= ' AND (i.sku LIKE ? OR j.po_no LIKE ? OR j.job_no LIKE ? OR i.report_no LIKE ?)'; array_push($p, "%{$F['q']}%", "%{$F['q']}%", "%{$F['q']}%", "%{$F['q']}%"); }
    $rows = all($sql . ' ORDER BY d, j.id, i.id', $p);
    foreach ($rows as &$r) { $r['sk'] = mis_scope_key($r); $r['scope_name'] = MIS_SCOPES[$r['sk']]; }
    unset($r);
    if ($F['scope']) $rows = array_values(array_filter($rows, fn($r) => $r['sk'] === $F['scope']));
    return $rows;
}
function mis_pct($a, $b): float { return $b > 0 ? round($a * 100 / $b, 2) : 0.0; }
/** Totals for any group of lots. */
function mis_sum(array $rows): array {
    $s = ['lots' => count($rows), 'designs' => count(array_unique(array_column($rows, 'sku'))), 'visits' => count(array_unique(array_map(fn($r) => $r['d'] . '|' . $r['vendor_id'] . '|' . $r['client_id'] . '|' . $r['inspector_id'], $rows))),
        'offered' => 0, 'insp' => 0, 'acc' => 0, 'rej' => 0, 'pass' => 0, 'fail' => 0, 'cond' => 0, 'fp_i' => 0, 'fp_a' => 0, 'days' => count(array_unique(array_column($rows, 'd')))];
    foreach ($rows as $r) {
        $s['offered'] += (int)$r['ready_qty']; $s['insp'] += (int)$r['inspected_qty']; $s['acc'] += (int)$r['accepted_qty']; $s['rej'] += (int)$r['rejected_qty'];
        $res = $r['status'] === 'APPROVED' ? $r['final_result'] : null;
        if ($res === 'PASS') $s['pass']++; elseif ($res === 'FAIL') $s['fail']++; elseif ($res === 'CONDITIONAL') $s['cond']++;
        if (!$r['parent_id'] && (int)$r['return_count'] === 0) { $s['fp_i'] += (int)$r['inspected_qty']; $s['fp_a'] += (int)$r['accepted_qty']; }
    }
    $s['rate'] = mis_pct($s['rej'], $s['insp']); $s['fpy'] = mis_pct($s['fp_a'], $s['fp_i']);
    return $s;
}
function mis_group(array $rows, string $key): array { $g = []; foreach ($rows as $r) $g[$r[$key]][] = $r; return $g; }

function mis_data(): array {
    $F = mis_filters(); $rows = mis_rows($F);
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $defs = $ids ? all('SELECT item_id, category, type, severity, qty FROM item_defects WHERE item_id IN (' . implode(',', $ids) . ')') : [];
    $byItem = mis_group($defs, 'item_id'); $rowById = array_column($rows, null, 'id');
    $topDef = function (array $rs) use ($byItem) { $c = []; foreach ($rs as $r) foreach ($byItem[$r['id']] ?? [] as $d) $c[$d['type']] = ($c[$d['type']] ?? 0) + (int)$d['qty']; arsort($c); return $c ? array_key_first($c) . ' (' . reset($c) . ')' : '—'; };

    // previous period of the same length, for vendor trend
    $len = (strtotime($F['to']) - strtotime($F['from'])) / 86400 + 1;
    $pf = date('Y-m-d', strtotime($F['from'] . ' -' . (int)$len . ' days')); $pt = date('Y-m-d', strtotime($F['from'] . ' -1 day'));
    $prevV = []; foreach (mis_group(mis_rows($F, $pf, $pt), 'vendor_id') as $vid => $rs) $prevV[$vid] = mis_sum($rs)['rate'];

    // 1. client-wise MIS & billing summary
    $clients = [];
    foreach (mis_group($rows, 'client_id') as $cid => $rs) { $s = mis_sum($rs);
        $clients[] = ['id' => $cid, 'code' => $rs[0]['client_code'], 'name' => $rs[0]['client_name'], 'vendors' => count(array_unique(array_column($rs, 'vendor_id'))), 'vendor_names' => implode(', ', array_unique(array_column($rs, 'vendor_name')))] + $s; }
    usort($clients, fn($a, $b) => $b['insp'] <=> $a['insp']);
    // 2. vendor-wise performance
    $mapped = []; foreach (all('SELECT m.vendor_id, c.code FROM client_vendor m JOIN clients c ON c.id=m.client_id') as $m) $mapped[$m['vendor_id']][] = $m['code'];
    $vendors = [];
    foreach (mis_group($rows, 'vendor_id') as $vid => $rs) { $s = mis_sum($rs); $prev = $prevV[$vid] ?? null;
        $vendors[] = ['id' => $vid, 'name' => $rs[0]['vendor_name'], 'clients' => implode(', ', $mapped[$vid] ?? []), 'top' => $topDef($rs), 'prev_rate' => $prev,
            'trend' => $prev === null ? 'new' : ($s['rate'] < $prev - 0.5 ? 'better' : ($s['rate'] > $prev + 0.5 ? 'worse' : 'same'))] + $s; }
    usort($vendors, fn($a, $b) => $b['rate'] <=> $a['rate']);
    // 3. inspector productivity + daily activity
    $insp = [];
    foreach (mis_group(array_filter($rows, fn($r) => $r['inspector_id']), 'inspector_id') as $uid => $rs) { $s = mis_sum($rs);
        $tt = []; foreach ($rs as $r) if ($r['started_at'] && $r['submitted_at']) $tt[] = (strtotime($r['submitted_at']) - strtotime($r['started_at'])) / 3600;
        $appr = array_filter($rs, fn($r) => $r['status'] === 'APPROVED');
        $insp[] = ['id' => $uid, 'code' => $rs[0]['insp_code'], 'name' => $rs[0]['insp_name'], 'avg_day' => $s['days'] ? round($s['insp'] / $s['days'], 1) : 0,
            'tat' => $tt ? round(array_sum($tt) / count($tt), 1) : null, 'returned' => count(array_filter($rs, fn($r) => (int)$r['return_count'] > 0)),
            'fta' => mis_pct(count(array_filter($appr, fn($r) => (int)$r['return_count'] === 0)), count($appr))] + $s; }
    usort($insp, fn($a, $b) => $b['insp'] <=> $a['insp']);
    $daily = [];
    foreach ($rows as $r) { $k = $r['d'] . '|' . $r['inspector_id'] . '|' . $r['vendor_id'] . '|' . $r['client_id'];
        $daily[$k] ??= ['d' => $r['d'], 'insp' => trim(($r['insp_code'] ?? '—') . ' · ' . ($r['insp_name'] ?? '')), 'vendor' => $r['vendor_name'], 'client' => $r['client_code'], 'pos' => [], 'skus' => [], 'pcs' => 0, 'acc' => 0, 'rej' => 0];
        $daily[$k]['pos'][$r['po_no']] = 1; $daily[$k]['skus'][$r['sku']] = 1; $daily[$k]['pcs'] += (int)$r['inspected_qty']; $daily[$k]['acc'] += (int)$r['accepted_qty']; $daily[$k]['rej'] += (int)$r['rejected_qty']; }
    $daily = array_values(array_map(fn($x) => array_merge($x, ['pos' => implode(', ', array_keys($x['pos'])), 'skus' => count($x['skus'])]), $daily));
    usort($daily, fn($a, $b) => strcmp($b['d'], $a['d']) ?: strcmp($a['insp'], $b['insp']));
    // 4. design / SKU master register
    $register = array_map(fn($r) => ['id' => (int)$r['id'], 'job_id' => (int)$r['job_id'], 'd' => $r['d'], 'job_no' => $r['job_no'], 'report_no' => $r['report_no'], 'client' => $r['client_code'], 'vendor' => $r['vendor_name'],
        'po' => $r['po_no'], 'sku' => $r['sku'], 'lot' => (int)($r['lot_seq'] ?: 1), 'product' => $r['product'], 'scope' => $r['scope_name'], 'order' => (int)$r['order_qty'], 'offered' => (int)$r['ready_qty'],
        'insp' => (int)$r['inspected_qty'], 'acc' => (int)$r['accepted_qty'], 'rej' => (int)$r['rejected_qty'], 'result' => $r['status'] === 'APPROVED' ? $r['final_result'] : $r['status'],
        'inspector' => $r['insp_code'] ? $r['insp_code'] . ' · ' . $r['insp_name'] : '—', 'defects' => implode(', ', array_map(fn($d) => $d['type'] . ' ×' . $d['qty'], $byItem[$r['id']] ?? []))], $rows);
    // 5. defect pareto & root cause
    $types = []; $cats = []; $vxc = []; $pxc = [];
    foreach ($defs as $d) { $r = $rowById[$d['item_id']]; $q = (int)$d['qty']; $sev = strtoupper((string)$d['severity']) ?: 'MINOR'; $cat = $d['category'] ?: 'Other';
        $k = $cat . '|' . $d['type'];
        $types[$k] ??= ['category' => $cat, 'type' => $d['type'], 'CRITICAL' => 0, 'MAJOR' => 0, 'MINOR' => 0, 'total' => 0, 'vendors' => [], 'products' => []];
        $types[$k][$sev] = ($types[$k][$sev] ?? 0) + $q; $types[$k]['total'] += $q; $types[$k]['vendors'][$r['vendor_name']] = ($types[$k]['vendors'][$r['vendor_name']] ?? 0) + $q; $types[$k]['products'][$r['product']] = ($types[$k]['products'][$r['product']] ?? 0) + $q;
        $cats[$cat] = ($cats[$cat] ?? 0) + $q;
        $vxc[$r['vendor_name']][$cat] = ($vxc[$r['vendor_name']][$cat] ?? 0) + $q;
        $pxc[$r['product'] ?: '—'][$cat] = ($pxc[$r['product'] ?: '—'][$cat] ?? 0) + $q; }
    $types = array_values($types); usort($types, fn($a, $b) => $b['total'] <=> $a['total']);
    $tot = array_sum(array_column($types, 'total')); $cum = 0;
    foreach ($types as &$t) { $cum += $t['total']; $t['pct'] = mis_pct($t['total'], $tot); $t['cum'] = mis_pct($cum, $tot);
        arsort($t['vendors']); arsort($t['products']); $t['top_vendor'] = array_key_first($t['vendors']); $t['top_product'] = array_key_first($t['products']); unset($t['vendors'], $t['products']); }
    unset($t); arsort($cats);
    $catList = array_keys($cats);
    $mx = fn($m) => array_map(fn($name, $row) => ['name' => $name, 'total' => array_sum($row)] + array_combine($catList, array_map(fn($c) => $row[$c] ?? 0, $catList)), array_keys($m), $m);
    $byVendor = $mx($vxc); usort($byVendor, fn($a, $b) => $b['total'] <=> $a['total']);
    $byProduct = $mx($pxc); usort($byProduct, fn($a, $b) => $b['total'] <=> $a['total']);

    $opts = ['clients' => is_internal() ? all("SELECT id, code, name FROM clients ORDER BY code") : [],
        'vendors' => role() === 'vendor' ? [] : (role() === 'client' ? all('SELECT v.id, v.name FROM vendors v JOIN client_vendor m ON m.vendor_id=v.id WHERE m.client_id=? ORDER BY v.name', [(int)user()['client_id']]) : all("SELECT id, name FROM vendors ORDER BY name")),
        'inspectors' => is_internal() ? all("SELECT id, emp_code, name FROM users WHERE role='inspector' ORDER BY emp_code") : [], 'scopes' => MIS_SCOPES];
    $kpi = mis_sum($rows); $prevK = mis_sum(mis_rows($F, $pf, $pt));
    $bi = mis_insights($F, $rows, $kpi, $prevK, $types, $tot, $vendors);
    return $bi + ['f' => $F, 'label' => mis_label($F), 'kpi' => $kpi, 'clients' => $clients, 'vendors' => $vendors, 'inspectors' => is_internal() ? $insp : [], 'daily' => is_internal() ? $daily : [],
        'register' => $register, 'defects' => ['types' => $types, 'cats' => $catList, 'cat_totals' => $cats, 'by_vendor' => $byVendor, 'by_product' => $byProduct, 'total' => $tot], 'opts' => $opts,
        'company' => setting('company_name', 'JEWELSETU Quality Services')];
}
api('GET', 'mis', [...R_INT, 'client', 'vendor'], fn() => mis_data());

/* ---------- charts + key findings + admin action plan ---------- */
const MIS_NOTE_ROLES = ['super_admin', 'qc_manager', 'back_office'];
function mis_note_key(array $F): string { return $F['from'] . '|' . $F['to']; }
/** FPY / rejection trend buckets: day (≤ 14 days), week (≤ 4 months), month. */
function mis_buckets(array $F, array $rows): array {
    $len = (strtotime($F['to']) - strtotime($F['from'])) / 86400 + 1;
    $key = $len <= 14 ? fn($d) => $d : ($len <= 124 ? fn($d) => date('Y-m-d', strtotime('monday this week', strtotime($d))) : fn($d) => substr($d, 0, 7));
    $lab = $len <= 14 ? fn($k) => date('D d', strtotime($k)) : ($len <= 124 ? fn($k) => 'Wk ' . date('d M', strtotime($k)) : fn($k) => date('M y', strtotime($k . '-01')));
    $g = []; foreach ($rows as $r) $g[$key($r['d'])][] = $r; ksort($g);
    $out = []; foreach ($g as $k => $rs) { $s = mis_sum($rs); if ($s['insp'] > 0) $out[] = ['l' => $lab($k), 'fpy' => $s['fpy'], 'rate' => $s['rate'], 'insp' => $s['insp']]; }
    return ['unit' => $len <= 14 ? 'day' : ($len <= 124 ? 'week' : 'month'), 'rows' => $out];
}
function mis_insights(array $F, array $rows, array $k, array $prev, array $types, int $tot, array $vendors): array {
    // Accepted / repairable / hard reject (rejected pcs on lots finally judged FAIL)
    $hard = 0; foreach ($rows as $r) if ($r['status'] === 'APPROVED' && $r['final_result'] === 'FAIL') $hard += (int)$r['rejected_qty'];
    $outcome = ['acc' => $k['acc'], 'repair' => max(0, $k['rej'] - $hard), 'hard' => $hard];
    $pareto = array_map(fn($t) => ['type' => $t['type'], 'qty' => $t['total'], 'pct' => $t['pct']], array_slice($types, 0, 7));
    $vs = $vendors; usort($vs, fn($a, $b) => $b['insp'] <=> $a['insp']);
    $vbar = array_map(fn($v) => ['name' => $v['name'], 'acc' => $v['acc'], 'rej' => $v['rej'], 'rate' => $v['rate']], array_slice($vs, 0, 8));
    // auto findings
    $f = [];
    if (!$k['insp']) $f[] = 'No inspections recorded for the selected filters.';
    else {
        if ($tot && $types) $f[] = sprintf('Top defect: %s (%s%% of total defects, %s pcs).', $types[0]['type'], number_format($types[0]['pct'], 1), num($types[0]['total']));
        $worst = null; foreach ($vendors as $v) if ($v['insp'] > 0 && (!$worst || $v['rate'] > $worst['rate'])) $worst = $v;
        if ($worst && $worst['rate'] > 0) {
            $sk = null; foreach ($rows as $r) if ((int)$r['vendor_id'] === (int)$worst['id'] && (int)$r['inspected_qty'] > 0) { $rt = $r['rejected_qty'] * 100 / $r['inspected_qty']; if (!$sk || $rt > $sk[1]) $sk = [$r['sku'], $rt, $r['product']]; }
            $f[] = sprintf('Highest rejection rate: vendor %s (%s%%)%s.', $worst['name'], number_format($worst['rate'], 2), $sk && $sk[1] > 0 ? sprintf(' — worst design %s%s at %s%%', $sk[0], $sk[2] ? ' (' . $sk[2] . ')' : '', number_format($sk[1], 1)) : '');
        }
        if (count($vendors) > 1) { $best = null; foreach ($vendors as $v) if ($v['insp'] > 0 && (!$best || $v['rate'] < $best['rate'])) $best = $v; if ($best && $best !== $worst) $f[] = sprintf('Best performing vendor: %s (%s%% rejection).', $best['name'], number_format($best['rate'], 2)); }
        $d = $prev['fp_i'] ? $k['fpy'] - $prev['fpy'] : null;
        $f[] = sprintf('First pass yield %s%%', number_format($k['fpy'], 2)) . ($d === null ? ' (no previous period to compare).' : (abs($d) < 0.5 ? ' — stable vs previous period.' : sprintf(' — %s %s pts vs previous period (%s%%).', $d > 0 ? 'up' : 'down', number_format(abs($d), 1), number_format($prev['fpy'], 2))));
        if ($k['rej']) $f[] = sprintf('%s pcs flagged for rework / repair across %s QC visit(s)%s.', num($k['rej']), num($k['visits']), $outcome['hard'] ? sprintf(', of which %s pcs on failed lots', num($outcome['hard'])) : '');
        $crit = array_sum(array_column($types, 'CRITICAL')); if ($crit) $f[] = sprintf('%s pcs with CRITICAL defects — needs vendor CAPA.', num($crit));
        if ($k['fail']) $f[] = sprintf('%s lot(s) failed, %s conditional, %s passed.', $k['fail'], $k['cond'], $k['pass']);
    }
    $note = one('SELECT n.*, u.name by_name FROM quality_notes n LEFT JOIN users u ON u.id=n.updated_by WHERE n.client_id=? AND n.vendor_id=? AND n.period_key=?', [$F['client'], $F['vendor'], mis_note_key($F)]);
    return ['charts' => ['trend' => mis_buckets($F, $rows), 'pareto' => $pareto, 'vendors' => $vbar, 'outcome' => $outcome], 'findings' => $f,
        'notes' => $note ? ['issues' => $note['issues'], 'recommend' => $note['recommend'], 'action' => $note['action_plan'], 'by' => $note['by_name'], 'at' => $note['updated_at']] : null,
        'can_notes' => in_array(role(), MIS_NOTE_ROLES, true)];
}
api('POST', 'mis/notes', MIS_NOTE_ROLES, function () {
    $F = mis_filters(); $key = mis_note_key($F);
    $d = ['issues' => trim((string)in_('issues')) ?: null, 'recommend' => trim((string)in_('recommend')) ?: null, 'action_plan' => trim((string)in_('action')) ?: null, 'updated_by' => user()['id'], 'updated_at' => now()];
    $id = val('SELECT id FROM quality_notes WHERE client_id=? AND vendor_id=? AND period_key=?', [$F['client'], $F['vendor'], $key]);
    if ($id) update('quality_notes', $d, 'id=?', [$id]); else insert('quality_notes', $d + ['client_id' => $F['client'], 'vendor_id' => $F['vendor'], 'period_key' => $key]);
    audit('mis', (int)($id ?: 0), 'QUALITY_NOTES', null, null, "Action plan saved · {$F['from']} → {$F['to']} · client {$F['client']} · vendor {$F['vendor']}");
    return ['ok' => true, 'message' => 'Summary & action plan saved for this client / vendor / period — it is printed in the Executive PDF.'];
});

/* ---------- export: sheets ---------- */
function mis_sheets(array $d): array {
    $k = $d['kpi'];
    $S = [];
    $S['Client Summary'] = array_merge([['Client', 'Client name', 'Active vendors', 'QC visits (man-days)', 'Designs / SKUs', 'Offered qty', 'Inspected pcs', 'Accepted pcs', 'Rejected / repair pcs', 'Rejection %', 'FPY %']],
        array_map(fn($r) => [$r['code'], $r['name'], $r['vendors'], $r['visits'], $r['designs'], $r['offered'], $r['insp'], $r['acc'], $r['rej'], $r['rate'], $r['fpy']], $d['clients']),
        [['TOTAL', '', '', $k['visits'], $k['designs'], $k['offered'], $k['insp'], $k['acc'], $k['rej'], $k['rate'], $k['fpy']]]);
    $S['Vendor Performance'] = array_merge([['Vendor', 'Mapped clients', 'QC visits', 'Unique designs', 'Inspected pcs', 'Pass lots', 'Fail lots', 'Conditional lots', 'Rejected / repair pcs', 'Rejection %', 'Prev. period %', 'Top recurring defect', 'Trend']],
        array_map(fn($r) => [$r['name'], $r['clients'], $r['visits'], $r['designs'], $r['insp'], $r['pass'], $r['fail'], $r['cond'], $r['rej'], $r['rate'], $r['prev_rate'] ?? '—', $r['top'], ucfirst($r['trend'])], $d['vendors']));
    if ($d['inspectors'] || $d['daily']) {
        $S['Team Productivity'] = array_merge([['Inspector ID', 'Name', 'Factory visits', 'Designs / SKUs', 'Pcs checked', 'Avg pcs / day', 'Avg report TAT (h)', 'Reports returned', 'First-time approval %']],
            array_map(fn($r) => [$r['code'], $r['name'], $r['visits'], $r['designs'], $r['insp'], $r['avg_day'], $r['tat'] ?? '—', $r['returned'], $r['fta']], $d['inspectors']),
            [[]], [['DAILY ACTIVITY LOG'], ['Date', 'Inspector', 'Vendor', 'Client', 'PO(s)', 'Designs', 'Pcs checked', 'Accepted', 'Rejected / repair']],
            array_map(fn($r) => [$r['d'], $r['insp'], $r['vendor'], $r['client'], $r['pos'], $r['skus'], $r['pcs'], $r['acc'], $r['rej']], $d['daily']));
    }
    $R = $d['register'];
    $S['SKU Register'] = array_merge([['Date', 'Job card no.', 'Report no.', 'Client', 'Vendor', 'PO no.', 'SKU / design no.', 'Lot', 'Product', 'QC scope', 'Order qty', 'Offered qty', 'Inspected pcs', 'Accepted pcs', 'Rejected / repair pcs', 'Result', 'Inspector', 'Defects']],
        array_map(fn($r) => [$r['d'], $r['job_no'], $r['report_no'] ?? '', $r['client'], $r['vendor'], $r['po'], $r['sku'], $r['lot'], $r['product'], $r['scope'], $r['order'], $r['offered'], $r['insp'], $r['acc'], $r['rej'], $r['result'], $r['inspector'], $r['defects']], $R),
        [['GRAND TOTAL', count($R) . ' lots', '', '', '', '', count(array_unique(array_column($R, 'sku'))) . ' designs', '', '', '', array_sum(array_column($R, 'order')), array_sum(array_column($R, 'offered')), array_sum(array_column($R, 'insp')), array_sum(array_column($R, 'acc')), array_sum(array_column($R, 'rej'))]]);
    $D = $d['defects'];
    $S['Defect Analysis'] = array_merge([['Defect category', 'Defect type', 'Critical', 'Major', 'Minor', 'Total pcs', '% of defects', 'Cumulative %', 'Most in vendor', 'Most in product']],
        array_map(fn($t) => [$t['category'], $t['type'], $t['CRITICAL'], $t['MAJOR'], $t['MINOR'], $t['total'], $t['pct'], $t['cum'], $t['top_vendor'], $t['top_product']], $D['types']),
        [[]], [['VENDOR × DEFECT CATEGORY'], array_merge(['Vendor'], $D['cats'], ['Total'])], array_map(fn($r) => array_merge([$r['name']], array_map(fn($c) => $r[$c], $D['cats']), [$r['total']]), $D['by_vendor']),
        [[]], [['PRODUCT CATEGORY × DEFECT CATEGORY'], array_merge(['Product'], $D['cats'], ['Total'])], array_map(fn($r) => array_merge([$r['name']], array_map(fn($c) => $r[$c], $D['cats']), [$r['total']]), $D['by_product']));
    return $S;
}
api('GET', 'mis/export', [...R_INT, 'client', 'vendor'], function () {
    require_once ROOT . '/app/xlsx.php';
    $d = mis_data(); $kind = (string)in_('kind', 'view');
    $stamp = $d['f']['from'] . '_to_' . $d['f']['to'];
    if ($kind === 'pdf') {
        require_once ROOT . '/app/pdf.php';
        [$pdf] = mis_pdf($d);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="JEWELSETU_Executive_' . (['week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'][(string)in_('exec')] ?? 'Summary') . '_' . $stamp . '.pdf"'); echo $pdf; exit;
    }
    $sheets = mis_sheets($d);
    if ($kind === 'view') {
        $map = ['client' => 'Client Summary', 'vendor' => 'Vendor Performance', 'team' => 'Team Productivity', 'sku' => 'SKU Register', 'defects' => 'Defect Analysis'];
        $name = $map[(string)in_('tab', 'client')] ?? 'Client Summary';
        $sheets = [$name => $sheets[$name] ?? [['No data']]];
        $file = 'QTRACK_' . str_replace(' ', '_', $name) . '_' . $stamp . '.xlsx';
    } else $file = 'QTRACK_Monthly_MIS_' . $stamp . '.xlsx';
    $title = 'JEWELSETU Q-TRACK · ' . $d['label'];
    foreach ($sheets as $n => $rows) $sheets[$n] = array_merge([[$title], []], $rows);
    $bin = xlsx_book($sheets, 2);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $file . '"'); echo $bin; exit;
});

/** Small JPEG data URI for a defect photo (keeps the PDF light). */
function mis_thumb(string $path, int $max = 640): ?string {
    $f = UPLOAD_DIR . '/' . $path; if (!is_file($f) || !function_exists('imagecreatefromstring')) return null;
    $im = @imagecreatefromstring((string)file_get_contents($f)); if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im); $k = min(1, $max / max($w, $h)); $o = imagecreatetruecolor(max(1, (int)($w * $k)), max(1, (int)($h * $k)));
    imagecopyresampled($o, $im, 0, 0, 0, 0, imagesx($o), imagesy($o), $w, $h); ob_start(); imagejpeg($o, null, 80); $b = ob_get_clean(); imagedestroy($im); imagedestroy($o);
    return 'data:image/jpeg;base64,' . base64_encode($b);
}
/** pinned (else critical) defect photos of the lots in this report, as each portal is allowed to see them */
function mis_photos(array $d, int $n = 6): array {
    $ids = array_column($d['register'], 'id'); if (!$ids) return [];
    $w = ['p.item_id IN (' . implode(',', array_map('intval', $ids)) . ')', 'COALESCE(p.archived,0)=0']; $p = []; gal_scope($w, $p);
    $rows = all('SELECT ' . gal_select() . ' ' . gal_from() . ' WHERE ' . implode(' AND ', $w) . ' ORDER BY COALESCE(p.pinned,0) DESC, p.id DESC LIMIT 60', $p);
    $rank = fn($r) => [-(int)$r['pinned'], ['CRITICAL' => 0, 'MAJOR' => 1][$r['severity'] ?? ''] ?? 2];
    usort($rows, fn($a, $b) => $rank($a) <=> $rank($b));
    $rows = array_values(array_filter($rows, fn($r) => (int)$r['pinned'] || ($r['severity'] ?? '') === 'CRITICAL')) ?: array_slice($rows, 0, $n);
    $out = []; foreach ($rows as $r) { if (count($out) >= $n) break; if ($src = mis_thumb((string)$r['path'])) $out[] = $r + ['src' => $src]; }
    return $out;
}

/** Executive Performance & Quality Summary — A4, 3–4 colourful pages (charts, findings, action plan, photos). */
function mis_pdf(array $d): array {
    require_once ROOT . '/app/charts.php';
    $k = $d['kpi']; $D = $d['defects']; $C = $d['charts'];
    $kind = ['week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'][(string)in_('exec')] ?? 'Period';
    $logo = is_file(ROOT . '/assets/img/mark-t.png') ? 'data:image/png;base64,' . base64_encode(file_get_contents(ROOT . '/assets/img/mark-t.png')) : null;
    $T = $C['trend']['rows'];
    $img = [
        'trend' => chart_lines(array_column($T, 'l'), [['name' => 'FPY %', 'color' => CH_TEAL, 'values' => array_column($T, 'fpy')], ['name' => 'Rejection %', 'color' => CH_RED, 'values' => array_column($T, 'rate')]]),
        'pareto' => chart_hbars(array_map(fn($r) => [$r['type'], $r['qty']], $C['pareto'])),
        'vendors' => chart_stack($C['vendors']),
        'outcome' => chart_donut([['Accepted', $C['outcome']['acc'], CH_TEAL], ['Repairable', $C['outcome']['repair'], CH_GOLD], ['Hard reject', $C['outcome']['hard'], CH_RED]]),
    ];
    $photos = mis_photos($d);
    $worst = $d['register']; usort($worst, fn($a, $b) => ($b['insp'] ? $b['rej'] / $b['insp'] : 0) <=> ($a['insp'] ? $a['rej'] / $a['insp'] : 0) ?: $b['rej'] <=> $a['rej']);
    $worst = array_values(array_filter(array_slice($worst, 0, 10), fn($r) => $r['rej'] > 0));
    $n = $d['notes']; $pc = fn($v) => number_format((float)$v, 2) . '%';
    $chart = fn($key, $title, $empty) => '<td class="ch"><div class="cht">' . h($title) . '</div>' . ($img[$key] ? '<img src="' . $img[$key] . '" style="width:100%">' : '<div class="che">' . h($empty) . '</div>') . '</td>';
    ob_start(); ?>
<html><head><meta charset="utf-8"><style>
@page{margin:12mm 11mm 15mm 11mm} body{font-family:DejaVu Sans,sans-serif;font-size:8.6px;color:#1d2b33}
.hd{background:#0f3d45;color:#fff;padding:10px 14px;border-bottom:3px solid #c9a24b;border-radius:8px} .hd td{color:#fff;vertical-align:middle} .hd h1{margin:0;font-size:15px;letter-spacing:.6px;color:#f3e2b5} .hd .s{color:#cfe3e0;font-size:8.5px}
.sec{background:#0f3d45;color:#fff;font-size:10.5px;font-weight:bold;text-align:center;padding:5px;border-radius:6px 6px 0 0;margin-top:12px;letter-spacing:.4px}
h2{font-size:10.5px;color:#0f3d45;border-bottom:1.5px solid #c9a24b;padding-bottom:2px;margin:12px 0 6px}
table.k{width:100%;border-collapse:separate;border-spacing:5px 0;margin-top:9px} table.k td{border-radius:8px;padding:7px 4px;text-align:center;width:20%;border:1px solid}
table.k b{display:block;font-size:17px;margin:2px 0} table.k .l{font-size:8.5px;font-weight:bold} table.k .x{font-size:7.2px;color:#55636b}
.t1{background:#e6f3f1;border-color:#9fd0c8 !important;color:#0f766e} .t2{background:#eef1f7;border-color:#c5cde0 !important;color:#3b4f7a} .t3{background:#f1edf9;border-color:#d4c9ef !important;color:#5b4a9b} .t4{background:#fdecec;border-color:#f2b8b8 !important;color:#b0303f} .t5{background:#eaf6ee;border-color:#a9dcb9 !important;color:#1d7a4b}
table.g{width:100%;border-collapse:separate;border-spacing:6px;margin-top:4px} td.ch{width:50%;border:1px solid #dde3e8;border-radius:8px;padding:6px;vertical-align:top;background:#fff} .cht{font-weight:bold;font-size:9.5px;color:#0f3d45;text-align:center;margin-bottom:3px} .che{color:#7a858c;text-align:center;padding:40px 0}
table.ap{width:100%;border-collapse:separate;border-spacing:0;border:1px solid #dde3e8;border-top:0} table.ap td{width:50%;vertical-align:top;padding:8px 10px} table.ap h3{margin:0 0 5px;font-size:9.5px;color:#0f3d45} table.ap ul{margin:0;padding-left:13px} table.ap li{margin-bottom:3px;line-height:1.45}
table.t{width:100%;border-collapse:collapse} table.t th{background:#0f3d45;color:#fff;font-size:7.4px;padding:4px;text-align:left} table.t td{border-bottom:1px solid #e6e9ee;padding:3.5px 4px;font-size:7.8px} table.t tr:nth-child(even) td{background:#f8fafb}
.n{text-align:right} .tot td{font-weight:bold;background:#f6eed9 !important} .bad{color:#b0303f;font-weight:bold} .ok{color:#1d7a4b;font-weight:bold}
.bg{display:inline-block;padding:1px 6px;border-radius:8px;font-weight:bold;font-size:7.4px} .bgr{background:#fde2e2;color:#b0303f} .bgg{background:#dff2e6;color:#1d7a4b} .bgy{background:#fbf0d4;color:#8a6510}
table.ph{width:100%;border-collapse:separate;border-spacing:6px} table.ph td{width:33%;border:1px solid #e3e7ec;border-radius:6px;padding:4px;vertical-align:top;text-align:center} table.ph img{max-width:100%;max-height:150px} .cap{font-size:7.2px;text-align:left;margin-top:3px;line-height:1.35}
.pb{page-break-before:always} .ft{position:fixed;bottom:-10mm;left:0;right:0;text-align:center;color:#6b7780;font-size:7.2px}
</style></head><body>
<?php $head = function ($sub) use ($logo, $d, $kind) { ?><div class="hd"><table width="100%"><tr><?php if ($logo): ?><td width="42"><img src="<?= $logo ?>" style="height:34px;background:#fff;border-radius:6px;padding:2px"></td><?php endif; ?>
<td><h1>EXECUTIVE PERFORMANCE &amp; QUALITY SUMMARY</h1><div class="s"><?= h($kind) ?> MIS &amp; Business Intelligence · <?= h($sub) ?></div></td><td style="text-align:right" class="s"><?= h($d['company']) ?><br><?= h($d['label']) ?><br>Generated <?= date('d M Y, h:i A') ?></td></tr></table></div><?php }; ?>
<?php $head('Overview'); ?>
<table class="k"><tr>
<td class="t1"><div class="l">QC Visits</div><b><?= num($k['visits']) ?></b><div class="x"><?= $k['days'] ?> working day(s)</div></td>
<td class="t2"><div class="l">SKUs Checked</div><b><?= num($k['designs']) ?></b><div class="x"><?= num($k['lots']) ?> QC lot(s)</div></td>
<td class="t3"><div class="l">Inspected Pcs</div><b><?= num($k['insp']) ?></b><div class="x">of <?= num($k['offered']) ?> offered</div></td>
<td class="t4"><div class="l">Rejected / Repair</div><b><?= num($k['rej']) ?></b><div class="x"><?= $pc($k['rate']) ?> rejection</div></td>
<td class="t5"><div class="l">First Pass Yield</div><b><?= $pc($k['fpy']) ?></b><div class="x"><?= $k['pass'] ?> pass · <?= $k['fail'] ?> fail · <?= $k['cond'] ?> cond.</div></td></tr></table>
<table class="g"><tr><?= $chart('trend', 'FPY % vs Rejection % Trend (by ' . $C['trend']['unit'] . ')', 'No inspections') ?><?= $chart('pareto', 'Defect Pareto — top ' . count($C['pareto']), 'No defects recorded') ?></tr>
<tr><?= $chart('vendors', 'Vendor Comparison', 'No vendors') ?><?= $chart('outcome', 'Inspection Outcome', 'No inspections') ?></tr></table>
<div class="sec">Consolidated Quality Summary &amp; Action Plan</div>
<table class="ap"><tr><td style="border-right:1px solid #e3e7ec"><h3>Auto-Generated Key Findings</h3><ul><?php foreach ($d['findings'] as $f): ?><li><?= h($f) ?></li><?php endforeach; ?></ul></td>
<td><h3>JEWELSETU Recommendations &amp; Next Action Plan</h3><?php if (!$n || !($n['issues'] || $n['recommend'] || $n['action'])): ?><p style="color:#7a858c;margin:0">No admin notes for this period.</p><?php else: ?><ul>
<?php if ($n['issues']): ?><li><b>Issues faced:</b> <?= nl2br(h($n['issues'])) ?></li><?php endif; ?><?php if ($n['recommend']): ?><li><b>Recommendations:</b> <?= nl2br(h($n['recommend'])) ?></li><?php endif; ?><?php if ($n['action']): ?><li><b>Action plan &amp; owner:</b> <?= nl2br(h($n['action'])) ?></li><?php endif; ?></ul><?php endif; ?></td></tr></table>

<div class="pb"></div><?php $head('Vendor scorecard & client summary'); ?>
<h2>VENDOR SCORECARD</h2>
<?php if (!$d['vendors']): ?><p>No inspections in this period.</p><?php else: ?>
<table class="t"><tr><th>Vendor</th><th class="n">Visits</th><th class="n">Designs</th><th class="n">Inspected</th><th class="n">Accepted</th><th class="n">Rej / repair</th><th class="n">Pass</th><th class="n">Fail</th><th class="n">Cond.</th><th class="n">Rejection</th><th class="n">FPY</th><th>Top recurring defect</th><th>Trend</th></tr>
<?php foreach ($d['vendors'] as $r): ?><tr><td><b><?= h($r['name']) ?></b></td><td class="n"><?= $r['visits'] ?></td><td class="n"><?= $r['designs'] ?></td><td class="n"><?= num($r['insp']) ?></td><td class="n"><?= num($r['acc']) ?></td><td class="n"><?= num($r['rej']) ?></td><td class="n"><?= $r['pass'] ?></td><td class="n"><?= $r['fail'] ?></td><td class="n"><?= $r['cond'] ?></td>
<td class="n"><span class="bg <?= $r['rate'] > 5 ? 'bgr' : ($r['rate'] > 2 ? 'bgy' : 'bgg') ?>"><?= $pc($r['rate']) ?></span></td><td class="n"><?= $pc($r['fpy']) ?></td><td><?= h($r['top']) ?></td><td class="<?= $r['trend'] === 'better' ? 'ok' : ($r['trend'] === 'worse' ? 'bad' : '') ?>"><?= ['better' => '▼ Improving', 'worse' => '▲ Worse', 'same' => '= Stable', 'new' => 'New'][$r['trend']] ?></td></tr><?php endforeach; ?>
<tr class="tot"><td>TOTAL</td><td class="n"><?= $k['visits'] ?></td><td class="n"><?= $k['designs'] ?></td><td class="n"><?= num($k['insp']) ?></td><td class="n"><?= num($k['acc']) ?></td><td class="n"><?= num($k['rej']) ?></td><td class="n"><?= $k['pass'] ?></td><td class="n"><?= $k['fail'] ?></td><td class="n"><?= $k['cond'] ?></td><td class="n"><?= $pc($k['rate']) ?></td><td class="n"><?= $pc($k['fpy']) ?></td><td colspan="2"></td></tr></table>
<p style="font-size:7px;color:#6b7780;margin:3px 0 0">Rejection badge: green ≤ 2% · amber ≤ 5% · red &gt; 5%. Trend compares with the previous period of the same length.</p><?php endif; ?>
<?php if (count($d['clients']) > 0 && is_internal()): ?><h2>CLIENT-WISE SUMMARY</h2>
<table class="t"><tr><th>Client</th><th class="n">Vendors</th><th class="n">QC visits</th><th class="n">Designs</th><th class="n">Offered</th><th class="n">Inspected</th><th class="n">Accepted</th><th class="n">Rej / repair</th><th class="n">Rej %</th><th class="n">FPY %</th></tr>
<?php foreach ($d['clients'] as $r): ?><tr><td><b><?= h($r['code']) ?></b> <?= h($r['name']) ?></td><td class="n"><?= $r['vendors'] ?></td><td class="n"><?= $r['visits'] ?></td><td class="n"><?= $r['designs'] ?></td><td class="n"><?= num($r['offered']) ?></td><td class="n"><?= num($r['insp']) ?></td><td class="n"><?= num($r['acc']) ?></td><td class="n"><?= num($r['rej']) ?></td><td class="n <?= $r['rate'] > 5 ? 'bad' : '' ?>"><?= number_format($r['rate'], 2) ?></td><td class="n"><?= number_format($r['fpy'], 2) ?></td></tr><?php endforeach; ?></table><?php endif; ?>
<h2>TOP DEFECTS (PARETO)</h2>
<?php if (!$D['types']): ?><p>No defects recorded in this period.</p><?php else: ?>
<table class="t"><tr><th>#</th><th>Category</th><th>Defect</th><th class="n">Critical</th><th class="n">Major</th><th class="n">Minor</th><th class="n">Total pcs</th><th class="n">%</th><th class="n">Cum %</th><th>Most in vendor</th><th>Most in product</th></tr>
<?php foreach (array_slice($D['types'], 0, 10) as $i => $t): ?><tr><td><?= $i + 1 ?></td><td><?= h($t['category']) ?></td><td><b><?= h($t['type']) ?></b></td><td class="n <?= $t['CRITICAL'] ? 'bad' : '' ?>"><?= $t['CRITICAL'] ?></td><td class="n"><?= $t['MAJOR'] ?></td><td class="n"><?= $t['MINOR'] ?></td><td class="n"><b><?= $t['total'] ?></b></td><td class="n"><?= number_format($t['pct'], 1) ?></td><td class="n"><?= number_format($t['cum'], 1) ?></td><td><?= h($t['top_vendor']) ?></td><td><?= h($t['top_product']) ?></td></tr><?php endforeach; ?></table><?php endif; ?>

<div class="pb"></div><?php $head('Summary table & critical defects'); ?>
<h2>SUMMARY TABLE — DESIGNS WITH HIGHEST REJECTION</h2>
<?php if (!$worst): ?><p>No rejected / repair pieces in this period. 🎉</p><?php else: ?>
<table class="t"><tr><th>Date</th><th>Vendor</th><th>PO</th><th>Design / SKU</th><th>Product</th><th class="n">Inspected</th><th class="n">Accepted</th><th class="n">Rej / repair</th><th class="n">Rej %</th><th>Result</th><th>Defects</th></tr>
<?php foreach ($worst as $r): ?><tr><td style="white-space:nowrap"><?= fdate($r['d'], 'd M') ?></td><td><?= h($r['vendor']) ?></td><td><?= h($r['po']) ?></td><td><b><?= h($r['sku']) ?></b><?= $r['lot'] > 1 ? ' · lot ' . $r['lot'] : '' ?></td><td><?= h($r['product']) ?></td><td class="n"><?= num($r['insp']) ?></td><td class="n"><?= num($r['acc']) ?></td><td class="n bad"><?= num($r['rej']) ?></td>
<td class="n"><?= $r['insp'] ? number_format($r['rej'] * 100 / $r['insp'], 1) : '—' ?></td><td><?= h((string)$r['result']) ?></td><td style="font-size:7px"><?= h($r['defects'] ?: '—') ?></td></tr><?php endforeach; ?></table><?php endif; ?>
<h2>CRITICAL DEFECT PHOTOS<?= $photos && (int)$photos[0]['pinned'] ? ' (PINNED BY JEWELSETU)' : '' ?></h2>
<?php if (!$photos): ?><p style="color:#7a858c">No pinned or critical defect photos for this period.</p><?php else: ?>
<table class="ph"><?php foreach (array_chunk($photos, 3) as $row): ?><tr><?php foreach ($row as $ph): ?><td><img src="<?= $ph['src'] ?>"><div class="cap"><b><?= h($ph['sku']) ?></b> · <?= h($ph['vendor_name']) ?><br><?= h($ph['defect_type'] ?: ($ph['category'] ?: 'Defect')) ?><?= $ph['severity'] ? ' · <span class="bg ' . ($ph['severity'] === 'CRITICAL' ? 'bgr' : 'bgy') . '">' . h($ph['severity']) . '</span>' : '' ?><?= $ph['remark'] ? '<br>' . h($ph['remark']) : '' ?></div></td><?php endforeach; ?><?php for ($i = count($row); $i < 3; $i++): ?><td style="border:0"></td><?php endfor; ?></tr><?php endforeach; ?></table><?php endif; ?>
<p style="margin-top:10px;color:#6b7780;font-size:7.2px">QC visit = unique date + vendor + client + inspector. Rejection % = rejected / repair pcs ÷ inspected pcs. First pass yield = accepted ÷ inspected on first-time lots (no re-inspection, not returned). Hard reject = rejected pcs on lots finally judged FAIL; repairable = other rejected / repair pcs. Full SKU register and defect matrix: MIS workbook (Excel).</p>
<div class="ft"><?= h($d['company']) ?> · Confidential — prepared for <?= role() === 'vendor' ? 'vendor' : 'client' ?> review</div>
</body></html>
<?php
    $html = ob_get_clean();
    $dp = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
    $dp->loadHtml($html); $dp->setPaper('A4', 'portrait'); $dp->render();
    $dp->getCanvas()->page_text(530, 818, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 7, [0.42, 0.47, 0.5]);
    return [$dp->output()];
}
