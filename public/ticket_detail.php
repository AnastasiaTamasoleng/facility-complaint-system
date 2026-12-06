<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$currentUserId = (int) $user['id'];
$role = (string) ($user['role'] ?? 'student');

$isReporter = in_array($role, ['student', 'lecturer', 'staff'], true);
$isFacilities = ($role === 'facilities_staff');
$isTechnician = ($role === 'field_technician');

$ticketId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($ticketId <= 0) {
    header('Location: index.php');
    exit;
}

$errors = [];
$updated = false;
$deletedSuccess = false;
$created = isset($_GET['created']) && $_GET['created'] === '1';

$validProcessStatuses = ['Assigned', 'In Review', 'In Progress', 'Resolved', 'Closed'];
$techStatuses = ['Assigned', 'In Progress', 'Resolved'];
$allowedPriorities = ['Low', 'Medium', 'High', 'Critical'];

$stmt = $pdo->prepare(
    'SELECT t.*,
            u_rep.full_name AS reporter_name,
            u_rep.email AS reporter_email,
            u_pic.full_name AS pic_name
     FROM tickets t
     JOIN users u_rep ON u_rep.id = t.reporter_id
     LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
     WHERE t.id = :id
     LIMIT 1'
);
$stmt->execute(['id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket) {
    header('Location: index.php');
    exit;
}

// Role access guard
if ($isReporter && (int) $ticket['reporter_id'] !== $currentUserId) {
    header('Location: index.php');
    exit;
}
if ($isTechnician && (!empty($ticket['deleted_at']) || (int) ($ticket['is_valid_report'] ?? 0) !== 1 || (int) ($ticket['assigned_to'] ?? 0) !== $currentUserId)) {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isReporter && isset($_POST['delete_my_ticket'])) {
        $isPendingReview = ($ticket['is_valid_report'] === null || (string) $ticket['status'] === 'Open')
            && in_array((string) $ticket['status'], ['Open', 'In Review'], true);

        if (!empty($ticket['deleted_at'])) {
            $errors[] = 'This report has already been deleted.';
        } elseif (!$isPendingReview) {
            $errors[] = 'Reports that have already been reviewed (Valid/Invalid) can no longer be deleted.';
        } else {
            $delStmt = $pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = :id AND reporter_id = :uid');
            $delStmt->execute([
                'id'  => $ticketId,
                'uid' => $currentUserId,
            ]);
            $deletedSuccess = true;
            $stmt->execute(['id' => $ticketId]);
            $ticket = $stmt->fetch();
        }
    } elseif ($isFacilities) {
        if (!empty($ticket['deleted_at'])) {
            $errors[] = 'This report was deleted by the reporter and cannot be processed.';
        } else {
            $isValidInput = trim((string) ($_POST['is_valid_report'] ?? ''));
            $priorityInput = trim((string) ($_POST['priority'] ?? ''));
            $assignedToInput = trim((string) ($_POST['assigned_to'] ?? ''));
            $statusInput = trim((string) ($_POST['status'] ?? ''));
            $noteInput = trim((string) ($_POST['resolution_note'] ?? ''));

            if ($isValidInput !== '1' && $isValidInput !== '0') {
                $errors[] = 'Please select whether the report is Valid or Invalid.';
            }

            $noteDb = $noteInput !== '' ? $noteInput : null;

            if ($isValidInput === '0') {
                if (empty($errors)) {
                    $upd = $pdo->prepare(
                        'UPDATE tickets
                         SET is_valid_report = 0,
                             priority = NULL,
                             assigned_to = NULL,
                             status = :status,
                             resolution_note = :resolution_note
                         WHERE id = :id'
                    );
                    $upd->execute([
                        'status'          => 'Invalid',
                        'resolution_note' => $noteDb,
                        'id'              => $ticketId,
                    ]);
                    $updated = true;
                }
            } elseif ($isValidInput === '1') {
                if (!in_array($priorityInput, $allowedPriorities, true)) {
                    $errors[] = 'Priority is required for a valid report.';
                }
                if ($assignedToInput === '' || !ctype_digit($assignedToInput)) {
                    $errors[] = 'Assign Technician / PIC is required for a valid report.';
                }
                if (!in_array($statusInput, $validProcessStatuses, true)) {
                    $errors[] = 'Status is required for a valid report.';
                }

                if (empty($errors)) {
                    $upd = $pdo->prepare(
                        'UPDATE tickets
                         SET is_valid_report = 1,
                             priority = :priority,
                             assigned_to = :assigned_to,
                             status = :status,
                             resolution_note = :resolution_note
                         WHERE id = :id'
                    );
                    $upd->execute([
                        'priority'        => $priorityInput,
                        'assigned_to'     => (int) $assignedToInput,
                        'status'          => $statusInput,
                        'resolution_note' => $noteDb,
                        'id'              => $ticketId,
                    ]);
                    $updated = true;
                }
            }
        }
    } elseif ($isTechnician) {
        $statusInput = trim((string) ($_POST['status'] ?? (string) $ticket['status']));
        $noteInput = trim((string) ($_POST['resolution_note'] ?? ''));

        if (!in_array($statusInput, $techStatuses, true)) {
            $errors[] = 'Invalid task status selected.';
        }

        if (empty($errors)) {
            $upd = $pdo->prepare(
                'UPDATE tickets
                 SET status = :status,
                     resolution_note = :resolution_note
                 WHERE id = :id'
            );
            $upd->execute([
                'status'          => $statusInput,
                'resolution_note' => $noteInput !== '' ? $noteInput : null,
                'id'              => $ticketId,
            ]);
            $updated = true;
        }
    }

    if ($updated) {
        $stmt->execute(['id' => $ticketId]);
        $ticket = $stmt->fetch();
    }
}

