<?php
$db = db();

// Lazy-create news table if missing (older installs)
try { $db->query("SELECT 1 FROM news LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `news` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `title` VARCHAR(255) NOT NULL,
          `content` TEXT NOT NULL,
          `excerpt` VARCHAR(512) DEFAULT NULL,
          `created_by` INT NOT NULL,
          `target_role` ENUM('all','affiliate','advertiser','manager') NOT NULL DEFAULT 'all',
          `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
          `status` ENUM('published','draft') NOT NULL DEFAULT 'published',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/news'); }
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id      = (int)($_POST['id'] ?? 0);
        $title   = trim($_POST['title'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $excerpt = trim($_POST['excerpt'] ?? '') ?: substr(strip_tags($content), 0, 200);
        $target  = in_array($_POST['target_role']??'', ['all','affiliate','advertiser','manager']) ? $_POST['target_role'] : 'all';
        $status  = ($_POST['status'] ?? '') === 'draft' ? 'draft' : 'published';
        $pinned  = isset($_POST['is_pinned']) ? 1 : 0;

        if (!$title || !$content) { flash('danger', 'Title and content are required.'); redirect('/admin/news'); }

        if ($id) {
            $db->prepare("UPDATE news SET title=?, content=?, excerpt=?, target_role=?, status=?, is_pinned=? WHERE id=?")->execute([$title, $content, $excerpt, $target, $status, $pinned, $id]);
        } else {
            $db->prepare("INSERT INTO news (title, content, excerpt, created_by, target_role, status, is_pinned) VALUES (?,?,?,?,?,?,?)")->execute([$title, $content, $excerpt, $user['id'], $target, $status, $pinned]);

            // Notify all users if published
            if ($status === 'published') {
                if ($target === 'all') {
                    $uStmt = $db->query("SELECT id FROM users WHERE role IN ('affiliate','advertiser','manager') AND status='active'");
                    $users = $uStmt->fetchAll();
                } else {
                    $uStmt = $db->prepare("SELECT id FROM users WHERE role=? AND status='active'");
                    $uStmt->execute([$target]);
                    $users = $uStmt->fetchAll();
                }
                foreach ($users as $u2) {
                    notify($u2['id'], 'New Announcement: ' . $title, $excerpt ?: substr($content, 0, 100), 'info', '/affiliate/news');
                }
            }
        }
        flash('success', 'News saved.');
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("DELETE FROM news WHERE id=?")->execute([$id]);
        flash('success', 'News deleted.');
    }
    redirect('/admin/news');
}

$allNews = [];
try {
    $allNews = $db->query("SELECT n.*, u.username as author FROM news n LEFT JOIN users u ON u.id=n.created_by ORDER BY n.is_pinned DESC, n.created_at DESC LIMIT 100")->fetchAll();
} catch (PDOException $e) {
    flash('warning', 'Could not load news. The database user may lack CREATE TABLE permission — please contact your server admin.');
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>News & Announcements</h1>
    <p>Post updates and announcements to affiliates, advertisers, or managers.</p>
  </div>
  <button class="btn btn-primary" data-modal="newsModal" onclick="resetNewsForm()">+ New Post</button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Title</th><th>Target</th><th>Status</th><th>Pinned</th><th>Author</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($allNews as $n): ?>
        <tr>
          <td class="cell-primary"><?= e($n['title']) ?><?= $n['is_pinned'] ? ' <span class="badge badge-warning" style="margin-left:6px">📌 Pinned</span>' : '' ?></td>
          <td><span class="badge badge-info"><?= e($n['target_role']) ?></span></td>
          <td><span class="badge badge-<?= $n['status']==='published'?'active':'paused' ?>"><?= e($n['status']) ?></span></td>
          <td><?= $n['is_pinned'] ? '✓' : '—' ?></td>
          <td class="text-muted"><?= e($n['author'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($n['created_at'])) ?></td>
          <td>
            <div style="display:flex;gap:4px">
              <button class="btn btn-secondary btn-xs" onclick='editNews(<?= json_encode($n) ?>)'>Edit</button>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $n['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete this post?">Del</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($allNews)): ?><tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No news posts yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="newsModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title" id="newsModalTitle">New Post</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="newsId" value="">
        <div class="form-group"><label>Title *</label><input type="text" name="title" id="newsTitle" class="form-control" required></div>
        <div class="form-group"><label>Content *</label><textarea name="content" id="newsContent" class="form-control" rows="8" required></textarea></div>
        <div class="form-group"><label>Excerpt <small style="color:var(--text-muted)">(optional, auto-generated if empty)</small></label><textarea name="excerpt" id="newsExcerpt" class="form-control" rows="2"></textarea></div>
        <div class="form-row">
          <div class="form-group">
            <label>Target Audience</label>
            <select name="target_role" id="newsTarget" class="form-select">
              <option value="all">All Users</option>
              <option value="affiliate">Affiliates Only</option>
              <option value="advertiser">Advertisers Only</option>
              <option value="manager">Managers Only</option>
            </select>
          </div>
          <div class="form-group">
            <label>Status</label>
            <select name="status" id="newsStatus" class="form-select">
              <option value="published">Published</option>
              <option value="draft">Draft</option>
            </select>
          </div>
        </div>
        <label class="form-check" style="margin-bottom:16px">
          <input type="checkbox" name="is_pinned" id="newsPinned">
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Pin this post to the top</span>
        </label>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Post</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function resetNewsForm() {
  document.getElementById('newsId').value = '';
  document.getElementById('newsTitle').value = '';
  document.getElementById('newsContent').value = '';
  document.getElementById('newsExcerpt').value = '';
  document.getElementById('newsTarget').value = 'all';
  document.getElementById('newsStatus').value = 'published';
  document.getElementById('newsPinned').checked = false;
  document.getElementById('newsModalTitle').textContent = 'New Post';
}
function editNews(n) {
  document.getElementById('newsId').value = n.id;
  document.getElementById('newsTitle').value = n.title;
  document.getElementById('newsContent').value = n.content;
  document.getElementById('newsExcerpt').value = n.excerpt || '';
  document.getElementById('newsTarget').value = n.target_role;
  document.getElementById('newsStatus').value = n.status;
  document.getElementById('newsPinned').checked = n.is_pinned == 1;
  document.getElementById('newsModalTitle').textContent = 'Edit Post';
  App.openModal('newsModal');
}
</script>
