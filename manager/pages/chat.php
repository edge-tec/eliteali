<?php
$db   = db();
$mgId = (int)$user['id'];

// Assigned affiliates with latest message timestamp & unread count
$affStmt = $db->prepare("SELECT u.id, u.username, u.email, u.status,
    (SELECT MAX(created_at) FROM chat_messages WHERE room = CONCAT('support_', u.id)) AS last_msg_at,
    (SELECT COUNT(*) FROM chat_messages WHERE room = CONCAT('support_', u.id) AND sender_id = u.id AND is_read = 0) AS unread_cnt
    FROM users u
    WHERE u.manager_id = ? AND u.role = 'affiliate'
    ORDER BY (last_msg_at IS NULL), last_msg_at DESC, u.username ASC");
$affStmt->execute([$mgId]);
$myAffs = $affStmt->fetchAll();

$initialAffId = (int)($_GET['aff_id'] ?? 0);
$validAffIds  = array_map('intval', array_column($myAffs, 'id'));
if ($initialAffId > 0 && !in_array($initialAffId, $validAffIds, true)) {
    $initialAffId = 0;
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Messages &amp; Support Chat</h1>
    <p>Chat directly with your assigned affiliates or reach out to Admin Support.</p>
  </div>
</div>

<div class="mgr-chat-layout">
  <!-- Left Sidebar: Conversations -->
  <div class="card mgr-chat-sidebar">
    <div style="padding:12px 14px;border-bottom:1px solid var(--border)">
      <input type="text" id="chatContactSearch" class="form-control" placeholder="Search affiliates..." style="font-size:12px;height:32px">
    </div>
    <div style="flex:1;overflow-y:auto" id="chatContactList">
      <!-- Admin Support -->
      <div class="chat-contact-item" data-target="admin" data-name="Admin Support" data-sub="Platform Administration"
           style="padding:12px 14px;border-bottom:1px solid var(--border);cursor:pointer;display:flex;align-items:center;gap:10px">
        <div class="avatar" style="width:34px;height:34px;font-size:12px;background:var(--purple);color:#fff;flex-shrink:0">A</div>
        <div style="min-width:0;flex:1">
          <div style="font-size:13px;font-weight:600">Admin Support</div>
          <div style="font-size:11px;color:var(--green)">Direct Admin Channel</div>
        </div>
      </div>

      <div style="padding:8px 14px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);background:var(--bg-secondary)">
        My Affiliates (<?= count($myAffs) ?>)
      </div>

      <?php foreach ($myAffs as $a): ?>
      <div class="chat-contact-item" data-target="<?= (int)$a['id'] ?>" data-name="<?= e($a['username']) ?>" data-sub="<?= e($a['email']) ?>"
           style="padding:11px 14px;border-bottom:1px solid var(--border);cursor:pointer;display:flex;align-items:center;gap:10px">
        <div class="avatar" style="width:32px;height:32px;font-size:12px;flex-shrink:0"><?= strtoupper(substr($a['username'], 0, 1)) ?></div>
        <div style="min-width:0;flex:1">
          <div style="font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($a['username']) ?></div>
          <div style="font-size:11px;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= $a['last_msg_at'] ? timeAgo($a['last_msg_at']) : 'No messages yet' ?></div>
        </div>
        <?php if ((int)$a['unread_cnt'] > 0): ?>
        <span class="badge badge-danger" style="font-size:10px"><?= (int)$a['unread_cnt'] ?></span>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <?php if (empty($myAffs)): ?>
      <div style="padding:20px 14px;font-size:12px;color:var(--text-muted);text-align:center">No affiliates assigned yet.</div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Right Pane: Active Chat -->
  <div class="card mgr-chat-pane">
    <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:10px">
      <div style="display:flex;align-items:center;gap:10px">
        <div class="avatar" id="chatHeaderAvatar" style="width:34px;height:34px;font-size:13px">A</div>
        <div>
          <div id="chatHeaderName" style="font-size:14px;font-weight:700">Admin Support</div>
          <div id="chatHeaderSub" style="font-size:11px;color:var(--text-muted)">Platform Administration</div>
        </div>
      </div>
    </div>
    <div id="mgrChatMsgs" style="flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:10px"></div>
    <div style="padding:12px 16px;border-top:1px solid var(--border);display:flex;gap:8px">
      <input type="text" id="mgrChatInput" class="form-control" placeholder="Type a message...">
      <button id="mgrChatSend" class="btn btn-primary btn-sm">Send</button>
    </div>
  </div>
</div>

<script>
let currentTarget = <?= $initialAffId > 0 ? json_encode((string)$initialAffId) : "'admin'" ?>;
let lastId = 0;

function escHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function selectContact(target) {
  currentTarget = String(target);
  lastId = 0;
  const c = document.getElementById('mgrChatMsgs');
  c.innerHTML = '<div style="text-align:center;color:var(--text-muted);font-size:12px;padding:24px">Loading conversation...</div>';

  document.querySelectorAll('.chat-contact-item').forEach(el => {
    const active = el.dataset.target === currentTarget;
    el.style.background = active ? 'rgba(124,58,237,.12)' : '';
    el.style.borderLeft = active ? '3px solid var(--purple)' : '';
    if (active) {
      document.getElementById('chatHeaderName').textContent = el.dataset.name;
      document.getElementById('chatHeaderSub').textContent  = el.dataset.sub;
      document.getElementById('chatHeaderAvatar').textContent = (el.dataset.name || 'A').charAt(0).toUpperCase();
    }
  });
  loadMsgs(true);
}

async function loadMsgs(initial = false) {
  try {
    const url = currentTarget === 'admin'
      ? '/api/chat/messages?since=' + lastId
      : '/api/chat/messages?room_user=' + encodeURIComponent(currentTarget) + '&since=' + lastId;
    const r = await fetch(url);
    if (!r.ok) return;
    const msgs = await r.json();
    const c = document.getElementById('mgrChatMsgs');
    if (initial) c.innerHTML = '';
    if (initial && msgs.length === 0) {
      c.innerHTML = '<div style="text-align:center;color:var(--text-muted);font-size:12px;padding:40px">No messages yet. Start the conversation below.</div>';
    }
    msgs.forEach(m => {
      if (document.getElementById('m' + m.id)) return;
      const isMine = Number(m.sender_id) === Number(window.currentUserId);
      const d = document.createElement('div');
      d.id = 'm' + m.id;
      d.style.cssText = 'display:flex;flex-direction:column;align-items:' + (isMine ? 'flex-end' : 'flex-start') + ';gap:2px';
      const senderTag = !isMine ? '<div style="font-size:10px;color:var(--text-muted);margin-bottom:2px">' + escHtml(m.username || '') + ' (' + escHtml(m.role || '') + ')</div>' : '';
      d.innerHTML = senderTag +
        '<div style="max-width:72%;background:' + (isMine ? 'var(--purple)' : 'var(--bg-secondary)') + ';color:' + (isMine ? '#fff' : 'var(--text-primary)') + ';padding:9px 13px;border-radius:12px;font-size:13px;line-height:1.45;word-break:break-word">' + escHtml(m.message) + '</div>' +
        '<div style="font-size:10px;color:var(--text-muted)">' + escHtml((m.created_at || '').substr(0,16)) + '</div>';
      c.appendChild(d);
      lastId = Math.max(lastId, Number(m.id));
    });
    if (msgs.length) c.scrollTop = c.scrollHeight;
  } catch (e) {}
}

document.querySelectorAll('.chat-contact-item').forEach(el => {
  el.addEventListener('click', () => selectContact(el.dataset.target));
});

document.getElementById('chatContactSearch').addEventListener('input', e => {
  const q = e.target.value.toLowerCase();
  document.querySelectorAll('.chat-contact-item').forEach(el => {
    if (el.dataset.target === 'admin') return;
    const match = (el.dataset.name || '').toLowerCase().includes(q) || (el.dataset.sub || '').toLowerCase().includes(q);
    el.style.display = match ? 'flex' : 'none';
  });
});

document.getElementById('mgrChatSend').addEventListener('click', async () => {
  const inp = document.getElementById('mgrChatInput');
  const msg = inp.value.trim();
  if (!msg) return;
  inp.value = '';
  const fd = new FormData();
  fd.append('message', msg);
  const endpoint = currentTarget === 'admin'
    ? '/api/chat/send'
    : '/api/manager-chat/send?room_user=' + encodeURIComponent(currentTarget);
  await fetch(endpoint, { method: 'POST', body: fd });
  loadMsgs();
});

document.getElementById('mgrChatInput').addEventListener('keypress', e => {
  if (e.key === 'Enter') document.getElementById('mgrChatSend').click();
});

selectContact(currentTarget);
setInterval(() => loadMsgs(false), 3000);
</script>
