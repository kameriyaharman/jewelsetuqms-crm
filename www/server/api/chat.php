<?php
/* ---------- Team chat: channels (General / Field Team), direct + group messages, job threads ---------- */

/** Can the current user read/write this channel? */
function chat_can(array $ch): bool {
    $u = user(); if (!$u || !in_array($u['role'], R_TEAM, true)) return false;
    if ($ch['kind'] === 'channel') return $ch['audience'] === 'all' || ($ch['audience'] === 'field' && in_array($u['role'], ['inspector', 'qc_manager', 'super_admin'], true));
    if ($ch['kind'] === 'job') {
        if (is_internal()) return true;
        $j = one('SELECT inspector_id, inspector2_id FROM qc_jobs WHERE id=?', [$ch['job_id']]);
        return $j && in_array((int)$u['id'], [(int)$j['inspector_id'], (int)$j['inspector2_id']], true);
    }
    return (bool)val('SELECT id FROM chat_members WHERE channel_id=? AND user_id=?', [$ch['id'], $u['id']]);
}
/** Channels this user sees (job threads only once they have messages and the user is part of them). */
function chat_mine(): array {
    $u = user(); $id = (int)$u['id'];
    $rows = all("SELECT c.* FROM chat_channels c WHERE c.kind='channel' OR c.id IN (SELECT channel_id FROM chat_members WHERE user_id=?)
        OR (c.kind='job' AND c.last_at IS NOT NULL AND c.job_id IN (SELECT id FROM qc_jobs WHERE inspector_id=? OR inspector2_id=?))
        ORDER BY c.last_at DESC", [$id, $id, $id]);
    return array_values(array_filter($rows, 'chat_can'));
}
function chat_unread_total(): int {
    $u = user(); if (!$u || !in_array($u['role'], R_TEAM, true)) return 0;
    try {
        $n = 0; $id = (int)$u['id'];
        foreach (chat_mine() as $c) {
            $lr = (int)val('SELECT last_read FROM chat_members WHERE channel_id=? AND user_id=?', [$c['id'], $id]);
            if ($c['kind'] === 'job' && !$lr) continue;   // job threads count only once you have opened them
            $n += (int)val('SELECT COUNT(*) FROM chat_messages WHERE channel_id=? AND id>? AND COALESCE(user_id,0)<>?', [$c['id'], $lr, $id]);
        }
        return $n;
    } catch (Throwable $e) { return 0; }
}
function chat_touch_member(int $ch, int $uid, int $read = 0): void {
    $m = one('SELECT * FROM chat_members WHERE channel_id=? AND user_id=?', [$ch, $uid]);
    if (!$m) insert('chat_members', ['channel_id' => $ch, 'user_id' => $uid, 'last_read' => $read, 'joined_at' => now()]);
    elseif ($read > (int)$m['last_read']) update('chat_members', ['last_read' => $read], 'id=?', [$m['id']]);
}
function chat_title(array $c): string {
    if ($c['kind'] === 'channel') return '# ' . $c['name'];
    if ($c['kind'] === 'job') { $j = one('SELECT job_no, req_no, po_no FROM qc_jobs WHERE id=?', [$c['job_id']]); return 'Job ' . ($j['job_no'] ?? $j['req_no'] ?? '') . ' · PO ' . ($j['po_no'] ?? ''); }
    if ($c['kind'] === 'dm') return (string)(val('SELECT u.name FROM chat_members m JOIN users u ON u.id=m.user_id WHERE m.channel_id=? AND m.user_id<>?', [$c['id'], user()['id']]) ?: 'Direct message');
    return $c['name'] ?: implode(', ', array_column(all('SELECT u.name FROM chat_members m JOIN users u ON u.id=m.user_id WHERE m.channel_id=? AND m.user_id<>? LIMIT 4', [$c['id'], user()['id']]), 'name'));
}
function chat_get(int $id): array { $c = one('SELECT * FROM chat_channels WHERE id=?', [$id]); if (!$c || !chat_can($c)) fail('Conversation not found', 404); return $c; }

api('GET', 'chat/list', R_TEAM, function () {
    $me = (int)user()['id']; $out = [];
    foreach (chat_mine() as $c) {
        $lr = (int)val('SELECT last_read FROM chat_members WHERE channel_id=? AND user_id=?', [$c['id'], $me]);
        $last = one('SELECT m.body, m.file_name, m.created_at, u.name FROM chat_messages m LEFT JOIN users u ON u.id=m.user_id WHERE m.channel_id=? ORDER BY m.id DESC LIMIT 1', [$c['id']]);
        $out[] = ['id' => (int)$c['id'], 'kind' => $c['kind'], 'title' => chat_title($c), 'job_id' => $c['job_id'] ? (int)$c['job_id'] : null,
            'unread' => (int)val('SELECT COUNT(*) FROM chat_messages WHERE channel_id=? AND id>? AND COALESCE(user_id,0)<>?', [$c['id'], $lr, $me]),
            'last' => $last ? ($last['name'] ? explode(' ', $last['name'])[0] . ': ' : '') . ($last['body'] ?: '📎 ' . $last['file_name']) : '', 'last_at' => $last['created_at'] ?? $c['last_at']];
    }
    return ['channels' => $out, 'people' => all("SELECT id, name, role, designation FROM users WHERE status='ACTIVE' AND role IN ('inspector','qc_manager','back_office','super_admin') AND id<>? ORDER BY name", [$me])];
});

api('GET', 'chat/msgs', R_TEAM, function () {
    $c = chat_get((int)in_('ch')); $after = (int)in_('after', 0);
    $rows = $after ? all('SELECT m.*, u.name, u.role FROM chat_messages m LEFT JOIN users u ON u.id=m.user_id WHERE m.channel_id=? AND m.id>? ORDER BY m.id', [$c['id'], $after])
        : array_reverse(all('SELECT m.*, u.name, u.role FROM chat_messages m LEFT JOIN users u ON u.id=m.user_id WHERE m.channel_id=? ORDER BY m.id DESC LIMIT 150', [$c['id']]));
    $top = $rows ? (int)end($rows)['id'] : 0;
    if ($top) chat_touch_member((int)$c['id'], (int)user()['id'], $top); elseif (!$after) chat_touch_member((int)$c['id'], (int)user()['id']);
    $members = $c['kind'] === 'channel' ? [] : array_column(all('SELECT u.name FROM chat_members m JOIN users u ON u.id=m.user_id WHERE m.channel_id=?', [$c['id']]), 'name');
    return ['channel' => ['id' => (int)$c['id'], 'kind' => $c['kind'], 'title' => chat_title($c), 'job_id' => $c['job_id'], 'audience' => $c['audience'], 'members' => $members], 'items' => $rows, 'me' => (int)user()['id']];
});

api('POST', 'chat/send', R_TEAM, function () {
    $c = chat_get((int)in_('ch')); $body = trim((string)in_('body')); $files = [];
    foreach (files_array('files') as $f) if ($s = save_upload($f, 'chat', ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'xls', 'csv', 'docx', 'doc'])) $files[] = $s;
    if ($body === '' && !$files) fail('Type a message or attach a file.');
    $me = (int)user()['id']; $last = 0;
    if ($body !== '') $last = insert('chat_messages', ['channel_id' => $c['id'], 'user_id' => $me, 'body' => mb_substr($body, 0, 4000), 'created_at' => now()]);
    foreach ($files as $f) $last = insert('chat_messages', ['channel_id' => $c['id'], 'user_id' => $me, 'file_path' => $f['path'], 'file_name' => $f['name'], 'created_at' => now()]);
    update('chat_channels', ['last_at' => now()], 'id=?', [$c['id']]);
    chat_touch_member((int)$c['id'], $me, $last);
    // job thread: the job's inspectors get one in-app alert per message so field staff see it
    if ($c['kind'] === 'job') { $j = one('SELECT * FROM qc_jobs WHERE id=?', [$c['job_id']]);
        foreach (array_unique(array_filter([(int)$j['inspector_id'], (int)$j['inspector2_id']])) as $uid) if ($uid !== $me) notify($uid, user()['name'] . ' on job ' . ($j['job_no'] ?: $j['req_no']) . ': ' . mb_substr($body ?: 'attachment', 0, 80), 'chat/' . $c['id']); }
    return ['ok' => true, 'id' => $last];
});

