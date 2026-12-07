<?php
/* ---------- Task engine: QC-linked + general tasks, activity thread, workload, person 360 ---------- */

const TASK_STATUS = ['PENDING' => 'Pending', 'IN_PROGRESS' => 'In Progress', 'ON_HOLD' => 'On Hold', 'COMPLETED' => 'Completed'];
const TASK_PRI = ['HIGH' => 'High', 'MEDIUM' => 'Medium', 'LOW' => 'Low'];

/** Task types and the extra fields each one asks for (rendered dynamically by the form). */
function task_types(): array {
    return [
        'QC_FOLLOWUP' => ['label' => 'QC Follow-up', 'job' => true, 'fields' => [
            ['k' => 'checkpoint', 'l' => 'What to follow up', 't' => 'text', 'ph' => 'e.g. Re-check plating thickness on rejected pcs'],
            ['k' => 'recheck_qty', 'l' => 'Qty to re-check', 't' => 'number'],
            ['k' => 'revisit_date', 'l' => 'Re-visit date', 't' => 'date']]],
        'CAPA' => ['label' => 'CAPA (Corrective / Preventive)', 'job' => true, 'fields' => [
            ['k' => 'issue', 'l' => 'Issue / failure observed', 't' => 'text'],
            ['k' => 'root_cause', 'l' => 'Root cause', 't' => 'textarea'],
            ['k' => 'corrective', 'l' => 'Corrective action', 't' => 'textarea'],
            ['k' => 'preventive', 'l' => 'Preventive action', 't' => 'textarea'],
            ['k' => 'verify_date', 'l' => 'Effectiveness check date', 't' => 'date']]],
        'MANUAL_CHECK' => ['label' => 'Manual Check / Review', 'job' => true, 'fields' => [
            ['k' => 'check_type', 'l' => 'Check type', 't' => 'select', 'o' => ['Visual', 'Weight', 'Dimension', 'XRF / Purity', 'Plating', 'Packing', 'Document review']],
            ['k' => 'qty', 'l' => 'Qty to check', 't' => 'number']]],
        'SAMPLE_PICKUP' => ['label' => 'Sample Pickup', 'job' => false, 'fields' => [
            ['k' => 'sample_count', 'l' => 'Sample count', 't' => 'number'],
            ['k' => 'sample_ref', 'l' => 'Sample / style reference', 't' => 'text'],
            ['k' => 'pickup_from', 'l' => 'Pickup address', 't' => 'text'],
            ['k' => 'deliver_to', 'l' => 'Deliver to', 't' => 'text']]],
        'ADMIN' => ['label' => 'Admin / Office', 'job' => false, 'fields' => []],
        'GENERAL' => ['label' => 'General', 'job' => false, 'fields' => []],
    ];
}