$isDeleted = !empty($ticket['deleted_at']);
$isUnreviewed = ($ticket['is_valid_report'] === null || (string) $ticket['status'] === 'Open');

$canDelete = $isReporter
    && !$isDeleted
    && $isUnreviewed
    && in_array((string) $ticket['status'], ['Open', 'In Review'], true);

// Only load attachments if not deleted
$attachments = [];
if (!$isDeleted) {
    $attStmt = $pdo->prepare(
        'SELECT id, media_type, file_path, original_name
         FROM ticket_attachments
         WHERE ticket_id = :tid
         ORDER BY media_type ASC, id ASC'
    );
    $attStmt->execute(['tid' => $ticketId]);
    $attachments = $attStmt->fetchAll();
}

$techStmt = $pdo->query("SELECT id, full_name FROM users WHERE role = 'field_technician' ORDER BY full_name ASC");
$technicians = $techStmt->fetchAll();

$validDisplay = 'Pending Review';
if (!$isUnreviewed && $ticket['is_valid_report'] !== null) {
    $validDisplay = ((int) $ticket['is_valid_report'] === 1) ? 'Valid' : 'Invalid';
}

// Keep dropdown at "-- Select Valid / Invalid --" until ticket has actually been reviewed
$currentValid = $isUnreviewed ? '' : (string) (int) $ticket['is_valid_report'];
$currentPriority = (string) ($ticket['priority'] ?? '');
$currentPic = $ticket['assigned_to'] === null ? '' : (string) (int) $ticket['assigned_to'];
$currentStatus = in_array((string) $ticket['status'], $validProcessStatuses, true)
    ? (string) $ticket['status']
    : 'Assigned';
$currentNote = (string) ($ticket['resolution_note'] ?? '');

