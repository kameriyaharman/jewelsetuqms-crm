<?php
/* ---------- auth, session, shared lookups, files ---------- */

function me_payload(): array {
    $u = user();
    if (!$u) return ['auth' => false, 'csrf' => csrf_token()];
    $org = match ($u['role']) {
        'client' => val('SELECT name FROM clients WHERE id=?', [$u['client_id']]),
        'vendor' => val('SELECT name FROM vendors WHERE id=?', [$u['vendor_id']]),
        default => 'JEWELSETU HQ' };
    $flags = []; foreach (['enable_vendor_qc_request', 'enable_client_qc_request', 'require_defect_photo', 'gps_on_inspection_start', 'allow_job_split', 'block_qty_mismatch', 'qc_manager_role', 'inspector_new_job', 'inspector_edit_after_submit', 'lock_inspected_quantity', 'import_one_job_per_design'] as $k) $flags[$k] = flag($k);
    return ['auth' => true, 'csrf' => csrf_token(), 'demo' => $GLOBALS['CFG']['seed_demo'], 'flags' => $flags, 'counts' => nav_counts(),
        'user' => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'role_label' => ROLES[$u['role']], 'emp_code' => $u['emp_code'], 'email' => $u['email'],
            'client_id' => $u['client_id'] ? (int)$u['client_id'] : null, 'vendor_id' => $u['vendor_id'] ? (int)$u['vendor_id'] : null, 'org' => $org, 'location' => $u['location'], 'phone' => $u['phone'], 'photo' => !empty($u['photo']) ? url('file', ['p' => $u['photo']]) : null]];
}
function nav_counts(): array {
    $u = user(); $r = $u['role']; $c = ['unread' => (int)val('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0', [$u['id']])];
    if (in_array($r, R_INT, true)) { $c['requests'] = (int)val("SELECT COUNT(*) FROM qc_jobs WHERE status='REQUESTED'"); $c['review'] = (int)val("SELECT COUNT(*) FROM qc_items WHERE status IN ('SUBMITTED','UNDER_REVIEW')"); }
    if ($r === 'client') $c['approvals'] = (int)val("SELECT COUNT(*) FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE j.client_id=? AND (i.concession_status='PENDING' OR (i.hold_status='PENDING' AND i.hold_for='client'))", [$u['client_id']]);
    if ($r === 'vendor') $c['approvals'] = (int)val("SELECT COUNT(*) FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE j.vendor_id=? AND i.hold_status='PENDING' AND i.hold_for='vendor'", [$u['vendor_id']]);
    if (in_array($r, R_TEAM, true)) { try { $c['chat'] = chat_unread_total(); $c['tasks'] = (int)val("SELECT COUNT(*) FROM tasks WHERE assignee_id=? AND status<>'COMPLETED' AND (due_date IS NULL OR due_date<=?)", [$u['id'], today()]);
        $c['overdue'] = (int)val("SELECT COUNT(*) FROM tasks WHERE assignee_id=? AND status<>'COMPLETED' AND due_date<?", [$u['id'], today()]); } catch (Throwable $e) {} }
    if (in_array($r, ['super_admin', 'qc_manager'], true)) $c['approvals'] = (int)val("SELECT COUNT(*) FROM qc_items WHERE concession_status='PENDING' OR hold_status='PENDING'");
    return $c;
}

api('GET', 'me', null, fn() => me_payload());

api('POST', 'auth/login', null, function () {
    $id = trim((string)in_('login')); $pw = (string)in_('password');
    $u = one('SELECT * FROM users WHERE (LOWER(email)=LOWER(?) OR UPPER(emp_code)=UPPER(?)) AND status=?', [$id, $id, 'ACTIVE']);
    if (!$u || !password_verify($pw, $u['password_hash'])) fail('Invalid credentials or inactive account.', 401);
    session_regenerate_id(true); $_SESSION['uid'] = $u['id']; unset($_SESSION['csrf']);
    q('UPDATE users SET last_login=? WHERE id=?', [now(), $u['id']]);
    return me_payload();
});
api('POST', 'auth/logout', null, function () { $_SESSION = []; session_destroy(); return ['ok' => true]; });

