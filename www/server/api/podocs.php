<?php
/* ---------- Optional PO-wise vendor spec sheet / PO copy (client + vendor + PO no.) ---------- */

const PO_DOC_EXT = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'xls', 'csv', 'doc', 'docx'];

/** Documents for one PO (vendor-specific ones + ones attached for the PO without a vendor). */
function po_docs(int $clientId, ?int $vendorId, string $po): array {
    if ($po === '') return [];
    return all("SELECT d.id, d.path, d.name, d.note, d.created_at, u.name by_name FROM po_docs d LEFT JOIN users u ON u.id=d.created_by
        WHERE d.client_id=? AND d.po_no=? AND (d.vendor_id IS NULL OR d.vendor_id=?) ORDER BY d.id", [$clientId, $po, (int)$vendorId]);
}
/** May the current user see documents of this PO? Internal staff, or an inspector with a job on it. */
function po_docs_can(int $clientId, ?int $vendorId, string $po): bool {
    if (is_internal()) return true;
    $u = user(); if (($u['role'] ?? '') !== 'inspector') return false;
    $w = 'client_id=? AND po_no=? AND (inspector_id=? OR inspector2_id=?)'; $p = [$clientId, $po, $u['id'], $u['id']];
    if ($vendorId) { $w .= ' AND vendor_id=?'; $p[] = $vendorId; }
    return (bool)val("SELECT id FROM qc_jobs WHERE $w LIMIT 1", $p);
}
/** Save uploaded files (+ optional note) against a PO; returns number of rows added. */
function po_docs_add(int $clientId, ?int $vendorId, string $po, array $files, string $note): int {
    $n = 0;
    foreach ($files as $f) if ($s = save_upload($f, 'podocs', PO_DOC_EXT)) {
        insert('po_docs', ['client_id' => $clientId, 'vendor_id' => $vendorId ?: null, 'po_no' => $po, 'path' => $s['path'], 'name' => $s['name'], 'note' => $note ?: null, 'created_by' => user()['id'] ?? null, 'created_at' => now()]); $n++; }
    if (!$n && $note !== '') { insert('po_docs', ['client_id' => $clientId, 'vendor_id' => $vendorId ?: null, 'po_no' => $po, 'note' => $note, 'created_by' => user()['id'] ?? null, 'created_at' => now()]); $n++; }
    return $n;
}

api('GET', 'po-docs', ['super_admin', 'back_office', 'qc_manager', 'inspector'], function () {
    $c = (int)in_('client'); $v = (int)in_('vendor') ?: null; $po = trim((string)in_('po'));
    if ($j = (int)in_('job')) { $job = one('SELECT client_id, vendor_id, po_no FROM qc_jobs WHERE id=?', [$j]); if (!$job) fail('Job not found', 404); [$c, $v, $po] = [(int)$job['client_id'], (int)$job['vendor_id'], $job['po_no']]; }
    if (!po_docs_can($c, $v, $po)) fail('Forbidden', 403);
    return ['docs' => po_docs($c, $v, $po), 'client_id' => $c, 'vendor_id' => $v, 'po_no' => $po, 'can_edit' => is_role('super_admin', 'back_office', 'qc_manager')];
});

api('POST', 'po-docs/add', ['super_admin', 'back_office', 'qc_manager'], function () {
    $c = (int)in_('client_id'); $v = (int)in_('vendor_id') ?: null; $po = trim((string)in_('po_no'));
    if (!$c || $po === '') fail('Client and PO no. are required.');
    $n = po_docs_add($c, $v, $po, files_array('files'), trim((string)in_('note')));
    if (!$n) fail('Attach a file (PDF / Excel / image) or write a note.');
    audit('po', $c, 'PO_DOC_ADD', 'po_no', null, $po);
    return ['ok' => true, 'message' => "$n document(s) attached to PO $po.", 'docs' => po_docs($c, $v, $po)];
});

api('POST', 'po-docs/delete', ['super_admin', 'back_office', 'qc_manager'], function () {
    $d = one('SELECT * FROM po_docs WHERE id=?', [(int)in_('id')]); if (!$d) fail('Not found', 404);
    q('DELETE FROM po_docs WHERE id=?', [$d['id']]);
    audit('po', (int)$d['client_id'], 'PO_DOC_DELETE', 'po_no', $d['name'], $d['po_no']);
    return ['ok' => true];
});