$activeTab = $isReporter ? 'my' : ($isTechnician ? 'tech' : 'console');
render_header('Report ' . $ticket['ticket_code'], $user, true, $activeTab);
?>
<div class="card" style="<?= $isDeleted ? 'border-color: #fca5a5; background: #fef2f2;' : '' ?>">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
    <h2 style="margin: 0; <?= $isDeleted ? 'color: #b91c1c; text-decoration: line-through;' : '' ?>">
      Report <?= htmlspecialchars((string) $ticket['ticket_code'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string) $ticket['title'], ENT_QUOTES, 'UTF-8') ?>
    </h2>
    <?php if ($isDeleted): ?>
      <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
        Deleted by Reporter
      </span>
    <?php else: ?>
      <span class="badge <?= in_array($ticket['status'], ['In Progress', 'Assigned', 'Invalid'], true) ? 'badge-orange' : '' ?>">
        <?= htmlspecialchars((string) $ticket['status'], ENT_QUOTES, 'UTF-8') ?>
      </span>
    <?php endif; ?>
  </div>

  <?php if ($created && !$isDeleted): ?>
    <div class="alert-success">Report submitted successfully with ID <strong><?= htmlspecialchars((string) $ticket['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> (Status: Open).</div>
  <?php endif; ?>

  <?php if ($deletedSuccess): ?>
    <div class="alert-success">Report deleted. It remains visible as cancelled in red strikethrough.</div>
  <?php endif; ?>

  <?php if ($updated): ?>
    <div class="alert-success">Report updated successfully.</div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($isDeleted): ?>
    <p style="color: #991b1b;"><strong>Reporter:</strong> <?= htmlspecialchars((string) $ticket['reporter_name'], ENT_QUOTES, 'UTF-8') ?></p>
    <div style="margin-top: 10px; padding: 14px; border-radius: 8px; background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; font-size: 13.5px; line-height: 1.55;">
      <strong>Notice: This report has been deleted by the reporter.</strong><br>
      The content, description, and submitted media are hidden and cannot be viewed or processed.
    </div>
    <div style="margin-top: 16px;">
      <a href="index.php" class="btn btn-secondary">Back to Dashboard</a>
    </div>
  <?php else: ?>
    <p><strong>Reporter:</strong> <?= htmlspecialchars((string) $ticket['reporter_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) $ticket['reporter_email'], ENT_QUOTES, 'UTF-8') ?>)</p>
    <p><strong>Building / Location:</strong> <?= htmlspecialchars((string) $ticket['location'], ENT_QUOTES, 'UTF-8') ?></p>
    <p><strong>Category:</strong> <?= htmlspecialchars((string) $ticket['category'], ENT_QUOTES, 'UTF-8') ?></p>
    <p><strong>Review Status:</strong> <?= htmlspecialchars($validDisplay, ENT_QUOTES, 'UTF-8') ?></p>

    <?php if ($ticket['status'] !== 'Invalid'): ?>
      <p><strong>Priority:</strong> <?= htmlspecialchars((string) ($ticket['priority'] ?? 'Not set'), ENT_QUOTES, 'UTF-8') ?></p>
      <p><strong>Assigned Technician / PIC:</strong> <?= htmlspecialchars((string) ($ticket['pic_name'] ?? 'Unassigned'), ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>

    <p><strong>Description:</strong><br><?= nl2br(htmlspecialchars((string) $ticket['description'], ENT_QUOTES, 'UTF-8')) ?></p>

    <?php if (!empty($attachments)): ?>
      <div style="margin-top: 12px;">
        <strong>Submitted Evidence:</strong>
        <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 8px;">
          <?php foreach ($attachments as $att): ?>
            <?php if ($att['media_type'] === 'photo'): ?>
              <a href="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" title="Open full photo">
                <img
                  src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>"
                  alt="<?= htmlspecialchars((string) ($att['original_name'] ?? 'Photo'), ENT_QUOTES, 'UTF-8') ?>"
                  style="width: 130px; height: 130px; object-fit: cover; border-radius: 8px; border: 1px solid #dce3eb; display: block;"
                >
              </a>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>

        <?php foreach ($attachments as $att): ?>
          <?php if ($att['media_type'] === 'video'): ?>
            <div style="margin-top: 10px; max-width: 480px;">
              <video
                controls
                preload="metadata"
                style="width: 100%; border-radius: 8px; border: 1px solid #dce3eb; background: #000;"
              >
                <source src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>">
                Your browser does not support video playback.
              </video>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($currentNote !== ''): ?>
      <div style="margin-top: 14px; padding: 12px 14px; border-radius: 8px; background: <?= $ticket['status'] === 'Invalid' ? '#fff2e7' : '#e8eff6' ?>; border: 1px solid <?= $ticket['status'] === 'Invalid' ? '#fdba74' : '#c5d6e8' ?>;">
        <strong><?= $ticket['status'] === 'Invalid' ? 'Rejection Notes:' : 'Notes / Repair Progress:' ?></strong><br>
        <div style="margin-top: 4px;"><?= nl2br(htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8')) ?></div>
      </div>
    <?php endif; ?>

    <?php if ($isReporter): ?>
      <div style="margin-top: 16px; display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="index.php" class="btn btn-secondary">Back to My Requests</a>
        <?php if ($canDelete): ?>
          <form
            method="POST"
            action=""
            style="margin: 0;"
            onsubmit="return confirm('Are you sure you want to delete this report? It will remain shown as deleted in red strikethrough.');"
          >
            <input type="hidden" name="delete_my_ticket" value="1">
            <button
              type="submit"
              style="background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5;"
            >
              Delete Report
            </button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($isFacilities && !$isDeleted): ?>
  <div class="card">
    <h3 style="margin-top: 0;">Review, Assignment &amp; Status Update</h3>
    <form method="POST" action="" autocomplete="off">
      <div class="form-group">
        <label for="is_valid_report">Valid Report? *</label>
        <select id="is_valid_report" name="is_valid_report" autocomplete="off" required>
          <option value="" <?= $currentValid === '' ? 'selected' : '' ?>>-- Select Valid / Invalid --</option>
          <option value="1" <?= $currentValid === '1' ? 'selected' : '' ?>>Valid</option>
          <option value="0" <?= $currentValid === '0' ? 'selected' : '' ?>>Invalid</option>
        </select>
      </div>

      <div id="detailValidFields" style="display: <?= $currentValid === '1' ? 'block' : 'none' ?>;">
        <div class="form-group">
          <label for="priority">Priority *</label>
          <select id="priority" name="priority" autocomplete="off">
            <option value="" <?= $currentPriority === '' ? 'selected' : '' ?>>-- Select Priority --</option>
            <option value="Low" <?= $currentPriority === 'Low' ? 'selected' : '' ?>>Low</option>
            <option value="Medium" <?= $currentPriority === 'Medium' ? 'selected' : '' ?>>Medium</option>
            <option value="High" <?= $currentPriority === 'High' ? 'selected' : '' ?>>High</option>
            <option value="Critical" <?= $currentPriority === 'Critical' ? 'selected' : '' ?>>Critical</option>
          </select>
        </div>

        <div class="form-group">
          <label for="assigned_to">Assign Technician / PIC *</label>
          <select id="assigned_to" name="assigned_to" autocomplete="off">
            <option value="">-- Select Technician --</option>
            <?php foreach ($technicians as $tech): ?>
              <option value="<?= (int) $tech['id'] ?>" <?= $currentPic === (string) (int) $tech['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars((string) $tech['full_name'], ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="status">Status *</label>
          <select id="status" name="status" autocomplete="off">
            <?php foreach ($validProcessStatuses as $st): ?>
              <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $currentStatus === $st ? 'selected' : '' ?>>
                <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div id="detailNotesGroup" class="form-group" style="display: <?= ($currentValid === '1' || $currentValid === '0') ? 'block' : 'none' ?>;">
        <label for="resolution_note" id="detail_note_label">
          <?= $currentValid === '0' ? 'Rejection Notes (Optional)' : 'Notes (Optional)' ?>
        </label>
        <textarea id="resolution_note" name="resolution_note" rows="3" placeholder="Optional notes..."><?= htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>

      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <button type="submit" class="btn btn-accent">Save Changes</button>
        <a href="index.php" class="btn btn-secondary">Back to Console</a>
      </div>
    </form>
  </div>

  <script>
    (function () {
      const validSel = document.getElementById('is_valid_report');
      const validBox = document.getElementById('detailValidFields');
      const notesBox = document.getElementById('detailNotesGroup');
      const noteLbl = document.getElementById('detail_note_label');
      const prioSel = document.getElementById('priority');
      const picSel = document.getElementById('assigned_to');
      const statusSel = document.getElementById('status');

      function syncDetailFields() {
        if (!validSel) return;
        const v = validSel.value;
        if (v === '1') {
          validBox.style.display = 'block';
          notesBox.style.display = 'block';
          prioSel.required = true;
          picSel.required = true;
          statusSel.required = true;
          noteLbl.textContent = 'Notes (Optional)';
        } else if (v === '0') {
          validBox.style.display = 'none';
          notesBox.style.display = 'block';
          prioSel.required = false;
          picSel.required = false;
          statusSel.required = false;
          noteLbl.textContent = 'Rejection Notes (Optional)';
        } else {
          validBox.style.display = 'none';
          notesBox.style.display = 'none';
          prioSel.required = false;
          picSel.required = false;
          statusSel.required = false;
        }
      }

      if (validSel) {
        validSel.addEventListener('change', syncDetailFields);
        syncDetailFields();
      }
    })();
  </script>

<?php elseif ($isTechnician && !$isDeleted): ?>
  <div class="card">
    <h3 style="margin-top: 0;">Update Repair Progress</h3>
    <form method="POST" action="">
      <div class="form-group">
        <label for="tech_status">Task Status</label>
        <select id="tech_status" name="status">
          <?php foreach ($techStatuses as $st): ?>
            <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $ticket['status'] === $st ? 'selected' : '' ?>>
              <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label for="tech_note">Repair Progress Notes (Optional)</label>
        <textarea id="tech_note" name="resolution_note" rows="3" placeholder="Update on-site repair progress..."><?= htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>

      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <button type="submit" class="btn btn-accent">Save Progress</button>
        <a href="index.php" class="btn btn-secondary">Back to Tasks</a>
      </div>
    </form>
  </div>
<?php endif; ?>

<?php
render_footer(true);