api('GET', 'notifications', R_ALL, function () {
    $uid = user()['id'];
    $list = all('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 500', [$uid]);
    q('UPDATE notifications SET is_read=1 WHERE user_id=?', [$uid]);
    $ret = [];
    if (role() === 'inspector') $ret = all("SELECT i.id, i.sku, i.return_reason, i.return_sections, j.job_no FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND i.status='RETURNED'", [$uid, $uid]);
    return ['items' => $list, 'returned' => $ret];
});

/** Profile photo: any logged-in user sets / removes their own (Super Admin also for a team member). */
api('POST', 'profile/photo', R_ALL, function () {
    $uid = (int)user()['id']; if (is_role('super_admin') && (int)in_('user_id')) $uid = (int)in_('user_id');
    $old = val('SELECT photo FROM users WHERE id=?', [$uid]);
    if (in_('remove')) { q('UPDATE users SET photo=NULL WHERE id=?', [$uid]); return ['ok' => true, 'message' => 'Photo removed.', 'photo' => null]; }
    $f = $_FILES['file'] ?? null; if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Choose a photo (JPG / PNG).');
    if ($f['size'] > 5 * 1024 * 1024) fail('Photo must be under 5 MB.');
    $s = save_upload($f, 'avatars', ['jpg', 'jpeg', 'png', 'webp']); if (!$s) fail('Only JPG / PNG / WEBP photos are allowed.');
    q('UPDATE users SET photo=? WHERE id=?', [$s['path'], $uid]); audit('user', $uid, 'EDIT', 'photo', $old, $s['path']);
    return ['ok' => true, 'message' => 'Profile photo updated.', 'photo' => url('file', ['p' => $s['path']])];
});
api('GET', 'profile', R_ALL, function () {
    $u = user(); $o = ['user' => me_payload()['user']];
    if ($u['vendor_id']) { $o['vendor'] = one('SELECT * FROM vendors WHERE id=?', [$u['vendor_id']]);
        $o['vendor']['clients'] = array_column(all('SELECT c.code FROM client_vendor m JOIN clients c ON c.id=m.client_id WHERE m.vendor_id=?', [$u['vendor_id']]), 'code'); }
    if ($u['client_id']) $o['client'] = one('SELECT * FROM clients WHERE id=?', [$u['client_id']]);
    if ($u['role'] === 'inspector') $o['kpi'] = inspector_kpis((int)$u['id']);
    return $o;
});
api('POST', 'profile/password', R_ALL, function () {
    $u = user();
    if (!password_verify((string)in_('current'), $u['password_hash'])) fail('Current password is wrong.');
    if (strlen((string)in_('new')) < 6) fail('New password must be at least 6 characters.');
    update('users', pw_fields((string)in_('new')), 'id=?', [$u['id']]);
    return ['ok' => true, 'message' => 'Password changed.'];
});

/** dropdown data, scoped to the caller */
api('GET', 'options', R_ALL, function () {
    $u = user(); $r = $u['role'];
    if ($r === 'vendor') $clients = all("SELECT c.id, c.code, c.name FROM clients c JOIN client_vendor m ON m.client_id=c.id WHERE m.vendor_id=? AND c.status='ACTIVE' ORDER BY c.code", [$u['vendor_id']]);
    elseif ($r === 'client') $clients = all('SELECT id, code, name FROM clients WHERE id=?', [$u['client_id']]);
    else $clients = all('SELECT id, code, name, status FROM clients ORDER BY code');
    if ($r === 'client') $vendors = all("SELECT v.id, v.name, v.code, v.location FROM vendors v JOIN client_vendor m ON m.vendor_id=v.id WHERE m.client_id=? ORDER BY v.name", [$u['client_id']]);
    elseif ($r === 'vendor') $vendors = all('SELECT id, name, code, location FROM vendors WHERE id=?', [$u['vendor_id']]);
    else $vendors = all('SELECT id, name, code, location, status FROM vendors ORDER BY name');
    $o = ['clients' => $clients, 'vendors' => $vendors,
        'mapping' => array_map(fn($m) => ['client_id' => (int)$m['client_id'], 'vendor_id' => (int)$m['vendor_id']], all('SELECT * FROM client_vendor')),
        'categories' => array_column(all('SELECT name FROM product_categories ORDER BY name'), 'name'),
        'qc_types' => array_column(all('SELECT name FROM qc_types ORDER BY id'), 'name')];
    if (in_array($r, R_INT, true)) { $o['inspectors'] = opt_list(user_opts('inspector')); $o['managers'] = mgr_on() ? opt_list(user_opts('qc_manager')) : []; $o['mgr_on'] = mgr_on(); }
    return $o;
});
function opt_list(array $kv): array { $o = []; foreach ($kv as $k => $v) $o[] = ['id' => (int)$k, 'label' => $v]; return $o; }