function task_can_manage(): bool { return is_internal(); }
/** Can the current user see this task? Managers see all; others see what is assigned to or by them. */
function task_visible(array $t): bool {
    $u = user(); if (is_internal()) return true;
    return (int)$t['assignee_id'] === (int)$u['id'] || (int)$t['assigned_by'] === (int)$u['id'];
}
function task_log(int $id, string $kind, string $text, ?array $file = null): void {
    insert('task_activity', ['task_id' => $id, 'user_id' => user()['id'] ?? null, 'kind' => $kind, 'text' => $text,
        'file_path' => $file['path'] ?? null, 'file_name' => $file['name'] ?? null, 'created_at' => now()]);
}
function task_alert(array $t, string $why): void {
    if (!$t['assignee_id'] || (int)$t['assignee_id'] === (int)(user()['id'] ?? 0)) return;
    notify((int)$t['assignee_id'], "$why · {$t['task_no']} · {$t['title']}", 'tasks/' . $t['id']);
}
/** Create a task (also used by automation, e.g. auto-CAPA on a failed lot). */
function task_create(array $d, string $source = 'manual'): int {
    $id = insert('tasks', $d + ['status' => 'PENDING', 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
    update('tasks', ['task_no' => 'TSK-' . date('ym') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)], 'id=?', [$id]);
    $t = one('SELECT * FROM tasks WHERE id=?', [$id]);
    task_log($id, 'created', $source === 'manual' ? 'Task created' : 'Task created automatically — ' . $source);
    $hot = $t['priority'] === 'HIGH' || $t['type'] === 'CAPA';
    task_alert($t, $hot ? ($t['type'] === 'CAPA' ? '⚠ CAPA task assigned' : '⚠ HIGH priority task assigned') : 'New task assigned');
    return $id;
}
/** Failed lot → CAPA follow-up task for the inspector (Master Settings switch auto_capa_task, default on). */
function task_auto_capa(array $job, array $it): void {
    if (setting('auto_capa_task', '1') !== '1') return;
    if (val("SELECT id FROM tasks WHERE item_id=? AND type='CAPA'", [$it['id']])) return;
    $mgr = (int)(val("SELECT qc_manager_id FROM clients WHERE id=?", [$job['client_id']]) ?: 0);
    task_create(['title' => "CAPA — failed lot {$it['sku']} (" . ($job['job_no'] ?: $job['req_no']) . ')', 'type' => 'CAPA', 'priority' => 'HIGH',
        'description' => 'Lot FAILED at QC approval. Get root cause and corrective / preventive action from the factory and verify on next visit.',
        'assignee_id' => (int)$job['inspector_id'] ?: ($mgr ?: null), 'assigned_by' => user()['id'] ?? null, 'client_id' => $job['client_id'], 'vendor_id' => $job['vendor_id'],
        'job_id' => $job['id'], 'item_id' => $it['id'], 'po_no' => $job['po_no'], 'sku' => $it['sku'], 'due_date' => date('Y-m-d', strtotime('+3 days')),
        'extra' => json_encode(['issue' => 'Rejected ' . (int)$it['rejected_qty'] . ' of ' . (int)$it['inspected_qty'] . ' pcs'])], 'failed lot');
    if ($mgr && $mgr !== (int)$job['inspector_id']) notify($mgr, "CAPA task opened for failed lot {$it['sku']} · " . ($job['job_no'] ?: $job['req_no']), 'tasks');
}
/** Hourly: tasks that just went past due → one OVERDUE alert to assignee and assigner. */
function task_tick(): void {
    foreach (all("SELECT * FROM tasks WHERE status<>'COMPLETED' AND due_date IS NOT NULL AND due_date<? AND COALESCE(overdue_alert,0)=0", [today()]) as $t) {
        update('tasks', ['overdue_alert' => 1], 'id=?', [$t['id']]);
        if ($t['assignee_id']) notify((int)$t['assignee_id'], "OVERDUE · {$t['task_no']} · {$t['title']} (was due " . fdate($t['due_date']) . ')', 'tasks/' . $t['id']);
        if ($t['assigned_by'] && $t['assigned_by'] !== $t['assignee_id']) notify((int)$t['assigned_by'], "OVERDUE · {$t['task_no']} assigned to " . (val('SELECT name FROM users WHERE id=?', [$t['assignee_id']]) ?: '—'), 'tasks/' . $t['id']);
    }
}
function task_rows(string $where, array $p, string $order = 'ORDER BY t.due_date IS NULL, t.due_date, t.id DESC', int $limit = 500): array {
    $rows = all("SELECT t.*, a.name assignee, b.name assigner, c.code client_code, c.name client_name, v.name vendor_name, j.job_no,
        (SELECT COUNT(*) FROM task_activity x WHERE x.task_id=t.id AND x.kind='comment') comments
        FROM tasks t LEFT JOIN users a ON a.id=t.assignee_id LEFT JOIN users b ON b.id=t.assigned_by LEFT JOIN clients c ON c.id=t.client_id
        LEFT JOIN vendors v ON v.id=t.vendor_id LEFT JOIN qc_jobs j ON j.id=t.job_id WHERE $where $order LIMIT $limit", $p);
    $types = task_types(); $td = today();
    foreach ($rows as &$r) {
        $r['overdue'] = $r['status'] !== 'COMPLETED' && $r['due_date'] && $r['due_date'] < $td;
        $r['bucket'] = $r['status'] === 'COMPLETED' ? 'completed' : ($r['overdue'] ? 'overdue' : ($r['due_date'] === $td || !$r['due_date'] ? 'today' : 'upcoming'));
        $r['type_label'] = $types[$r['type']]['label'] ?? $r['type']; $r['extra'] = jdec($r['extra']);
    }
    return $rows;
}

/** Per-person load: active tasks, overdue, open SKUs, jobs today, visits today, hours today → Free / Normal / High / Overloaded. */
function team_workload(?array $ids = null): array {
    $users = all("SELECT id, name, emp_code, role, designation, location FROM users WHERE status='ACTIVE' AND role IN ('inspector','qc_manager','back_office','super_admin')" . ($ids ? ' AND id IN (' . implode(',', array_map('intval', $ids)) . ')' : '') . " ORDER BY CASE role WHEN 'inspector' THEN 0 WHEN 'qc_manager' THEN 1 ELSE 2 END, name");
    $td = today(); $out = [];
    foreach ($users as $u) {
        $id = (int)$u['id'];
        $tk = one("SELECT SUM(CASE WHEN status<>'COMPLETED' THEN 1 ELSE 0 END) active, SUM(CASE WHEN status<>'COMPLETED' AND priority='HIGH' THEN 1 ELSE 0 END) high,
            SUM(CASE WHEN status<>'COMPLETED' AND due_date<? THEN 1 ELSE 0 END) overdue, SUM(CASE WHEN status='COMPLETED' AND completed_at>=? THEN 1 ELSE 0 END) done_today
            FROM tasks WHERE assignee_id=?", [$td, "$td 00:00:00", $id]);
        $sk = (int)val("SELECT COUNT(*) FROM qc_items i JOIN qc_jobs j ON j.id=i.job_id WHERE (j.inspector_id=? OR j.inspector2_id=?) AND j.status IN ('ASSIGNED','IN_PROGRESS','PARTIAL','RETURNED')
            AND i.status NOT IN ('SUBMITTED','UNDER_REVIEW','APPROVED') AND COALESCE(i.line_closed,0)=0", [$id, $id]);
        $jt = (int)val("SELECT COUNT(*) FROM qc_jobs WHERE (inspector_id=? OR inspector2_id=?) AND scheduled_date=? AND status IN ('ASSIGNED','IN_PROGRESS','PARTIAL')", [$id, $id, $td]);
        $ses = all('SELECT * FROM checkins WHERE user_id=? AND at>=? ORDER BY at', [$id, "$td 00:00:00"]); $day = att_day_calc($ses);
        $active = (int)$tk['active']; $score = $active + (int)$tk['high'] + (int)$tk['overdue'] + (int)ceil($sk / 5) + $jt * 2;
        $lvl = $score <= 3 ? 'FREE' : ($score <= 8 ? 'NORMAL' : ($score <= 14 ? 'HIGH' : 'OVERLOADED'));
        $leave = function_exists('on_leave') ? on_leave($id, $td) : null;
        $out[] = $u + ['active' => $active, 'high' => (int)$tk['high'], 'overdue' => (int)$tk['overdue'], 'done_today' => (int)$tk['done_today'], 'open_skus' => $sk,
            'jobs_today' => $jt, 'visits_today' => count($ses), 'hours_today' => $day['net'], 'onsite' => $day['open'], 'score' => $score, 'level' => $leave ? 'LEAVE' : $lvl, 'leave' => $leave ?: null];
    }
    return $out;
}

api('GET', 'tasks/meta', R_TEAM, function () {
    $types = []; foreach (task_types() as $k => $t) $types[] = ['key' => $k] + $t;
    return ['types' => $types, 'status' => TASK_STATUS, 'priority' => TASK_PRI, 'manage' => task_can_manage(), 'me' => (int)user()['id'],
        'people' => task_can_manage() ? team_workload() : [['id' => user()['id'], 'name' => user()['name'], 'role' => user()['role']]],
        'clients' => all("SELECT id, code, name FROM clients WHERE status='ACTIVE' ORDER BY name"),
        'vendors' => all("SELECT id, code, name FROM vendors WHERE status='ACTIVE' ORDER BY name"),
        'jobs' => all("SELECT j.id, COALESCE(j.job_no, j.req_no) no, j.po_no, j.client_id, j.vendor_id, v.name vendor FROM qc_jobs j JOIN vendors v ON v.id=j.vendor_id
            WHERE j.status NOT IN ('CANCELLED','CLOSED','DRAFT')" . (is_internal() ? '' : ' AND (j.inspector_id=' . (int)user()['id'] . ' OR j.inspector2_id=' . (int)user()['id'] . ')') . ' ORDER BY j.id DESC LIMIT 300')];
});

api('GET', 'tasks', R_TEAM, function () {
    $u = user(); $w = ['1=1']; $p = [];
    $uid = (int)in_('user', 0); $scope = (string)in_('scope', 'mine');
    if (!task_can_manage()) { $w[] = '(t.assignee_id=? OR t.assigned_by=?)'; $p[] = $u['id']; $p[] = $u['id']; if ($scope === 'mine') { $w[] = 't.assignee_id=?'; $p[] = $u['id']; } }
    elseif ($uid) { $w[] = 't.assignee_id=?'; $p[] = $uid; }
    elseif ($scope === 'mine') { $w[] = 't.assignee_id=?'; $p[] = $u['id']; }
    elseif ($scope === 'byme') { $w[] = 't.assigned_by=?'; $p[] = $u['id']; }
    foreach (['vendor_id' => 'vendor', 'client_id' => 'client', 'job_id' => 'job'] as $c => $k) if ($v = (int)in_($k, 0)) { $w[] = "t.$c=?"; $p[] = $v; }
    if (($s = (string)in_('status')) && isset(TASK_STATUS[$s])) { $w[] = 't.status=?'; $p[] = $s; }
    if (($s = (string)in_('priority')) && isset(TASK_PRI[$s])) { $w[] = 't.priority=?'; $p[] = $s; }
    if (($s = (string)in_('type')) && isset(task_types()[$s])) { $w[] = 't.type=?'; $p[] = $s; }
    if ($q = trim((string)in_('q'))) { $w[] = '(t.title LIKE ? OR t.task_no LIKE ? OR t.po_no LIKE ? OR t.sku LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%", "%$q%"); }
    if (!in_('done')) { $w[] = "(t.status<>'COMPLETED' OR t.completed_at>=?)"; $p[] = date('Y-m-d', strtotime('-14 days')) . ' 00:00:00'; }
    $rows = task_rows(implode(' AND ', $w), $p);
    $c = ['overdue' => 0, 'today' => 0, 'upcoming' => 0, 'completed' => 0]; foreach ($rows as $r) $c[$r['bucket']]++;
    return ['items' => $rows, 'counts' => $c];
});

api('GET', 'tasks/one', R_TEAM, function () {
    $r = task_rows('t.id=?', [(int)in_('id')])[0] ?? null; if (!$r || !task_visible($r)) fail('Task not found', 404);
    $act = all('SELECT a.*, u.name, u.role FROM task_activity a LEFT JOIN users u ON u.id=a.user_id WHERE a.task_id=? ORDER BY a.id', [$r['id']]);
    $me = (int)user()['id'];
    return ['task' => $r, 'activity' => $act, 'can_edit' => task_can_manage() || (int)$r['assigned_by'] === $me, 'can_status' => task_can_manage() || (int)$r['assignee_id'] === $me || (int)$r['assigned_by'] === $me,
        'job' => $r['job_id'] ? one('SELECT id, job_no, req_no, po_no, status, scheduled_date FROM qc_jobs WHERE id=?', [$r['job_id']]) : null];
});

api('POST', 'tasks/save', R_TEAM, function () {
    $id = (int)in_('id', 0); $old = $id ? one('SELECT * FROM tasks WHERE id=?', [$id]) : null;
    if ($id && (!$old || !task_visible($old))) fail('Task not found', 404);
    $me = user(); if ($old && !task_can_manage() && (int)$old['assigned_by'] !== (int)$me['id']) fail('Only the person who assigned this task (or a manager) can edit it.', 403);
    $title = trim((string)in_('title')); if ($title === '') fail('Task title is required.');
    $types = task_types(); $type = isset($types[in_('type')]) ? (string)in_('type') : 'GENERAL';
    $assignee = (int)in_('assignee_id', 0) ?: (int)$me['id'];
    if (!task_can_manage() && $assignee !== (int)$me['id']) fail('Only managers can assign tasks to others.', 403);
    if (!val("SELECT id FROM users WHERE id=? AND status='ACTIVE' AND role IN ('inspector','qc_manager','back_office','super_admin')", [$assignee])) fail('Choose a valid assignee.');
    $extra = []; foreach ($types[$type]['fields'] as $f) { $v = trim((string)(in_('extra', [])[$f['k']] ?? '')); if ($v !== '') $extra[$f['k']] = $v; }
    $job = (int)in_('job_id', 0) ? one('SELECT * FROM qc_jobs WHERE id=?', [(int)in_('job_id')]) : null;
    $d = ['title' => mb_substr($title, 0, 250), 'description' => trim((string)in_('description')) ?: null, 'type' => $type,
        'priority' => isset(TASK_PRI[in_('priority')]) ? (string)in_('priority') : 'MEDIUM', 'assignee_id' => $assignee,
        'client_id' => (int)in_('client_id', 0) ?: ($job['client_id'] ?? null), 'vendor_id' => (int)in_('vendor_id', 0) ?: ($job['vendor_id'] ?? null),
        'job_id' => $job['id'] ?? null, 'po_no' => trim((string)in_('po_no')) ?: ($job['po_no'] ?? null), 'sku' => trim((string)in_('sku')) ?: null,
        'due_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)in_('due_date')) ? in_('due_date') : null, 'extra' => $extra ? json_encode($extra) : null];
    if (!$old) { $id = task_create($d + ['assigned_by' => $me['id']]); return ['ok' => true, 'id' => $id, 'message' => 'Task created' . ($assignee !== (int)$me['id'] ? ' and assignee alerted.' : '.')]; }
    $chg = [];
    foreach (['title', 'priority', 'due_date', 'assignee_id', 'type'] as $f) if ((string)$old[$f] !== (string)$d[$f]) $chg[] = $f;
    if ($old['due_date'] !== $d['due_date']) $d['overdue_alert'] = 0;
    update('tasks', $d + ['updated_at' => now()], 'id=?', [$id]);
    $t = one('SELECT * FROM tasks WHERE id=?', [$id]);
    if (in_array('assignee_id', $chg, true)) { task_log($id, 'assign', 'Reassigned to ' . val('SELECT name FROM users WHERE id=?', [$assignee])); task_alert($t, $t['priority'] === 'HIGH' ? '⚠ HIGH priority task assigned' : 'Task assigned to you'); }
    elseif ($chg) task_log($id, 'edit', 'Updated: ' . implode(', ', array_map(fn($f) => str_replace('_id', '', str_replace('_', ' ', $f)), $chg)));
    if (in_array('priority', $chg, true) && $t['priority'] === 'HIGH' && !in_array('assignee_id', $chg, true)) task_alert($t, '⚠ Task raised to HIGH priority');
    return ['ok' => true, 'id' => $id, 'message' => 'Task updated.'];
});

api('POST', 'tasks/status', R_TEAM, function () {
    $t = one('SELECT * FROM tasks WHERE id=?', [(int)in_('id')]); if (!$t || !task_visible($t)) fail('Task not found', 404);
    $me = (int)user()['id']; if (!task_can_manage() && (int)$t['assignee_id'] !== $me && (int)$t['assigned_by'] !== $me) fail('Not allowed', 403);
    $s = (string)in_('status'); if (!isset(TASK_STATUS[$s])) fail('Bad status'); if ($s === $t['status']) return ['ok' => true];
    $note = trim((string)in_('note')); if ($s === 'ON_HOLD' && $note === '') fail('Write why the task is on hold.');
    $d = ['status' => $s, 'updated_at' => now()]; $min = (int)$t['minutes'];
    if ($t['status'] === 'IN_PROGRESS' && $t['started_at']) { $min += (int)round((time() - strtotime($t['started_at'])) / 60); $d['minutes'] = $min; $d['started_at'] = null; }
    if ($s === 'IN_PROGRESS') $d['started_at'] = now();
    $d['completed_at'] = $s === 'COMPLETED' ? now() : null;
    update('tasks', $d, 'id=?', [$t['id']]);
    $where = ($c = open_checkin($me)) ? ' · at ' . ($c['vendor_name'] ?: 'site') : '';
    task_log((int)$t['id'], 'status', TASK_STATUS[$t['status']] . ' → ' . TASK_STATUS[$s] . $where . ($note ? " — $note" : ''));
    if ($s === 'COMPLETED' && $t['assigned_by'] && (int)$t['assigned_by'] !== $me) notify((int)$t['assigned_by'], "✔ Task completed · {$t['task_no']} · {$t['title']} — by " . user()['name'], 'tasks/' . $t['id']);
    return ['ok' => true, 'message' => 'Marked ' . TASK_STATUS[$s] . '.'];
});

api('POST', 'tasks/comment', R_TEAM, function () {
    $t = one('SELECT * FROM tasks WHERE id=?', [(int)in_('id')]); if (!$t || !task_visible($t)) fail('Task not found', 404);
    $text = trim((string)in_('text')); $files = [];
    foreach (files_array('files') as $f) if ($s = save_upload($f, 'tasks', ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'xls', 'csv', 'docx', 'doc'])) $files[] = $s;
    if ($text === '' && !$files) fail('Write a comment or attach a file.');
    if ($text !== '' || !$files) task_log((int)$t['id'], 'comment', $text, $files ? array_shift($files) : null);
    foreach ($files as $f) task_log((int)$t['id'], 'comment', '', $f);
    update('tasks', ['updated_at' => now()], 'id=?', [$t['id']]);
    $me = (int)user()['id'];
    foreach (array_unique(array_filter([(int)$t['assignee_id'], (int)$t['assigned_by']])) as $uid) if ($uid !== $me) notify($uid, user()['name'] . " commented on {$t['task_no']} · " . mb_substr($text ?: 'attachment', 0, 80), 'tasks/' . $t['id']);
    return ['ok' => true];
});

api('POST', 'tasks/delete', ['super_admin', 'qc_manager'], function () {
    $id = (int)in_('id'); q('DELETE FROM task_activity WHERE task_id=?', [$id]); q('DELETE FROM tasks WHERE id=?', [$id]); return ['ok' => true, 'message' => 'Task deleted.'];
});

api('GET', 'team/workload', R_INT, fn() => ['people' => team_workload()]);

/** One person / vendor / client at a glance: jobs + tasks + time logs together (cross-tag view). */
api('GET', 'team/hub', R_TEAM, function () {
    $u = user(); $uid = (int)in_('user', 0); $vid = (int)in_('vendor', 0); $cid = (int)in_('client', 0);
    if (!is_internal()) { $uid = (int)$u['id']; $vid = 0; $cid = 0; }
    if (!$uid && !$vid && !$cid) $uid = (int)$u['id'];
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)in_('from')) ? in_('from') : date('Y-m-d', strtotime('-6 days'));
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)in_('to')) ? in_('to') : today();
    $tw = ['1=1']; $tp = []; $jw = ["j.status<>'CANCELLED'"]; $jp = []; $cw = ['c.at>=? AND c.at<=?']; $cp = ["$from 00:00:00", "$to 23:59:59"];
    if ($uid) { $tw[] = 't.assignee_id=?'; $tp[] = $uid; $jw[] = '(j.inspector_id=? OR j.inspector2_id=?)'; array_push($jp, $uid, $uid); $cw[] = 'c.user_id=?'; $cp[] = $uid; }
    if ($vid) { $tw[] = 't.vendor_id=?'; $tp[] = $vid; $jw[] = 'j.vendor_id=?'; $jp[] = $vid; $cw[] = 'c.vendor_id=?'; $cp[] = $vid; }
    if ($cid) { $tw[] = 't.client_id=?'; $tp[] = $cid; $jw[] = 'j.client_id=?'; $jp[] = $cid; $cw[] = 'j.client_id=?'; $cp[] = $cid; }
    $tw[] = "(t.status<>'COMPLETED' OR t.completed_at>=?)"; $tp[] = "$from 00:00:00";
    $tasks = task_rows(implode(' AND ', $tw), $tp);
    $jobs = all("SELECT j.id, j.job_no, j.req_no, j.po_no, j.status, j.scheduled_date, c.code client_code, v.name vendor_name, u.name inspector, u2.name inspector2,
        (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id) skus, (SELECT COUNT(*) FROM qc_items i WHERE i.job_id=j.id AND i.status IN ('SUBMITTED','UNDER_REVIEW','APPROVED')) done
        FROM qc_jobs j JOIN clients c ON c.id=j.client_id JOIN vendors v ON v.id=j.vendor_id LEFT JOIN users u ON u.id=j.inspector_id LEFT JOIN users u2 ON u2.id=j.inspector2_id
        WHERE " . implode(' AND ', $jw) . " AND (j.status NOT IN ('APPROVED','EMAILED','CLOSED') OR j.scheduled_date>=?) ORDER BY j.scheduled_date DESC, j.id DESC LIMIT 200", array_merge($jp, [$from]));
    $ses = all("SELECT c.*, COALESCE(v.name, c.place) vname, u.name uname FROM checkins c LEFT JOIN vendors v ON v.id=c.vendor_id LEFT JOIN users u ON u.id=c.user_id
        LEFT JOIN qc_jobs j ON j.id=c.job_id WHERE " . implode(' AND ', $cw) . ' ORDER BY c.at', $cp);
    // time log: day → sessions + task activity of that day
    $act = $tasks ? all('SELECT a.*, t.task_no, t.title, u.name FROM task_activity a JOIN tasks t ON t.id=a.task_id LEFT JOIN users u ON u.id=a.user_id WHERE a.task_id IN (' . implode(',', array_map('intval', array_column($tasks, 'id'))) . ") AND a.kind IN ('status','created') AND a.created_at>=? AND a.created_at<=? ORDER BY a.created_at", ["$from 00:00:00", "$to 23:59:59"]) : [];
    $days = [];
    foreach ($ses as $s) $days[substr($s['at'], 0, 10)]['ses'][] = $s;
    foreach ($act as $a) $days[substr($a['created_at'], 0, 10)]['act'][] = $a;
    krsort($days); $log = [];
    foreach ($days as $d => $x) {
        $byU = []; foreach ($x['ses'] ?? [] as $s) $byU[$s['user_id']][] = $s; $net = 0; foreach ($byU as $l) $net += att_day_calc($l)['net'];
        $log[] = ['date' => $d, 'sessions' => $x['ses'] ?? [], 'activity' => $x['act'] ?? [], 'net' => $net];
    }
    $head = $uid ? (team_workload([$uid])[0] ?? null) : null;
    return ['person' => $head, 'vendor' => $vid ? one('SELECT id, code, name, address FROM vendors WHERE id=?', [$vid]) : null, 'client' => $cid ? one('SELECT id, code, name FROM clients WHERE id=?', [$cid]) : null,
        'tasks' => $tasks, 'jobs' => $jobs, 'log' => $log, 'from' => $from, 'to' => $to];
});
