<?php
$db = db();
$affId = $user['id'];

try {
    $news = $db->query("SELECT n.*, u.username as author FROM news n LEFT JOIN users u ON u.id=n.created_by WHERE n.status='published' AND (n.target_role='all' OR n.target_role='affiliate') ORDER BY n.is_pinned DESC, n.created_at DESC LIMIT 50")->fetchAll();
} catch (Exception $e) { $news = []; }
?>

<div class="page-header">
  <div class="page-header-left"><h1>News & Announcements</h1><p>Platform updates and announcements from the admin team.</p></div>
</div>

<?php if (empty($news)): ?>
<div class="card">
  <div class="empty-state" style="padding:60px"><p>No announcements yet. Check back later!</p></div>
</div>
<?php endif; ?>

<div style="display:flex;flex-direction:column;gap:16px">
  <?php foreach ($news as $n): ?>
  <div class="card" style="border-color:<?= $n['is_pinned'] ? 'rgba(124,58,237,.4)' : 'var(--border)' ?>">
    <?php if ($n['is_pinned']): ?>
    <div style="background:linear-gradient(135deg,rgba(124,58,237,.15),rgba(6,182,212,.08));padding:6px 20px;font-size:11px;font-weight:600;color:var(--purple-light);display:flex;align-items:center;gap:6px">
      <span>📌</span> PINNED ANNOUNCEMENT
    </div>
    <?php endif; ?>
    <div class="card-body">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px">
        <h2 style="font-size:18px;font-weight:700;color:var(--text-primary)"><?= e($n['title']) ?></h2>
        <span class="badge badge-info"><?= $n['target_role'] === 'all' ? 'All Users' : ucfirst($n['target_role']) ?></span>
      </div>
      <div style="color:var(--text-secondary);font-size:14px;line-height:1.7;white-space:pre-wrap"><?= e($n['content']) ?></div>
      <div style="display:flex;align-items:center;gap:12px;margin-top:16px;padding-top:12px;border-top:1px solid var(--border);font-size:12px;color:var(--text-muted)">
        <span>By <?= e($n['author'] ?? 'Admin') ?></span>
        <span>·</span>
        <span><?= date('F j, Y \a\t H:i', strtotime($n['created_at'])) ?></span>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