/* ---------- binary downloads (session-authenticated) ---------- */
api('GET', 'file', R_ALL, function () {
    $p = (string)in_('p');
    if (!preg_match('#^[a-z0-9_\-/]+\.[a-z0-9]+$#i', $p) || str_contains($p, '..')) fail('Not found', 404);
    $full = UPLOAD_DIR . '/' . $p;
    if (!is_file($full)) fail('Not found', 404);
    $job = one('SELECT j.* FROM attachments a JOIN qc_jobs j ON j.id=a.job_id WHERE a.path=?', [$p])
        ?? one('SELECT j.* FROM item_photos ph JOIN qc_items i ON i.id=ph.item_id JOIN qc_jobs j ON j.id=i.job_id WHERE ph.path=?', [$p]);
    if ($job && !can_see_job($job)) {
        $alt = array_merge(all('SELECT DISTINCT j.* FROM item_photos ph JOIN qc_items i ON i.id=ph.item_id JOIN qc_jobs j ON j.id=i.job_id WHERE ph.path=? LIMIT 50', [$p]), all('SELECT DISTINCT j.* FROM attachments a JOIN qc_jobs j ON j.id=a.job_id WHERE a.path=? LIMIT 50', [$p]));
        $vis = null; foreach ($alt as $aj) if (can_see_job($aj)) { $vis = $aj; break; }
        if (!$vis) fail('Forbidden', 403); $job = $vis;
    }
    $mine = str_starts_with($p, 'imports/img/') && in_array($p, array_column($_SESSION['import']['rows'] ?? [], 'img'), true);
    $man = null;
    if (str_starts_with($p, 'manuals/')) { [$w, $mp] = manual_scope_sql(); $man = one("SELECT m.file_name FROM manuals m WHERE m.path=? AND $w", array_merge([$p], $mp)); if (!$man) fail('Forbidden', 403); }
    $avatar = str_starts_with($p, 'avatars/');   // profile photos: visible to any logged-in user
    $team = false;
    if (str_starts_with($p, 'chat/')) { $ch = one('SELECT c.* FROM chat_messages m JOIN chat_channels c ON c.id=m.channel_id WHERE m.file_path=?', [$p]); if (!$ch || !chat_can($ch)) fail('Forbidden', 403); $team = true; }
    if (str_starts_with($p, 'podocs/')) { $pd = one('SELECT * FROM po_docs WHERE path=?', [$p]); if (!$pd || !po_docs_can((int)$pd['client_id'], $pd['vendor_id'] ? (int)$pd['vendor_id'] : null, $pd['po_no'])) fail('Forbidden', 403); $team = true; }
    if (str_starts_with($p, 'tasks/')) { $tk = one('SELECT t.* FROM task_activity a JOIN tasks t ON t.id=a.task_id WHERE a.file_path=?', [$p]); if (!$tk || !task_visible($tk)) fail('Forbidden', 403); $team = true; }
    if (!$job && !is_internal() && !$mine && !$man && !$avatar && !$team) fail('Forbidden', 403);
    $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'csv' => 'text/csv', 'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword'][strtolower(pathinfo($full, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime); header('Cache-Control: private, max-age=86400');
    if (in_('dl')) header('Content-Disposition: attachment; filename="' . str_replace('"', '', $man['file_name'] ?? basename($full)) . '"');
    readfile($full); exit;
});

api('GET', 'pdf', R_ALL, function () {
    require_once ROOT . '/app/pdf.php';
    if ($iid = (int)in_('item')) {
        $it = one('SELECT * FROM qc_items WHERE id=?', [$iid]); $job = $it ? job_load((int)$it['job_id']) : null;
        if (!$job || !can_see_job($job)) fail('Not found', 404);
        if (!is_internal() && $it['status'] !== 'APPROVED') fail('Report not published yet', 403);
        $stored = $it['pdf_path'] ? UPLOAD_DIR . '/' . $it['pdf_path'] : null;
        if ($it['locked'] && $stored && is_file($stored)) { $pdf = file_get_contents($stored); $name = basename($stored); }
        else [$pdf, $name] = item_pdf($iid, (bool)$it['locked']);
    } elseif ($jid = (int)in_('job')) {
        $job = job_load($jid);
        if (!$job || !can_see_job($job)) fail('Not found', 404);
        $pub = in_array($job['status'], ['EMAILED', 'CLOSED', 'APPROVED'], true);
        if (!is_internal() && !$pub) fail('Report not published yet', 403);
        $stored = $job['po_pdf'] ? UPLOAD_DIR . '/' . $job['po_pdf'] : null;
        if ($stored && is_file($stored) && !in_('fresh')) { $pdf = file_get_contents($stored); $name = basename($stored); }
        else [$pdf, $name] = job_pdf($jid, $pub);
    } elseif (in_('items') || in_('visit_vendor')) {
        // Option B: chosen designs merged · Option C: vendor + date visit report
        $done = is_internal() ? ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'] : ['APPROVED'];
        if (in_('items')) {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)in_('items'))))));
            if (count($ids) < 1 || count($ids) > 200) fail('Choose between 1 and 200 designs.');
            $rows = all('SELECT id, job_id, status FROM qc_items WHERE id IN (' . implode(',', $ids) . ')');
            $mode = 'MULTI-DESIGN CUSTOM REPORT'; $tag = 'CUSTOM-' . date('ymd-Hi');
        } else {
            $vid = (int)in_('visit_vendor'); $date = (string)in_('date'); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('Choose a date.');
            $cid = (int)in_('client');
            $rows = all('SELECT i.id, i.job_id, i.status FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE j.vendor_id=? AND i.insp_date=?' . ($cid ? ' AND j.client_id=' . $cid : ''), [$vid, $date]);
            $mode = 'VENDOR VISIT REPORT · ' . date('d-M-Y', strtotime($date)); $tag = 'VISIT-' . date('dmY', strtotime($date));
        }
        $rows = array_values(array_filter($rows, fn($r) => in_array($r['status'], $done, true)));
        $ok = []; $clients = [];
        foreach ($rows as $r) { $jb = job_load((int)$r['job_id']); if ($jb && can_see_job($jb)) { $ok[] = (int)$r['id']; $clients[$jb['client_id']] = 1; } }
        if (!$ok) fail(is_internal() ? 'No submitted / approved designs found for this selection.' : 'No approved reports found for this selection.', 404);
        if (count($clients) > 1) fail('Choose designs of one client only — each client gets its own branded report.');
        $j0 = job_load((int)one('SELECT job_id FROM qc_items WHERE id=?', [$ok[0]])['job_id']);
        $no = 'JS/' . date('Y') . '/' . date('m') . '/' . strtoupper($j0['client_code']) . '_' . vendor_short($j0) . '/' . $tag;
        [$pdf, $name] = job_pdf((int)$j0['id'], false, $ok, ['no' => $no, 'mode' => $mode, 'state' => count($ok) . ' DESIGN' . (count($ok) > 1 ? 'S' : '') . ' · GENERATED ' . strtoupper(date('d-M-Y h:i A'))]);
    } elseif ($old = (string)in_('file')) {
        if (!preg_match('#^reports/[A-Za-z0-9_\-]+\.pdf$#', $old) || !is_internal()) fail('Not found', 404);
        $pdf = (string)@file_get_contents(UPLOAD_DIR . '/' . $old); $name = basename($old);
    } else fail('Bad request', 400);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (in_('dl') ? 'attachment' : 'inline') . '; filename="' . $name . '"');
    echo $pdf; exit;
});