/** Start (or reopen) a direct message / create a group. */
api('POST', 'chat/start', R_TEAM, function () {
    $me = (int)user()['id']; $ids = array_values(array_unique(array_filter(array_map('intval', (array)in_('users', [])), fn($x) => $x && $x !== $me)));
    if (!$ids) fail('Choose at least one person.');
    $ok = array_map('intval', array_column(all('SELECT id FROM users WHERE status=\'ACTIVE\' AND role IN (\'inspector\',\'qc_manager\',\'back_office\',\'super_admin\') AND id IN (' . implode(',', $ids) . ')'), 'id'));
    if (count($ok) !== count($ids)) fail('Some people cannot be added.');
    if (count($ids) === 1) {
        $key = min($me, $ids[0]) . '-' . max($me, $ids[0]);
        $c = one("SELECT * FROM chat_channels WHERE kind='dm' AND dm_key=?", [$key]);
        if ($c) return ['ok' => true, 'id' => (int)$c['id']];
        $id = insert('chat_channels', ['kind' => 'dm', 'dm_key' => $key, 'created_by' => $me, 'created_at' => now(), 'last_at' => now()]);
    } else {
        $id = insert('chat_channels', ['kind' => 'group', 'name' => trim((string)in_('name')) ?: null, 'created_by' => $me, 'created_at' => now(), 'last_at' => now()]);
    }
    foreach (array_merge([$me], $ids) as $u) chat_touch_member($id, $u);
    return ['ok' => true, 'id' => $id];
});

/** Job comment thread: returns the job's channel id (created on first open). */
api('GET', 'chat/job', R_TEAM, function () {
    $j = one('SELECT * FROM qc_jobs WHERE id=?', [(int)in_('job')]); if (!$j) fail('Job not found', 404);
    if (!is_internal() && !in_array((int)user()['id'], [(int)$j['inspector_id'], (int)$j['inspector2_id']], true)) fail('Forbidden', 403);
    $c = one("SELECT * FROM chat_channels WHERE kind='job' AND job_id=?", [$j['id']]);
    $id = $c ? (int)$c['id'] : insert('chat_channels', ['kind' => 'job', 'job_id' => $j['id'], 'name' => 'Job ' . ($j['job_no'] ?: $j['req_no']), 'created_by' => user()['id'], 'created_at' => now()]);
    return ['id' => $id];
});
