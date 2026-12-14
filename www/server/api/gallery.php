<?php
/* ---------- Issues / Defect gallery (Admin, Client, Vendor) + 30-day review & cleanup ---------- */

const GAL_SEV = ['CRITICAL', 'MAJOR', 'MINOR'];
const GAL_VIS = ['ALL' => 'Client + Vendor', 'CLIENT' => 'Client only', 'VENDOR' => 'Vendor only', 'INTERNAL' => 'Internal only'];
const GAL_DAYS = 30;

/** category / severity fall back to the design's worst logged defect when the photo itself is not tagged */
function gal_select(): string {
    $worst = "(SELECT %s FROM item_defects d WHERE d.item_id=p.item_id ORDER BY CASE d.severity WHEN 'CRITICAL' THEN 0 WHEN 'MAJOR' THEN 1 ELSE 2 END, d.qty DESC LIMIT 1)";
    return "p.id, p.item_id, p.path, p.remark, p.created_at, p.kind, p.visibility, COALESCE(p.pinned,0) pinned, COALESCE(p.archived,0) archived,
        COALESCE(p.category, " . sprintf($worst, 'd.category') . ") category, COALESCE(p.severity, " . sprintf($worst, 'd.severity') . ") severity,
        (SELECT d.type FROM item_defects d WHERE d.item_id=p.item_id ORDER BY d.qty DESC LIMIT 1) defect_type,
        i.sku, i.status item_status, i.final_result, i.report_no, i.inspected_qty, i.rejected_qty, j.id job_id, COALESCE(j.job_no, j.req_no) job_no, j.po_no,
        c.code client_code, c.name client_name, j.client_id, v.name vendor_name, j.vendor_id, u.name inspector, u.emp_code insp_code";
}
function gal_from(): string {
    return "FROM item_photos p JOIN qc_items i ON i.id=p.item_id JOIN qc_jobs j ON j.id=i.job_id JOIN clients c ON c.id=j.client_id JOIN vendors v ON v.id=j.vendor_id
        LEFT JOIN users u ON u.id=COALESCE(i.inspected_by, j.inspector_id)";
}
/** role scope: clients / vendors see only their own, approved, and only what Admin made visible to them */
function gal_scope(array &$w, array &$p): void {
    $u = user(); $r = $u['role'];
    $w[] = "p.kind='defect'";
    if ($r === 'client') { $w[] = 'j.client_id=?'; $p[] = (int)$u['client_id']; $w[] = "i.status='APPROVED'"; $w[] = "COALESCE(p.visibility,'ALL') IN ('ALL','CLIENT')"; }
    elseif ($r === 'vendor') { $w[] = 'j.vendor_id=?'; $p[] = (int)$u['vendor_id']; $w[] = "i.status='APPROVED'"; $w[] = "COALESCE(p.visibility,'ALL') IN ('ALL','VENDOR')"; }
    elseif ($r === 'inspector') { $w[] = '(j.inspector_id=? OR j.inspector2_id=?)'; $p[] = $u['id']; $p[] = $u['id']; }
}

