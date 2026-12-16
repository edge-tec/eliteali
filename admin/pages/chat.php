<?php
$db = db();

// List all affiliate/manager users with message counts
$chatUsers = $db->query("SELECT u.id, u.username, u.role,
    (SELECT COUNT(*) FROM chat_messages WHERE room=CONCAT('support_',u.id) AND is_read=0 AND sender_id=u.id) as unread_count,
    (SELECT MAX(created_at) FROM chat_messages WHERE room=CONCAT('support_',u.id)) as last_message_at
    FROM users u WHERE u.role IN ('affiliate','manager','advertiser') AND u.status='active'
    ORDER BY last_message_at DESC, u.username ASC LIMIT 100")->fetchAll();

$activeUserId = (int)($_GET['user'] ?? ($chatUsers[0]['id'] ?? 0));
?>

<div class="page-header">
  <div class="page-header-left"><h1>Support Chat</h1><p>Manage live chat conversations with affiliates and managers.</p></div>
</div>

<div style="display:grid;grid-template-columns:280px 1fr;gap:0;border:1px solid var(--border);border-radius:var(--radius);overflow:hidden;height:600px">
  <!-- User List -->
  <div style="background:var(--bg-secondary);border-right:1px solid var(--border);overflow-y:auto">
    <?php foreach ($chatUsers as $cu): ?>
    <a href="/admin/chat?user=<?= $cu['id'] ?>" style="display:flex;align-items:center;gap:10px;padding:14px 16px;text-decoration:none;border-bottom:1px solid var(--border);background:<?= $cu['id']===$activeUserId?'rgba(124,58,237,.15)':'transparent' ?>">
      <div class="avatar" style="width:36px;height:36px;font-size:13px;flex-shrink:0"><?= strtoupper(substr($cu['username'],0,1)) ?></div>
      <div style="flex:1;min-width:0">
        <div style="font-size:13px;font-weight:600;color:var(--text-primary)"><?= e($cu['username']) ?></div>
        <div style="font-size:11px;color:var(--text-muted)"><?= ucfirst($cu['role']) ?><?= $cu['last_message_at'] ? ' · ' . timeAgo($cu['last_message_at']) : '' ?></div>
      </div>
      <?php if ($cu['unread_count'] > 0): ?>
      <span style="background:var(--red);color:#fff;border-radius:50%;width:18px;height:18px;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700"><?= $cu['unread_count'] ?></span>
      <?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php if (empty($chatUsers)): ?>
    <div class="empty-state" style="padding:32px"><p>No users yet.</p></div>
    <?php endif; ?>
  </div>

  <!-- Chat Window -->
  <div style="display:flex;flex-direction:column;background:var(--bg-card)" id="adminChatPanel">
    <?php if ($activeUserId): ?>
    <?php
    $targetUser = null;
    foreach ($chatUsers as $cu) { if ($cu['id'] === $activeUserId) { $targetUser = $cu; break; } }
    ?>
    <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:12px">
      <div class="avatar" style="width:32px;height:32px;font-size:12px"><?= strtoupper(substr($targetUser['username']??'?',0,1)) ?></div>
      <div>
        <div style="font-size:14px;font-weight:600"><?= e($targetUser['username']??'—') ?></div>
        <div style="font-size:12px;color:var(--text-muted)"><?= ucfirst($targetUser['role']??'') ?></div>
      </div>
    </div>

    <div id="adminChatMessages" style="flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:8px">
      <!-- Messages loaded by JS -->
    </div>

    <div style="padding:12px 16px;border-top:1px solid var(--border);display:flex;gap:8px">
      <input type="text" id="adminChatInput" class="form-control" placeholder="Type a reply..." style="font-size:13px">
      <button id="adminChatSend" class="btn btn-primary btn-sm btn-icon">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13M22 2L15 22 11 13 2 9l20-7z"/></svg>
      </button>
    </div>
    <?php else: ?>
    <div class="empty-state" style="padding:60px"><p>Select a user to view their chat.</p></div>
    <?php endif; ?>
  </div>
</div>

<script>
const adminChatRoomUser = <?= $activeUserId ?>;
let adminLastMsgId = 0;

function renderAdminMsg(msgs) {
  const container = document.getElementById('adminChatMessages');
  if (!container) return;
  msgs.forEach(m => {
    if (document.getElementById('amsg-' + m.id)) return;
    const isMine = m.sender_id == window.currentUserId;
    const div = document.createElement('div');
    div.id = 'amsg-' + m.id;
    div.style.cssText = `display:flex;flex-direction:column;align-items:${isMine?'flex-end':'flex-start'};gap:2px`;
    const esc = s => s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    div.innerHTML = `<div style="max-width:70%;background:${isMine?'var(--purple)':'var(--bg-secondary)'};color:${isMine?'#fff':'var(--text-primary)'};padding:8px 12px;border-radius:12px;font-size:13px">${esc(m.message)}</div><div style="font-size:10px;color:var(--text-muted)">${esc(m.username)} · ${m.created_at.substr(11,5)}</div>`;
    container.appendChild(div);
    adminLastMsgId = Math.max(adminLastMsgId, m.id);
  });
  container.scrollTop = container.scrollHeight;
}

async function loadAdminMsgs() {
  if (!adminChatRoomUser) return;
  try {
    const r = await fetch(`/api/chat/messages?room_user=${adminChatRoomUser}&since=${adminLastMsgId}`);
    const msgs = await r.json();
    if (msgs.length) renderAdminMsg(msgs);
  } catch(e) {}
}

document.getElementById('adminChatSend')?.addEventListener('click', async () => {
  const input = document.getElementById('adminChatInput');
  const msg = input.value.trim();
  if (!msg || !adminChatRoomUser) return;
  input.value = '';
  try {
    const fd = new FormData();
    fd.append('message', msg);
    fd.append('_room_user', adminChatRoomUser);
    // Admin sends to user's room
    await fetch('/api/admin-chat/send?room_user=' + adminChatRoomUser, { method: 'POST', body: fd });
    loadAdminMsgs();
  } catch(e) {}
});

document.getElementById('adminChatInput')?.addEventListener('keypress', e => {
  if (e.key === 'Enter') document.getElementById('adminChatSend')?.click();
});

if (adminChatRoomUser) {
  loadAdminMsgs();
  setInterval(loadAdminMsgs, 3000);
}
</script>
