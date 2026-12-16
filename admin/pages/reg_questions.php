<?php
$db = db();

// Lazy-create registration_questions / user_registration_answers tables if missing (older installs)
try { $db->query("SELECT 1 FROM registration_questions LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `registration_questions` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `question` VARCHAR(512) NOT NULL,
          `field_type` ENUM('text','textarea','select','checkbox') NOT NULL DEFAULT 'text',
          `options` TEXT DEFAULT NULL,
          `required` TINYINT(1) NOT NULL DEFAULT 0,
          `sort_order` SMALLINT NOT NULL DEFAULT 0,
          `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
try { $db->query("SELECT 1 FROM user_registration_answers LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `user_registration_answers` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `user_id` INT NOT NULL,
          `question_id` INT NOT NULL,
          `answer` TEXT NOT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `user_id` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $qId    = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $question  = trim($_POST['question'] ?? '');
        $fieldType = in_array($_POST['field_type'] ?? '', ['text','textarea','select','checkbox']) ? $_POST['field_type'] : 'text';
        $options   = null;
        if ($fieldType === 'select') {
            $rawOpts = array_filter(array_map('trim', explode("\n", $_POST['options'] ?? '')));
            $options = $rawOpts ? json_encode(array_values($rawOpts)) : null;
        }
        $required  = isset($_POST['required']) ? 1 : 0;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $status    = ($_POST['status'] ?? 'active') === 'active' ? 'active' : 'inactive';

        if (!$question) { flash('danger', 'Question text is required.'); redirect('/admin/reg-questions'); }

        if ($qId) {
            $db->prepare("UPDATE registration_questions SET question=?, field_type=?, options=?, required=?, sort_order=?, status=? WHERE id=?")
               ->execute([$question, $fieldType, $options, $required, $sortOrder, $status, $qId]);
            flash('success', 'Question updated.');
        } else {
            $db->prepare("INSERT INTO registration_questions (question, field_type, options, required, sort_order, status) VALUES (?,?,?,?,?,?)")
               ->execute([$question, $fieldType, $options, $required, $sortOrder, $status]);
            flash('success', 'Question added.');
        }
    } elseif ($action === 'delete' && $qId) {
        $db->prepare("DELETE FROM registration_questions WHERE id=?")->execute([$qId]);
        flash('success', 'Question deleted.');
    }
    redirect('/admin/reg-questions');
}

$questions = [];
try {
    $questions = $db->query("SELECT * FROM registration_questions ORDER BY sort_order ASC, id ASC")->fetchAll();
} catch (PDOException $e) {
    flash('warning', 'Could not load registration questions. The database user may lack CREATE TABLE permission — please contact your server admin.');
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Registration Questions</h1>
    <p>Add custom questions to the affiliate registration form.</p>
  </div>
  <button class="btn btn-primary" data-modal="qModal" onclick="resetQForm()">Add Question</button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Question</th><th>Type</th><th>Required</th><th>Order</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($questions as $q): ?>
        <tr>
          <td class="text-muted mono"><?= $q['id'] ?></td>
          <td><?= e($q['question']) ?></td>
          <td><span class="badge badge-info"><?= e($q['field_type']) ?></span></td>
          <td><?= $q['required'] ? '<span class="badge badge-danger">Yes</span>' : '<span class="badge badge-pending">No</span>' ?></td>
          <td class="text-muted"><?= $q['sort_order'] ?></td>
          <td><span class="badge badge-<?= $q['status'] === 'active' ? 'approved' : 'pending' ?>"><?= e($q['status']) ?></span></td>
          <td>
            <button class="btn btn-secondary btn-xs" onclick='editQ(<?= json_encode($q) ?>)'>Edit</button>
            <form method="POST" style="display:inline" onsubmit="return confirm('Delete this question?')">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $q['id'] ?>">
              <button type="submit" class="btn btn-danger btn-xs">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($questions)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No registration questions yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal -->
<div class="modal-overlay" id="qModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="qModalTitle">Add Question</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading id="qForm">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="qId" value="">
        <div class="form-group">
          <label>Question Text *</label>
          <input type="text" name="question" id="qQuestion" class="form-control" required placeholder="e.g. How did you hear about us?">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Field Type</label>
            <select name="field_type" id="qFieldType" class="form-select" onchange="toggleOptions(this.value)">
              <option value="text">Text (single line)</option>
              <option value="textarea">Textarea (multi-line)</option>
              <option value="select">Dropdown (select)</option>
              <option value="checkbox">Checkbox</option>
            </select>
          </div>
          <div class="form-group">
            <label>Sort Order</label>
            <input type="number" name="sort_order" id="qOrder" class="form-control" value="0">
          </div>
        </div>
        <div class="form-group" id="optionsWrap" style="display:none">
          <label>Options (one per line)</label>
          <textarea name="options" id="qOptions" class="form-control" rows="4" placeholder="Option 1&#10;Option 2&#10;Option 3"></textarea>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Status</label>
            <select name="status" id="qStatus" class="form-select">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
          <div class="form-group" style="display:flex;align-items:flex-end;padding-bottom:4px">
            <label class="form-check">
              <input type="checkbox" name="required" id="qRequired">
              <div class="form-check-indicator"></div>
              <span class="form-check-label">Required</span>
            </label>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Question</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function resetQForm() {
  document.getElementById('qModalTitle').textContent = 'Add Question';
  document.getElementById('qForm').reset();
  document.getElementById('qId').value = '';
  document.getElementById('optionsWrap').style.display = 'none';
}

function editQ(q) {
  document.getElementById('qModalTitle').textContent = 'Edit Question';
  document.getElementById('qId').value = q.id;
  document.getElementById('qQuestion').value = q.question || '';
  document.getElementById('qFieldType').value = q.field_type || 'text';
  document.getElementById('qOrder').value = q.sort_order || 0;
  document.getElementById('qStatus').value = q.status || 'active';
  document.getElementById('qRequired').checked = !!+q.required;
  if (q.field_type === 'select' && q.options) {
    try { document.getElementById('qOptions').value = JSON.parse(q.options).join('\n'); } catch(e) {}
  }
  toggleOptions(q.field_type);
  App.openModal('qModal');
}

function toggleOptions(type) {
  document.getElementById('optionsWrap').style.display = type === 'select' ? '' : 'none';
}
</script>