api('GET', 'gallery', R_ALL, function () {
    $w = []; $p = []; gal_scope($w, $p);
    $int = is_internal();
    foreach (['client' => 'j.client_id', 'vendor' => 'j.vendor_id', 'insp' => 'COALESCE(i.inspected_by, j.inspector_id)'] as $k => $c) if ($v = (int)in_($k, 0)) { $w[] = "$c=?"; $p[] = $v; }
    if ($q = trim((string)in_('q'))) { $w[] = '(j.po_no LIKE ? OR i.sku LIKE ? OR j.job_no LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
    if (($s = (string)in_('sev')) && in_array($s, GAL_SEV, true)) { $w[] = "COALESCE(p.severity, (SELECT d.severity FROM item_defects d WHERE d.item_id=p.item_id ORDER BY CASE d.severity WHEN 'CRITICAL' THEN 0 WHEN 'MAJOR' THEN 1 ELSE 2 END LIMIT 1))=?"; $p[] = $s; }
    if ($cat = trim((string)in_('cat'))) { $w[] = "COALESCE(p.category, (SELECT d.category FROM item_defects d WHERE d.item_id=p.item_id ORDER BY d.qty DESC LIMIT 1))=?"; $p[] = $cat; }
    if ($int && ($vis = (string)in_('vis')) && isset(GAL_VIS[$vis])) { $w[] = "COALESCE(p.visibility,'ALL')=?"; $p[] = $vis; }
    if ($int && in_('pinned')) $w[] = 'COALESCE(p.pinned,0)=1';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)in_('from'))) { $w[] = 'p.created_at>=?'; $p[] = in_('from') . ' 00:00:00'; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)in_('to'))) { $w[] = 'p.created_at<=?'; $p[] = in_('to') . ' 23:59:59'; }
    // the gallery shows the last 30 days + pinned photos; older ones are reviewed in the cleanup summary
    if (!in_('old')) { $w[] = '(COALESCE(p.pinned,0)=1 OR p.created_at>=?)'; $p[] = date('Y-m-d', strtotime('-' . GAL_DAYS . ' days')) . ' 00:00:00'; }
    $w[] = 'COALESCE(p.archived,0)=0';
    $where = implode(' AND ', $w); $per = 48; $page = max(1, (int)in_('page', 1));
    $total = (int)val("SELECT COUNT(*) " . gal_from() . " WHERE $where", $p);
    $rows = all("SELECT " . gal_select() . ' ' . gal_from() . " WHERE $where ORDER BY COALESCE(p.pinned,0) DESC, p.created_at DESC, p.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
    if (!$int) foreach ($rows as &$r) unset($r['visibility'], $r['pinned']);
    $opt = []; if ($page === 1) {
        $cw = []; $cp = []; gal_scope($cw, $cp);
        $opt = ['categories' => array_column(all('SELECT DISTINCT d.category FROM item_defects d WHERE d.category IS NOT NULL ORDER BY d.category'), 'category'),
            'clients' => $int ? all("SELECT id, code, name FROM clients WHERE status='ACTIVE' ORDER BY code") : [],
            'vendors' => role() === 'vendor' ? [] : (role() === 'client' ? all('SELECT v.id, v.name FROM client_vendor m JOIN vendors v ON v.id=m.vendor_id WHERE m.client_id=? ORDER BY v.name', [user()['client_id']]) : all("SELECT id, name FROM vendors WHERE status='ACTIVE' ORDER BY name")),
            'inspectors' => $int ? all("SELECT id, name, emp_code FROM users WHERE role='inspector' AND status='ACTIVE' ORDER BY name") : []];
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'days' => GAL_DAYS, 'manage' => is_role('super_admin', 'qc_manager'),
        'cleanup' => is_role('super_admin'), 'vis' => GAL_VIS] + $opt;
});

/** Admin / QC Manager: visibility, pin (keep), category / severity tag — one or many photos. */
api('POST', 'gallery/set', ['super_admin', 'qc_manager'], function () {
    $ids = array_values(array_filter(array_map('intval', (array)in_('ids', [])))); if (!$ids) fail('Select at least one photo.');
    $d = [];
    if (($v = (string)in_('visibility')) !== '') { if (!isset(GAL_VIS[$v])) fail('Bad visibility'); $d['visibility'] = $v; }
    if (in_('pinned') !== null && in_('pinned') !== '') $d['pinned'] = in_('pinned') ? 1 : 0;
    if (($s = (string)in_('severity')) !== '') { if (!in_array($s, GAL_SEV, true)) fail('Bad severity'); $d['severity'] = $s; }
    if (($c = trim((string)in_('category'))) !== '') $d['category'] = mb_substr($c, 0, 120);
    if (!$d) fail('Nothing to change.');
    foreach (array_chunk($ids, 200) as $ch) update('item_photos', $d, 'id IN (' . implode(',', $ch) . ") AND kind='defect'", []);
    audit('gallery', $ids[0], 'GALLERY_SET', implode(',', array_keys($d)), null, count($ids) . ' photo(s): ' . json_encode($d));
    return ['ok' => true, 'message' => count($ids) . ' photo(s) updated.'];
});

