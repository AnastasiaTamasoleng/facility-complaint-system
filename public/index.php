<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$currentUserId = (int) $user['id'];
$role = (string) ($user['role'] ?? 'student');

$defaultViewByRole = [
    'student'          => 'my',
    'lecturer'         => 'my',
    'staff'            => 'my',
    'facilities_staff' => 'console',
    'field_technician' => 'tech',
];

$allowedView = $defaultViewByRole[$role] ?? 'my';
$requestedView = trim((string) ($_GET['view'] ?? ''));

if ($requestedView !== '' && $requestedView !== $allowedView) {
    header('Location: index.php');
    exit;
}

$viewTab = $allowedView;
$isReporter = ($viewTab === 'my');
$isFacilities = ($viewTab === 'console');
$isTechnician = ($viewTab === 'tech');

$buildingFilter = trim((string) ($_GET['building'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$selectedId = isset($_GET['ticket_id']) ? (int) $_GET['ticket_id'] : 0;
$showFilterBar = isset($_GET['filter']) && $_GET['filter'] === '1';

$allStatuses = ['Open', 'In Review', 'Invalid', 'Assigned', 'In Progress', 'Resolved', 'Closed'];
$validProcessStatuses = ['Assigned', 'In Review', 'In Progress', 'Resolved', 'Closed'];
$allowedPriorities = ['Low', 'Medium', 'High', 'Critical'];

$techStmt = $pdo->query("SELECT id, full_name FROM users WHERE role = 'field_technician' ORDER BY full_name ASC");
$technicians = $techStmt->fetchAll();

$panelErrors = [];
$panelSuccess = '';

// Reporter soft-delete (only allowed while still in review / not yet validated or invalidated)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_my_ticket'])) {
    if (!$isReporter) {
        $panelErrors[] = 'Only the reporter can delete their own request.';
    } else {
        $delTicketId = (int) ($_POST['ticket_id'] ?? 0);
        if ($delTicketId <= 0) {
            $panelErrors[] = 'Invalid request selected.';
        } else {
            $chkStmt = $pdo->prepare(
                'SELECT id, reporter_id, is_valid_report, status, deleted_at
                 FROM tickets
                 WHERE id = :id AND reporter_id = :uid
                 LIMIT 1'
            );
            $chkStmt->execute([
                'id'  => $delTicketId,
                'uid' => $currentUserId,
            ]);
            $targetTicket = $chkStmt->fetch();

            if (!$targetTicket) {
                $panelErrors[] = 'Request not found.';
            } elseif (!empty($targetTicket['deleted_at'])) {
                $panelErrors[] = 'This report has already been deleted.';
            } elseif ($targetTicket['is_valid_report'] !== null || !in_array((string) $targetTicket['status'], ['Open', 'In Review'], true)) {
                $panelErrors[] = 'Reports that have already been reviewed (Valid/Invalid) can no longer be deleted.';
            } else {
                $delStmt = $pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = :id AND reporter_id = :uid');
                $delStmt->execute([
                    'id'  => $delTicketId,
                    'uid' => $currentUserId,
                ]);
                $panelSuccess = 'Report deleted. It remains visible on your list as cancelled.';
            }
        }
    }
}

// Technician task completion (only allowed for field_technician on non-deleted valid tickets)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_resolved_ticket'])) {
    if (!$isTechnician) {
        $panelErrors[] = 'Only Field Technicians can mark tasks as resolved.';
    } else {
        $resolveId = (int) ($_POST['ticket_id'] ?? 0);
        $selectedId = $resolveId;
        if ($resolveId > 0) {
            $stmtResolve = $pdo->prepare("UPDATE tickets SET status = 'Resolved' WHERE id = :id AND is_valid_report = 1 AND deleted_at IS NULL");
            $stmtResolve->execute(['id' => $resolveId]);
            $panelSuccess = 'Task status updated to Resolved.';
        }
    }
}

// Facilities Console conditional gate update (blocked if ticket was deleted by reporter)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_update_ticket'])) {
    if (!$isFacilities) {
        $panelErrors[] = 'Only Facilities Staff can process and update tickets.';
    } else {
        $postTicketId = (int) ($_POST['ticket_id'] ?? 0);
        $selectedId = $postTicketId;

        $isValidInput = trim((string) ($_POST['is_valid_report'] ?? ''));
        $priorityInput = trim((string) ($_POST['priority'] ?? ''));
        $assignedToInput = trim((string) ($_POST['assigned_to'] ?? ''));
        $statusInput = trim((string) ($_POST['status'] ?? ''));
        $noteInput = trim((string) ($_POST['resolution_note'] ?? ''));

        if ($postTicketId <= 0) {
            $panelErrors[] = 'No ticket selected.';
        } else {
            $chkDelStmt = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = :id LIMIT 1');
            $chkDelStmt->execute(['id' => $postTicketId]);
            $chkDelRow = $chkDelStmt->fetch();
            if ($chkDelRow && !empty($chkDelRow['deleted_at'])) {
                $panelErrors[] = 'This report was deleted by the reporter and can no longer be viewed or processed.';
            }
        }

        if (empty($panelErrors) && $isValidInput !== '1' && $isValidInput !== '0') {
            $panelErrors[] = 'Please select whether the report is Valid or Invalid.';
        }

        $noteDb = $noteInput !== '' ? $noteInput : null;

        if (empty($panelErrors) && $isValidInput === '0') {
            $upd = $pdo->prepare(
                'UPDATE tickets
                 SET is_valid_report = 0,
                     priority = NULL,
                     assigned_to = NULL,
                     status = :status,
                     resolution_note = :resolution_note
                 WHERE id = :id AND deleted_at IS NULL'
            );
            $upd->execute([
                'status'          => 'Invalid',
                'resolution_note' => $noteDb,
                'id'              => $postTicketId,
            ]);
            $panelSuccess = 'Ticket review saved successfully.';
        } elseif (empty($panelErrors) && $isValidInput === '1') {
            if (!in_array($priorityInput, $allowedPriorities, true)) {
                $panelErrors[] = 'Priority is required for a valid report.';
            }
            if ($assignedToInput === '' || !ctype_digit($assignedToInput)) {
                $panelErrors[] = 'Assign Technician / PIC is required for a valid report.';
            }
            if (!in_array($statusInput, $validProcessStatuses, true)) {
                $panelErrors[] = 'Status is required for a valid report.';
            }

            if (empty($panelErrors)) {
                $upd = $pdo->prepare(
                    'UPDATE tickets
                     SET is_valid_report = 1,
                         priority = :priority,
                         assigned_to = :assigned_to,
                         status = :status,
                         resolution_note = :resolution_note
                     WHERE id = :id AND deleted_at IS NULL'
                );
                $upd->execute([
                    'priority'        => $priorityInput,
                    'assigned_to'     => (int) $assignedToInput,
                    'status'          => $statusInput,
                    'resolution_note' => $noteDb,
                    'id'              => $postTicketId,
                ]);
                $panelSuccess = 'Ticket review saved successfully.';
            }
        }
    }
}

