<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$role = (string) ($user['role'] ?? 'student');

if (!in_array($role, ['student', 'lecturer', 'staff'], true)) {
    header('Location: index.php');
    exit;
}

$errors = [];

$categories = [
    'General',
    'Electrical / AC',
    'Plumbing',
    'Furniture',
    'IT / Network',
    'Cleaning / Safety',
];

$title = '';
$location = '';
$category = trim((string) ($_GET['category'] ?? 'General'));
if (!in_array($category, $categories, true)) {
    $category = 'General';
}
$description = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $location = trim((string) ($_POST['location'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? 'General'));
    $description = trim((string) ($_POST['description'] ?? ''));

    if ($title === '') {
        $errors[] = 'Issue title is required.';
    }
    if ($location === '') {
        $errors[] = 'Building / location is required.';
    }
    if (!in_array($category, $categories, true)) {
        $errors[] = 'Please select a valid category.';
    }
    if ($description === '') {
        $errors[] = 'Issue description is required.';
    }

    // Validate Photos (Required: minimum 1, maximum 3)
    $validPhotos = [];
    $allowedPhotoMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    if (isset($_FILES['photos']) && is_array($_FILES['photos']['name'] ?? null)) {
        $photoCount = count($_FILES['photos']['name']);
        $finfo = new finfo(FILEINFO_MIME_TYPE);

        for ($i = 0; $i < $photoCount; $i++) {
            $errCode = (int) ($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($errCode === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($errCode !== UPLOAD_ERR_OK) {
                $errors[] = 'One of the photos failed to upload. Please try again.';
                continue;
            }

            $tmpPath = (string) ($_FILES['photos']['tmp_name'][$i] ?? '');
            $origName = (string) ($_FILES['photos']['name'][$i] ?? 'photo');
            $size = (int) ($_FILES['photos']['size'][$i] ?? 0);

            if ($size > 8 * 1024 * 1024) {
                $errors[] = 'Each photo must be 8 MB or smaller (' . $origName . ').';
                continue;
            }

            $mime = $finfo->file($tmpPath);
            if (!is_string($mime) || !isset($allowedPhotoMimes[$mime])) {
                $errors[] = 'Only JPG, PNG, WEBP, or GIF images are allowed (' . $origName . ').';
                continue;
            }

            $validPhotos[] = [
                'tmp_name'  => $tmpPath,
                'orig_name' => $origName,
                'ext'       => $allowedPhotoMimes[$mime],
            ];
        }
    }

    if (count($validPhotos) < 1) {
        $errors[] = 'Please attach at least 1 photo of the facility issue.';
    } elseif (count($validPhotos) > 3) {
        $errors[] = 'You can attach a maximum of 3 photos.';
    }

    // Validate Video (Optional: maximum 1)
    $validVideo = null;
    $allowedVideoMimes = [
        'video/mp4'        => 'mp4',
        'video/webm'       => 'webm',
        'video/quicktime'  => 'mov',
    ];

    if (isset($_FILES['video']) && is_array($_FILES['video']) && (int) ($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $vErr = (int) $_FILES['video']['error'];
        $vTmp = (string) ($_FILES['video']['tmp_name'] ?? '');
        $vOrig = (string) ($_FILES['video']['name'] ?? 'video');
        $vSize = (int) ($_FILES['video']['size'] ?? 0);

        if ($vErr !== UPLOAD_ERR_OK) {
            $errors[] = 'Video upload failed (file may exceed server upload limit).';
        } elseif ($vSize > 25 * 1024 * 1024) {
            $errors[] = 'Video must be 25 MB or smaller.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $vMime = $finfo->file($vTmp);
            if (!is_string($vMime) || !isset($allowedVideoMimes[$vMime])) {
                $errors[] = 'Only MP4, WEBM, or MOV videos are allowed.';
            } else {
                $validVideo = [
                    'tmp_name'  => $vTmp,
                    'orig_name' => $vOrig,
                    'ext'       => $allowedVideoMimes[$vMime],
                ];
            }
        }
    }

    if (empty($errors)) {
        $uploadDir = __DIR__ . '/uploads/tickets';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        $ticketCode = 'TCK-' . date('Ymd') . '-' . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        $savedFiles = [];

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO tickets (ticket_code, reporter_id, title, location, category, description, status)
                 VALUES (:ticket_code, :reporter_id, :title, :location, :category, :description, :status)'
            );
            $stmt->execute([
                'ticket_code' => $ticketCode,
                'reporter_id' => (int) $user['id'],
                'title'       => $title,
                'location'    => $location,
                'category'    => $category,
                'description' => $description,
                'status'      => 'Open',
            ]);

            $newId = (int) $pdo->lastInsertId();
            $attStmt = $pdo->prepare(
                'INSERT INTO ticket_attachments (ticket_id, media_type, file_path, original_name)
                 VALUES (:ticket_id, :media_type, :file_path, :original_name)'
            );

            foreach ($validPhotos as $idx => $p) {
                $fileName = 'tck_' . $newId . '_photo_' . ($idx + 1) . '_' . time() . '_' . random_int(100, 999) . '.' . $p['ext'];
                $targetFull = $uploadDir . '/' . $fileName;
                if (!move_uploaded_file($p['tmp_name'], $targetFull)) {
                    throw new RuntimeException('Failed to save uploaded photo.');
                }
                $relPath = 'uploads/tickets/' . $fileName;
                $savedFiles[] = $targetFull;

                $attStmt->execute([
                    'ticket_id'     => $newId,
                    'media_type'    => 'photo',
                    'file_path'     => $relPath,
                    'original_name' => $p['orig_name'],
                ]);
            }

            if ($validVideo !== null) {
                $vFileName = 'tck_' . $newId . '_video_' . time() . '_' . random_int(100, 999) . '.' . $validVideo['ext'];
                $vTargetFull = $uploadDir . '/' . $vFileName;
                if (!move_uploaded_file($validVideo['tmp_name'], $vTargetFull)) {
                    throw new RuntimeException('Failed to save uploaded video.');
                }
                $vRelPath = 'uploads/tickets/' . $vFileName;
                $savedFiles[] = $vTargetFull;

                $attStmt->execute([
                    'ticket_id'     => $newId,
                    'media_type'    => 'video',
                    'file_path'     => $vRelPath,
                    'original_name' => $validVideo['orig_name'],
                ]);
            }

            $pdo->commit();
            header('Location: ticket_detail.php?id=' . $newId . '&created=1');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($savedFiles as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            $errors[] = 'Failed to submit report and attachments. Please try again.';
        }
    }
}

render_header('Create Facility Report', $user, true, 'my');
?>
<div class="card" style="max-width: 720px; margin: 0 auto;">
  <div style="margin-bottom: 14px;">
    <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Service Request Portal</div>
    <h2 style="margin: 4px 0 4px;">Create Facility Report</h2>
    <div style="font-size: 13px; color: #5b6d80;">Fill in the facility issue details and attach evidence photos/video.</div>
  </div>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="" enctype="multipart/form-data">
    <div class="form-group">
      <label for="title">Issue Title *</label>
      <input
        type="text"
        id="title"
        name="title"
        placeholder="e.g. AC leaking in Room 302"
        value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>"
        required
      >
    </div>

    <div class="form-group">
      <label for="location">Building / Location *</label>
      <input
        type="text"
        id="location"
        name="location"
        placeholder="e.g. Building A, 3rd Floor, Room 302"
        value="<?= htmlspecialchars($location, ENT_QUOTES, 'UTF-8') ?>"
        required
      >
    </div>

    <div class="form-group">
      <label for="category">Category *</label>
      <select id="category" name="category">
        <?php foreach ($categories as $cat): ?>
          <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>" <?= $category === $cat ? 'selected' : '' ?>>
            <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-group">
      <label for="description">Description *</label>
      <textarea
        id="description"
        name="description"
        rows="4"
        placeholder="Describe the facility problem clearly..."
        required
      ><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
    </div>

    <div class="form-group">
      <label for="photos">Photos * (Minimum 1, Maximum 3 — JPG, PNG, WEBP, GIF)</label>
      <input
        type="file"
        id="photos"
        name="photos[]"
        accept="image/jpeg,image/png,image/webp,image/gif"
        multiple
        required
      >
      <div id="photoPreviewWrap" style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px;"></div>
    </div>

    <div class="form-group">
      <label for="video">Video (Optional, Maximum 1 — MP4, WEBM, MOV)</label>
      <input
        type="file"
        id="video"
        name="video"
        accept="video/mp4,video/webm,video/quicktime"
      >
      <div id="videoInfoText" style="font-size: 12px; color: #5b6d80; margin-top: 6px;"></div>
    </div>

    <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 16px;">
      <button type="submit" class="btn btn-accent">Submit Report</button>
      <a href="index.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<script>
  (function () {
    const photoInput = document.getElementById('photos');
    const photoWrap = document.getElementById('photoPreviewWrap');
    const videoInput = document.getElementById('video');
    const videoInfo = document.getElementById('videoInfoText');

    if (photoInput && photoWrap) {
      photoInput.addEventListener('change', function () {
        photoWrap.innerHTML = '';
        const files = Array.from(photoInput.files || []);
        if (files.length > 3) {
          alert('Maximum 3 photos allowed. Please select 1 to 3 photos.');
          photoInput.value = '';
          return;
        }
        files.forEach(function (file) {
          const reader = new FileReader();
          reader.onload = function (e) {
            if (!e.target || typeof e.target.result !== 'string') return;
            const img = document.createElement('img');
            img.src = e.target.result;
            img.alt = file.name;
            img.style.width = '92px';
            img.style.height = '92px';
            img.style.objectFit = 'cover';
            img.style.borderRadius = '8px';
            img.style.border = '1px solid #dce3eb';
            photoWrap.appendChild(img);
          };
          reader.readAsDataURL(file);
        });
      });
    }

    if (videoInput && videoInfo) {
      videoInput.addEventListener('change', function () {
        const file = videoInput.files && videoInput.files[0];
        if (!file) {
          videoInfo.textContent = '';
          return;
        }
        const mb = (file.size / (1024 * 1024)).toFixed(2);
        videoInfo.textContent = 'Selected video: ' + file.name + ' (' + mb + ' MB)';
      });
    }
  })();
</script>
<?php
render_footer(true);