/** 30-day review: one summary of everything not pinned and older than 30 days (no per-photo popups). */
function gal_old_where(): array {
    return ["p.kind='defect' AND COALESCE(p.pinned,0)=0 AND COALESCE(p.archived,0)=0 AND p.created_at<?", [date('Y-m-d', strtotime('-' . GAL_DAYS . ' days')) . ' 00:00:00']];
}
api('GET', 'gallery/cleanup', ['super_admin', 'qc_manager'], function () {
    [$w, $p] = gal_old_where();
    $rows = all("SELECT p.id, p.path, i.status item_status, i.locked, i.pdf_path, c.code client_code, v.name vendor_name, p.created_at " . gal_from() . " WHERE $w ORDER BY p.created_at", $p);
    $bytes = 0; $by = []; $safe = 0;
    foreach ($rows as $r) {
        $f = UPLOAD_DIR . '/' . $r['path']; $sz = is_file($f) ? filesize($f) : 0; $bytes += $sz;
        $k = $r['client_code'] . ' · ' . $r['vendor_name']; $by[$k] = ($by[$k] ?? 0) + 1;
        if ($r['item_status'] === 'APPROVED' && (int)$r['locked'] && $r['pdf_path'] && is_file(UPLOAD_DIR . '/' . $r['pdf_path'])) $safe++;
    }
    arsort($by);
    return ['count' => count($rows), 'approved' => $safe, 'open' => count($rows) - $safe, 'mb' => round($bytes / 1048576, 1), 'oldest' => $rows[0]['created_at'] ?? null,
        'by' => array_slice(array_map(fn($k, $n) => ['k' => $k, 'n' => $n], array_keys($by), $by), 0, 15), 'sample' => array_slice(array_map(fn($r) => ['id' => $r['id'], 'path' => $r['path']], $rows), 0, 18),
        'days' => GAL_DAYS, 'can_delete' => is_role('super_admin')];
});
/** Super Admin only, after the summary: delete old, un-pinned photos of APPROVED designs (their locked PDF reports already hold the photos); others are only archived from the gallery. */
api('POST', 'gallery/cleanup', ['super_admin'], function () {
    if (strtoupper(trim((string)in_('confirm'))) !== 'CLEAN') fail('Type CLEAN to confirm.');
    @set_time_limit(300);
    [$w, $p] = gal_old_where();
    $rows = all("SELECT p.id, p.path, i.status item_status, i.locked, i.pdf_path " . gal_from() . " WHERE $w", $p);
    $del = 0; $arc = 0; $freed = 0;
    foreach ($rows as $r) {
        // delete only when the design's locked PDF report is saved on disk (it already carries the photos)
        if ($r['item_status'] === 'APPROVED' && (int)$r['locked'] && $r['pdf_path'] && is_file(UPLOAD_DIR . '/' . $r['pdf_path'])) {
            $f = UPLOAD_DIR . '/' . $r['path']; if (is_file($f)) { $freed += filesize($f); @unlink($f); }
            q('DELETE FROM item_photos WHERE id=?', [$r['id']]); $del++;
        } else { q('UPDATE item_photos SET archived=1 WHERE id=?', [$r['id']]); $arc++; }
    }
    audit('gallery', 0, 'GALLERY_CLEANUP', 'photos', null, "$del deleted, $arc archived, " . round($freed / 1048576, 1) . ' MB freed');
    return ['ok' => true, 'message' => "$del old photo(s) deleted (" . round($freed / 1048576, 1) . " MB freed)" . ($arc ? ", $arc kept (no saved locked report yet) and only hidden from the gallery" : '') . '.'];
});