// Facilities Console stats (exclude soft-deleted reports from active counters)
$consoleStats = ['total_tickets' => 0, 'open_tickets' => 0, 'active_tickets' => 0, 'resolved_tickets' => 0, 'high_priority_tickets' => 0];
if ($isFacilities) {
    $consoleStatsStmt = $pdo->query(
        "SELECT
            COUNT(*) AS total_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Open' THEN 1 ELSE 0 END) AS open_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('In Review', 'Assigned', 'In Progress') THEN 1 ELSE 0 END) AS active_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Resolved' THEN 1 ELSE 0 END) AS resolved_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND priority IN ('High', 'Critical') AND status NOT IN ('Resolved', 'Closed', 'Invalid') THEN 1 ELSE 0 END) AS high_priority_tickets
         FROM tickets"
    );
    $consoleStats = $consoleStatsStmt->fetch() ?: $consoleStats;
}

// Reporter (My Requests) stats (exclude deleted from active/resolved counts)
$myStats = ['total_my' => 0, 'active_my' => 0, 'resolved_my' => 0];
if ($isReporter) {
    $myStatsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_my,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('Open', 'In Review', 'Assigned', 'In Progress') THEN 1 ELSE 0 END) AS active_my,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved_my
         FROM tickets
         WHERE reporter_id = :uid"
    );
    $myStatsStmt->execute(['uid' => $currentUserId]);
    $myStats = $myStatsStmt->fetch() ?: $myStats;
}

// Technician stats
$techStats = ['assigned_count' => 0, 'in_progress_count' => 0, 'high_prio_count' => 0];
if ($isTechnician) {
    $techStatsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS assigned_count,
            SUM(CASE WHEN status = 'In Progress' THEN 1 ELSE 0 END) AS in_progress_count,
            SUM(CASE WHEN priority IN ('High', 'Critical') AND status NOT IN ('Resolved', 'Closed', 'Invalid') THEN 1 ELSE 0 END) AS high_prio_count
         FROM tickets
         WHERE deleted_at IS NULL
           AND is_valid_report = 1
           AND assigned_to = :uid
           AND status <> 'Invalid'"
    );
    $techStatsStmt->execute(['uid' => $currentUserId]);
    $techStats = $techStatsStmt->fetch() ?: $techStats;
}

// Main ticket query scoped to role
$sql = 'SELECT t.*,
               u_rep.full_name AS reporter_name,
               u_pic.full_name AS pic_name
        FROM tickets t
        JOIN users u_rep ON u_rep.id = t.reporter_id
        LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
        WHERE 1=1';
$params = [];

if ($isReporter) {
    $sql .= ' AND t.reporter_id = :current_uid';
    $params['current_uid'] = $currentUserId;
} elseif ($isTechnician) {
    $sql .= " AND t.deleted_at IS NULL AND t.is_valid_report = 1 AND t.assigned_to = :current_pic AND t.status <> 'Invalid'";
    $params['current_pic'] = $currentUserId;
}

if ($buildingFilter !== '') {
    $sql .= ' AND t.location LIKE :building';
    $params['building'] = '%' . $buildingFilter . '%';
}

if ($statusFilter !== '' && in_array($statusFilter, $allStatuses, true)) {
    $sql .= ' AND t.status = :status';
    $params['status'] = $statusFilter;
}

if ($searchQuery !== '') {
    $sql .= ' AND (t.ticket_code LIKE :q OR t.title LIKE :q OR t.location LIKE :q)';
    $params['q'] = '%' . $searchQuery . '%';
}

$sql .= ' ORDER BY t.created_at DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tickets = $stmt->fetchAll();

// Selected ticket & attachments for Facilities Console right panel
$activeTicket = null;
$activeAttachments = [];
if ($isFacilities) {
    if ($selectedId > 0) {
        foreach ($tickets as $item) {
            if ((int) $item['id'] === $selectedId) {
                $activeTicket = $item;
                break;
            }
        }
        if (!$activeTicket) {
            $oneStmt = $pdo->prepare(
                'SELECT t.*, u_rep.full_name AS reporter_name, u_pic.full_name AS pic_name
                 FROM tickets t
                 JOIN users u_rep ON u_rep.id = t.reporter_id
                 LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
                 WHERE t.id = :id LIMIT 1'
            );
            $oneStmt->execute(['id' => $selectedId]);
            $activeTicket = $oneStmt->fetch() ?: null;
        }
    }
    if (!$activeTicket && !empty($tickets)) {
        $activeTicket = $tickets[0];
    }

    // Only load attachments if the ticket has NOT been deleted by reporter
    if ($activeTicket && empty($activeTicket['deleted_at'])) {
        $attStmt = $pdo->prepare(
            'SELECT id, media_type, file_path, original_name
             FROM ticket_attachments
             WHERE ticket_id = :tid
             ORDER BY media_type ASC, id ASC'
        );
        $attStmt->execute(['tid' => (int) $activeTicket['id']]);
        $activeAttachments = $attStmt->fetchAll();
    }
}

$firstName = explode(' ', trim((string) $user['full_name']))[0] ?? 'User';

$pageHeadingMap = [
    'console' => 'Facilities Console',
    'my'      => 'My Requests',
    'tech'    => 'Technician Tasks',
];

render_header($pageHeadingMap[$viewTab] ?? 'My Requests', $user, true, $viewTab, $searchQuery);
?>

<?php if ($isReporter): ?>
  <!-- ==================== REPORTER: MY REQUESTS ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Service Request Portal</div>
      <h1 style="margin: 4px 0 4px; font-size: 26px; color: #152232;">How can we help today?</h1>
      <div style="font-size: 13.5px; color: #5b6d80;">Report a campus facility issue and follow its progress from request to resolution.</div>
    </div>
    <a href="ticket_create.php" class="btn btn-accent">+ Report an issue</a>
  </div>

  <?php if ($panelSuccess !== ''): ?>
    <div class="alert-success"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (!empty($panelErrors)): ?>
    <div class="alert-error">
      <?php foreach ($panelErrors as $err): ?>
        <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="card" style="padding: 16px 20px;">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 16px;">
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #173f66;"><?= (int) $myStats['total_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">Total requests</div>
      </div>
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #d96612;"><?= (int) $myStats['active_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">In progress</div>
      </div>
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #173f66;"><?= (int) $myStats['resolved_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">Resolved</div>
      </div>
      <div>
        <div style="font-size: 12px; color: #5b6d80;">Avg. first response</div>
        <div style="font-size: 20px; font-weight: 700; color: #152232; margin-top: 2px;">1h 24m</div>
        <div style="font-size: 11.5px; color: #173f66; margin-top: 2px;">&darr; 18% this month</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px;">
      <div>
        <h2 style="margin: 0; font-size: 17px; color: #152232;">My submitted requests</h2>
        <div style="font-size: 12.5px; color: #5b6d80;">Track updates and repair progress. Reports still in review can be deleted.</div>
      </div>
      <a href="index.php?filter=<?= $showFilterBar ? '0' : '1' ?>" class="btn btn-secondary">Filter</a>
    </div>

    <?php if ($showFilterBar || $buildingFilter !== '' || $statusFilter !== ''): ?>
      <form method="GET" action="index.php" style="display: grid; grid-template-columns: 1fr 180px auto; gap: 8px; align-items: end; margin-bottom: 16px; padding-bottom: 14px; border-bottom: 1px solid #dce3eb;">
        <input type="hidden" name="filter" value="1">
        <div>
          <label for="my_building">Building / Location</label>
          <input type="text" id="my_building" name="building" placeholder="e.g. Science Block" value="<?= htmlspecialchars($buildingFilter, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="my_status">Status</label>
          <select id="my_status" name="status">
            <option value="">All statuses</option>
            <?php foreach ($allStatuses as $st): ?>
              <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $st ? 'selected' : '' ?>>
                <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="display: flex; gap: 6px;">
          <button type="submit">Apply</button>
          <a href="index.php" class="btn btn-secondary">Reset</a>
        </div>
      </form>
    <?php endif; ?>

    <?php if (empty($tickets)): ?>
      <div style="padding: 24px; text-align: center; color: #5b6d80; background: #f5f7fa; border-radius: 8px;">
        You haven't submitted any requests matching this view yet.
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: 10px;">
        <?php foreach ($tickets as $t): ?>
          <?php
          $isDeleted = !empty($t['deleted_at']);
          $canDelete = !$isDeleted
              && $t['is_valid_report'] === null
              && in_array((string) $t['status'], ['Open', 'In Review'], true);

          $hasNote = isset($t['resolution_note']) && trim((string) $t['resolution_note']) !== '';
          if ($isDeleted) {
              $latestNoteText = 'Report deleted by you before review.';
          } elseif ($hasNote) {
              $latestNoteText = (string) $t['resolution_note'];
          } elseif ($t['status'] === 'Invalid') {
              $latestNoteText = 'Marked as invalid by Facilities Staff.';
          } elseif ((int) ($t['is_valid_report'] ?? 0) === 1) {
              $latestNoteText = 'Validated. Assigned to ' . ($t['pic_name'] ?? 'Technician') . '.';
          } else {
              $latestNoteText = 'Awaiting facilities review.';
          }
          ?>
          <div style="display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; padding: 14px 16px; border: 1px solid <?= $isDeleted ? '#fca5a5' : '#dce3eb' ?>; border-radius: 10px; background: <?= $isDeleted ? '#fef2f2' : '#ffffff' ?>;">
            <?php if ($isDeleted): ?>
              <div style="min-width: 220px; flex: 1; color: #b91c1c;">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <span style="font-size: 15px; font-weight: 700; color: #b91c1c; text-decoration: line-through;">
                    <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                  <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 2px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
                    Deleted
                  </span>
                </div>
                <div style="font-size: 12.5px; color: #b91c1c; text-decoration: line-through; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div style="font-size: 11.5px; color: #b91c1c; text-decoration: line-through; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>

              <div style="max-width: 340px; text-align: left;">
                <div style="font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: #b91c1c;">Status</div>
                <div style="font-size: 12.5px; color: #b91c1c; font-weight: 600; margin-top: 2px;">
                  <?= htmlspecialchars($latestNoteText, ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
            <?php else: ?>
              <a
                href="ticket_detail.php?id=<?= (int) $t['id'] ?>"
                style="min-width: 220px; flex: 1; text-decoration: none; color: inherit; display: block;"
              >
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <span style="font-size: 15px; font-weight: 700; color: #152232;"><?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?></span>
                  <span class="badge <?= in_array($t['status'], ['In Progress', 'Assigned', 'Invalid'], true) ? 'badge-orange' : '' ?>">
                    <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                </div>
                <div style="font-size: 12.5px; color: #5b6d80; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?>
                </div>
              </a>

              <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
                <div style="max-width: 300px; text-align: left;">
                  <div style="font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: #5b6d80;">
                    <?= $t['status'] === 'Invalid' ? 'Review Note' : 'Latest Note' ?>
                  </div>
                  <div style="font-size: 12.5px; color: #152232; margin-top: 2px;">
                    <?= htmlspecialchars($latestNoteText, ENT_QUOTES, 'UTF-8') ?>
                  </div>
                </div>

                <?php if ($canDelete): ?>
                  <form
                    method="POST"
                    action="index.php"
                    style="margin: 0;"
                    onsubmit="return confirm('Are you sure you want to delete this report? It will remain shown as deleted in red strikethrough.');"
                  >
                    <input type="hidden" name="delete_my_ticket" value="1">
                    <input type="hidden" name="ticket_id" value="<?= (int) $t['id'] ?>">
                    <button
                      type="submit"
                      style="background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 6px 12px; font-size: 12px; border-radius: 7px;"
                    >
                      Delete
                    </button>
                  </form>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

<?php elseif ($isTechnician): ?>
  <!-- ==================== FIELD TECHNICIAN: TECHNICIAN TASKS ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Technician Workspace</div>
      <h1 style="margin: 4px 0 4px; font-size: 26px; color: #152232;">Today's assigned work</h1>
      <div style="font-size: 13.5px; color: #5b6d80;">Validated tasks assigned to <?= htmlspecialchars((string) $user['full_name'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= count($tickets) ?> tasks.</div>
    </div>
    <span class="badge">ON SHIFT</span>
  </div>

  <?php if ($panelSuccess !== ''): ?>
    <div class="alert-success"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (!empty($panelErrors)): ?>
    <div class="alert-error">
      <?php foreach ($panelErrors as $err): ?>
        <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="card" style="padding: 14px 20px;">
    <div style="display: flex; flex-wrap: wrap; gap: 28px; align-items: center;">
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #173f66;"><?= (int) $techStats['assigned_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">Assigned</span>
      </div>
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #d96612;"><?= (int) $techStats['in_progress_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">In progress</span>
      </div>
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #173f66;"><?= (int) $techStats['high_prio_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">High priority</span>
      </div>
    </div>
  </div>

  <div style="display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); gap: 18px; align-items: start;">
    <div style="display: flex; flex-direction: column; gap: 12px;">
      <?php if (empty($tickets)): ?>
        <div class="card" style="text-align: center; padding: 36px 20px; color: #5b6d80;">
          No validated tasks assigned to you right now.
        </div>
      <?php else: ?>
        <?php $idx = 1; foreach ($tickets as $t): ?>
          <div class="card" style="margin-bottom: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
              <span style="font-size: 20px; font-weight: 700; color: #173f66;"><?= str_pad((string) $idx++, 2, '0', STR_PAD_LEFT) ?></span>
              <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                <?php if (!empty($t['priority'])): ?>
                  <span class="badge <?= in_array($t['priority'], ['High', 'Critical'], true) ? 'badge-orange' : '' ?>">
                    <?= htmlspecialchars((string) $t['priority'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                <?php endif; ?>
                <span class="badge <?= in_array($t['status'], ['In Progress', 'Assigned'], true) ? 'badge-orange' : '' ?>">
                  <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                </span>
              </div>
            </div>

            <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #5b6d80; margin-top: 8px;">
              <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
            </div>

            <h3 style="margin: 4px 0 8px; font-size: 17px; color: #152232;">
              <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>" style="color: inherit; text-decoration: none;">
                <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            </h3>

            <div style="background: #f5f7fa; border-radius: 8px; padding: 8px 12px; font-size: 12.5px; color: #152232; margin-bottom: 8px;">
              <span style="font-size: 11px; color: #5b6d80; display: block;">Service location</span>
              <strong><?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?></strong>
            </div>

            <div style="font-size: 13px; color: #5b6d80; line-height: 1.5; margin-bottom: 12px;">
              <?= htmlspecialchars((string) $t['description'], ENT_QUOTES, 'UTF-8') ?>
            </div>

            <div style="border: 1px solid #dce3eb; border-radius: 8px; padding: 10px 12px; background: #fafbfd; margin-bottom: 12px;">
              <div style="font-size: 11px; font-weight: 700; color: #173f66; margin-bottom: 3px;">Repair progress</div>
              <div style="font-size: 12.5px; color: #5b6d80;">
                <?= htmlspecialchars((string) ($t['resolution_note'] !== null && $t['resolution_note'] !== '' ? $t['resolution_note'] : 'No progress note recorded yet.'), ENT_QUOTES, 'UTF-8') ?>
              </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; border-top: 1px solid #eef2f6; padding-top: 10px;">
              <div style="font-size: 12px; color: #5b6d80;">
                PIC: <strong><?= htmlspecialchars((string) ($t['pic_name'] ?? 'Unassigned'), ENT_QUOTES, 'UTF-8') ?></strong>
              </div>
              <div style="display: flex; gap: 8px;">
                <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>" class="btn btn-secondary" style="padding: 6px 12px; font-size: 12.5px;">View &amp; update</a>
                <?php if ($t['status'] !== 'Resolved' && $t['status'] !== 'Closed'): ?>
                  <form method="POST" action="index.php" style="margin: 0;">
                    <input type="hidden" name="mark_resolved_ticket" value="1">
                    <input type="hidden" name="ticket_id" value="<?= (int) $t['id'] ?>">
                    <button type="submit" class="btn btn-accent" style="padding: 6px 12px; font-size: 12.5px;">Mark resolved</button>
                  </form>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="card" style="text-align: center; padding: 36px 22px; margin-bottom: 0;">
      <div style="width: 44px; height: 44px; border-radius: 50%; background: #e8eff6; color: #173f66; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 18px; margin-bottom: 10px;">&#10003;</div>
      <div style="font-size: 15px; font-weight: 700; color: #152232;">You're all caught up after these tasks</div>
      <div style="font-size: 12.5px; color: #5b6d80; margin-top: 4px;">Validated assignments from Facilities Staff will appear here automatically.</div>
    </div>
  </div>

<?php else: ?>
  <!-- ==================== FACILITIES STAFF: FACILITIES CONSOLE ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Live Operations</div>
      <h1 style="margin: 4px 0 4px; font-size: 24px; color: #152232;">Good morning, <?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?></h1>
      <div style="font-size: 13.5px; color: #5b6d80;">Here's what needs the team's attention today.</div>
    </div>
    <span class="badge">&bull; Live &bull; Updated just now</span>
  </div>

  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 20px;">
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">Open requests</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #173f66;"><?= str_pad((string) (int) $consoleStats['open_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Awaiting review & triage</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">In progress</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #d96612;"><?= str_pad((string) (int) $consoleStats['active_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #d96612; margin-top: 4px;">Active technician work</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">Resolved</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #173f66;"><?= str_pad((string) (int) $consoleStats['resolved_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Completed repairs</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">High priority</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #d96612;"><?= str_pad((string) (int) $consoleStats['high_priority_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Needs attention</div>
    </div>
  </div>

  <div style="display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1.15fr); gap: 18px; align-items: start;">
    <div class="card" style="margin-bottom: 0;">
      <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px;">
        <div>
          <h2 style="margin: 0; font-size: 17px; color: #152232;">Active requests</h2>
          <div style="font-size: 12.5px; color: #5b6d80;"><?= count($tickets) ?> requests matching current view</div>
        </div>
        <span class="badge">All tickets</span>
      </div>

      <form method="GET" action="index.php" style="display: grid; grid-template-columns: 1fr 150px auto; gap: 8px; align-items: end; margin-bottom: 14px;">
        <?php if ($searchQuery !== ''): ?>
          <input type="hidden" name="q" value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>">
        <?php endif; ?>
        <div>
          <label for="building">Building / Location</label>
          <input type="text" id="building" name="building" placeholder="e.g. Building A" value="<?= htmlspecialchars($buildingFilter, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="status">Status</label>
          <select id="status" name="status">
            <option value="">All statuses</option>
            <?php foreach ($allStatuses as $st): ?>
              <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $st ? 'selected' : '' ?>>
                <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="display: flex; gap: 6px;">
          <button type="submit">Filter</button>
          <a href="index.php" class="btn btn-secondary">Reset</a>
        </div>
      </form>

      <?php if (empty($tickets)): ?>
        <div style="padding: 24px; text-align: center; color: #5b6d80; background: #f5f7fa; border-radius: 8px;">
          No tickets match the current filters.
        </div>
      <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 10px;">
          <?php foreach ($tickets as $t): ?>
            <?php
            $isSelected = $activeTicket && ((int) $activeTicket['id'] === (int) $t['id']);
            $tDeleted = !empty($t['deleted_at']);
            ?>
            <a
              href="index.php?ticket_id=<?= (int) $t['id'] ?>&building=<?= urlencode($buildingFilter) ?>&status=<?= urlencode($statusFilter) ?>&q=<?= urlencode($searchQuery) ?>"
              style="display: block; text-decoration: none; color: inherit; padding: 14px; border-radius: 9px; border: 1px solid <?= $tDeleted ? ($isSelected ? '#b91c1c' : '#fca5a5') : ($isSelected ? '#173f66' : '#dce3eb') ?>; background: <?= $tDeleted ? '#fef2f2' : ($isSelected ? '#f8fbff' : '#ffffff') ?>;"
            >
              <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;">
                <div>
                  <?php if ($tDeleted): ?>
                    <div style="font-size: 14.5px; font-weight: 700; color: #b91c1c; text-decoration: line-through;">
                      <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 12px; color: #b91c1c; margin-top: 4px;">
                      <strong><?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> &bull; Reporter: <?= htmlspecialchars((string) $t['reporter_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 11.5px; color: #b91c1c; font-weight: 600; margin-top: 3px;">
                      Notice: Report deleted by reporter (content hidden)
                    </div>
                  <?php else: ?>
                    <div style="font-size: 14.5px; font-weight: 700; color: #152232;"><?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">
                      <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
                      <strong><?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> &bull; Reporter: <?= htmlspecialchars((string) $t['reporter_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                  <?php endif; ?>
                </div>

                <?php if ($tDeleted): ?>
                  <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
                    Deleted by Reporter
                  </span>
                <?php else: ?>
                  <span class="badge <?= in_array($t['status'], ['In Progress', 'Assigned', 'Invalid'], true) ? 'badge-orange' : '' ?>">
                    <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                <?php endif; ?>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Right Detail, Evidence Viewer & Conditional Review Gate Panel -->
    <div class="card" style="margin-bottom: 0;">
      <?php if (!$activeTicket): ?>
        <h2 style="margin: 0 0 8px; font-size: 17px;">Ticket details</h2>
        <div style="color: #5b6d80; font-size: 13.5px;">Select a ticket on the left to review and process.</div>
      <?php elseif (!empty($activeTicket['deleted_at'])): ?>
        <!-- Deleted report notice: details, attachments, and review form are completely hidden -->
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-bottom: 10px;">
          <div>
            <div style="font-size: 11.5px; font-weight: 700; color: #b91c1c;"><?= htmlspecialchars((string) $activeTicket['ticket_code'], ENT_QUOTES, 'UTF-8') ?></div>
            <h2 style="margin: 2px 0 0; font-size: 17px; color: #b91c1c; text-decoration: line-through;">
              <?= htmlspecialchars((string) $activeTicket['title'], ENT_QUOTES, 'UTF-8') ?>
            </h2>
          </div>
          <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
            Deleted by Reporter
          </span>
        </div>

        <div style="font-size: 12px; color: #5b6d80; padding-bottom: 12px; border-bottom: 1px solid #fca5a5;">
          Reported by <strong><?= htmlspecialchars((string) $activeTicket['reporter_name'], ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <div style="margin-top: 14px; background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; border-radius: 8px; padding: 14px; font-size: 13.5px; line-height: 1.55;">
          <strong>Notice: This report has been deleted by the reporter.</strong><br>
          Report details, description, and submitted media are hidden and no further review action is required.
        </div>
      <?php else: ?>
        <?php
        $cValid = $activeTicket['is_valid_report'] === null ? '' : (string) (int) $activeTicket['is_valid_report'];
        $cPriority = (string) ($activeTicket['priority'] ?? '');
        $cPic = $activeTicket['assigned_to'] === null ? '' : (string) (int) $activeTicket['assigned_to'];
        $cStatus = in_array((string) $activeTicket['status'], $validProcessStatuses, true)
            ? (string) $activeTicket['status']
            : 'Assigned';
        $cNote = (string) ($activeTicket['resolution_note'] ?? '');
        ?>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-bottom: 8px;">
          <div>
            <div style="font-size: 11.5px; font-weight: 700; color: #5b6d80;"><?= htmlspecialchars((string) $activeTicket['ticket_code'], ENT_QUOTES, 'UTF-8') ?></div>
            <h2 style="margin: 2px 0 0; font-size: 17px; color: #152232;"><?= htmlspecialchars((string) $activeTicket['title'], ENT_QUOTES, 'UTF-8') ?></h2>
          </div>
          <span class="badge <?= in_array((string) $activeTicket['status'], ['In Progress', 'Assigned', 'Invalid'], true) ? 'badge-orange' : '' ?>">
            <?= htmlspecialchars((string) $activeTicket['status'], ENT_QUOTES, 'UTF-8') ?>
          </span>
        </div>

        <div style="font-size: 12px; color: #5b6d80; padding-bottom: 12px; border-bottom: 1px solid #dce3eb;">
          <?= htmlspecialchars((string) $activeTicket['location'], ENT_QUOTES, 'UTF-8') ?> &bull; Reported by <strong><?= htmlspecialchars((string) $activeTicket['reporter_name'], ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <?php if ($panelSuccess !== ''): ?>
          <div class="alert-success" style="margin-top: 12px;"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if (!empty($panelErrors)): ?>
          <div class="alert-error" style="margin-top: 12px;">
            <?php foreach ($panelErrors as $err): ?>
              <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div style="margin-top: 12px;">
          <div style="font-size: 11.5px; font-weight: 700; color: #173f66; margin-bottom: 4px;">Issue details</div>
          <div style="font-size: 13px; color: #152232; line-height: 1.5; background: #f5f7fa; padding: 10px 12px; border-radius: 8px;">
            <?= nl2br(htmlspecialchars((string) $activeTicket['description'], ENT_QUOTES, 'UTF-8')) ?>
          </div>
        </div>

        <?php if (!empty($activeAttachments)): ?>
          <div style="margin-top: 12px;">
            <div style="font-size: 11.5px; font-weight: 700; color: #173f66; margin-bottom: 6px;">Submitted Evidence (Photos &amp; Video)</div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
              <?php foreach ($activeAttachments as $att): ?>
                <?php if ($att['media_type'] === 'photo'): ?>
                  <a href="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" title="Open full photo">
                    <img
                      src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>"
                      alt="<?= htmlspecialchars((string) ($att['original_name'] ?? 'Photo'), ENT_QUOTES, 'UTF-8') ?>"
                      style="width: 96px; height: 96px; object-fit: cover; border-radius: 8px; border: 1px solid #dce3eb; display: block;"
                    >
                  </a>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>

            <?php foreach ($activeAttachments as $att): ?>
              <?php if ($att['media_type'] === 'video'): ?>
                <div style="margin-top: 8px;">
                  <video
                    controls
                    preload="metadata"
                    style="width: 100%; max-height: 220px; border-radius: 8px; border: 1px solid #dce3eb; background: #000;"
                  >
                    <source src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>">
                    Your browser does not support video playback.
                  </video>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="POST" action="index.php?ticket_id=<?= (int) $activeTicket['id'] ?>" style="margin-top: 14px;" id="consoleReviewForm">
          <input type="hidden" name="quick_update_ticket" value="1">
          <input type="hidden" name="ticket_id" value="<?= (int) $activeTicket['id'] ?>">

          <!-- Step 1: Valid Report? (Always shown first, required) -->
          <div class="form-group">
            <label for="q_valid">Valid Report? *</label>
            <select id="q_valid" name="is_valid_report" required>
              <option value="" <?= $cValid === '' ? 'selected' : '' ?>>-- Select Valid / Invalid --</option>
              <option value="1" <?= $cValid === '1' ? 'selected' : '' ?>>Valid</option>
              <option value="0" <?= $cValid === '0' ? 'selected' : '' ?>>Invalid</option>
            </select>
          </div>

          <!-- Branch: Valid -> Priority, Technician/PIC, Status (all required) -->
          <div id="validFieldsGroup" style="display: <?= $cValid === '1' ? 'block' : 'none' ?>;">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
              <div class="form-group">
                <label for="q_priority">Priority *</label>
                <select id="q_priority" name="priority">
                  <option value="" <?= $cPriority === '' ? 'selected' : '' ?>>Select priority</option>
                  <option value="Low" <?= $cPriority === 'Low' ? 'selected' : '' ?>>Low</option>
                  <option value="Medium" <?= $cPriority === 'Medium' ? 'selected' : '' ?>>Medium</option>
                  <option value="High" <?= $cPriority === 'High' ? 'selected' : '' ?>>High</option>
                  <option value="Critical" <?= $cPriority === 'Critical' ? 'selected' : '' ?>>Critical</option>
                </select>
              </div>

              <div class="form-group">
                <label for="q_pic">Assign Technician / PIC *</label>
                <select id="q_pic" name="assigned_to">
                  <option value="">Select technician</option>
                  <?php foreach ($technicians as $tech): ?>
                    <option value="<?= (int) $tech['id'] ?>" <?= $cPic === (string) (int) $tech['id'] ? 'selected' : '' ?>>
                      <?= htmlspecialchars((string) $tech['full_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label for="q_status">Status *</label>
              <select id="q_status" name="status">
                <?php foreach ($validProcessStatuses as $st): ?>
                  <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $cStatus === $st ? 'selected' : '' ?>>
                    <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <!-- Shared optional Notes (shown once either Valid or Invalid is chosen) -->
          <div id="notesFieldGroup" class="form-group" style="display: <?= ($cValid === '1' || $cValid === '0') ? 'block' : 'none' ?>;">
            <label for="q_note" id="q_note_label">
              <?= $cValid === '0' ? 'Rejection Notes (Optional)' : 'Notes (Optional)' ?>
            </label>
            <textarea
              id="q_note"
              name="resolution_note"
              rows="3"
              placeholder="<?= $cValid === '0' ? 'Optional: explain why this report is marked invalid...' : 'Optional: add instructions or repair notes...' ?>"
            ><?= htmlspecialchars($cNote, ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>

          <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <a href="ticket_detail.php?id=<?= (int) $activeTicket['id'] ?>" class="btn btn-secondary">Full detail page</a>
            <button type="submit" class="btn btn-accent">Save changes</button>
          </div>
        </form>

        <script>
          (function () {
            const validSelect = document.getElementById('q_valid');
            const validGroup = document.getElementById('validFieldsGroup');
            const notesGroup = document.getElementById('notesFieldGroup');
            const noteLabel = document.getElementById('q_note_label');
            const noteTextarea = document.getElementById('q_note');
            const prioSelect = document.getElementById('q_priority');
            const picSelect = document.getElementById('q_pic');
            const statusSelect = document.getElementById('q_status');

            function syncGateFields() {
              if (!validSelect) return;
              const val = validSelect.value;

              if (val === '1') {
                validGroup.style.display = 'block';
                notesGroup.style.display = 'block';
                prioSelect.required = true;
                picSelect.required = true;
                statusSelect.required = true;
                noteLabel.textContent = 'Notes (Optional)';
                noteTextarea.placeholder = 'Optional: add instructions or repair notes...';
              } else if (val === '0') {
                validGroup.style.display = 'none';
                notesGroup.style.display = 'block';
                prioSelect.required = false;
                picSelect.required = false;
                statusSelect.required = false;
                noteLabel.textContent = 'Rejection Notes (Optional)';
                noteTextarea.placeholder = 'Optional: explain why this report is marked invalid...';
              } else {
                validGroup.style.display = 'none';
                notesGroup.style.display = 'none';
                prioSelect.required = false;
                picSelect.required = false;
                statusSelect.required = false;
              }
            }

            if (validSelect) {
              validSelect.addEventListener('change', syncGateFields);
              syncGateFields();
            }
          })();
        </script>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php
render_footer(true);