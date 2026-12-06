<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$errors = [];
$success = false;

$allowRoleSwitch = defined('ALLOW_ROLE_SWITCH_DEV') && ALLOW_ROLE_SWITCH_DEV === true;
$availableRoles = [
    'student'          => 'Student (Reporter)',
    'lecturer'         => 'Lecturer (Reporter)',
    'staff'            => 'Staff (Reporter)',
    'facilities_staff' => 'Facilities Staff',
    'field_technician' => 'Field Technician',
];

$fullName = (string) $user['full_name'];
$phone = (string) ($user['phone'] ?? '');
$roleValue = (string) ($user['role'] ?? 'student');
$avatarPath = (string) ($user['avatar_path'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($fullName === '') {
        $errors[] = 'Full name is required.';
    }

    if ($allowRoleSwitch && isset($_POST['role'])) {
        $submittedRole = trim((string) $_POST['role']);
        if (!array_key_exists($submittedRole, $availableRoles)) {
            $errors[] = 'Invalid role selected.';
        } else {
            $roleValue = $submittedRole;
        }
    }

    $newAvatarRelPath = null;
    $hasUploadedAvatar = isset($_FILES['avatar']) && is_array($_FILES['avatar']) && (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($hasUploadedAvatar) {
        $fileErr = (int) $_FILES['avatar']['error'];
        $fileTmp = (string) ($_FILES['avatar']['tmp_name'] ?? '');
        $fileSize = (int) ($_FILES['avatar']['size'] ?? 0);

        if ($fileErr !== UPLOAD_ERR_OK) {
            $errors[] = 'Failed to upload profile photo. Please try again.';
        } elseif ($fileSize > 5 * 1024 * 1024) {
            $errors[] = 'Profile photo must be 5 MB or smaller.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($fileTmp);

            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];

            if (!is_string($mime) || !isset($allowedMimes[$mime])) {
                $errors[] = 'Only JPG, PNG, WEBP, or GIF images are allowed.';
            } else {
                $uploadDir = __DIR__ . '/uploads/avatars';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }

                $ext = $allowedMimes[$mime];
                $fileName = 'avatar_' . (int) $user['id'] . '_' . time() . '_' . random_int(1000, 9999) . '.' . $ext;
                $targetFullPath = $uploadDir . '/' . $fileName;

                if (!move_uploaded_file($fileTmp, $targetFullPath)) {
                    $errors[] = 'Could not save uploaded photo to server.';
                } else {
                    $newAvatarRelPath = 'uploads/avatars/' . $fileName;
                }
            }
        }
    }

    if (empty($errors)) {
        $setClauses = [
            'full_name = :full_name',
            'phone = :phone',
        ];
        $params = [
            'id'        => (int) $user['id'],
            'full_name' => $fullName,
            'phone'     => $phone !== '' ? $phone : null,
        ];

        if ($allowRoleSwitch) {
            $setClauses[] = 'role = :role';
            $params['role'] = $roleValue;
        }

        if ($newAvatarRelPath !== null) {
            $setClauses[] = 'avatar_path = :avatar_path';
            $params['avatar_path'] = $newAvatarRelPath;
        }

        $oldAvatar = (string) ($user['avatar_path'] ?? '');
        $sql = 'UPDATE users SET ' . implode(', ', $setClauses) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        if ($newAvatarRelPath !== null && $oldAvatar !== '' && str_starts_with($oldAvatar, 'uploads/avatars/')) {
            $oldFull = __DIR__ . '/' . $oldAvatar;
            if (is_file($oldFull)) {
                @unlink($oldFull);
            }
        }

        $success = true;
        $user = require_login($pdo);
        $roleValue = (string) ($user['role'] ?? 'student');
        $avatarPath = (string) ($user['avatar_path'] ?? '');
    }
}

$initials = '';
$nameParts = preg_split('/\s+/', trim($fullName)) ?: [];
foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(mb_substr($part, 0, 1));
}
if ($initials === '') {
    $initials = 'U';
}

render_header('My Profile', null, false);
?>
<style>
  .profile-avatar-section {
    display: flex;
    flex-direction: column;
    align-items: center;
    margin-bottom: 20px;
  }
  .profile-avatar-circle {
    position: relative;
    width: 128px;
    height: 128px;
    border-radius: 50%;
    border: 3px solid #173f66;
    background: #e8eff6;
    color: #173f66;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    font-size: 34px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 3px 10px rgba(23, 63, 102, 0.12);
    transition: border-color 0.2s ease, transform 0.2s ease;
  }
  .profile-avatar-circle:hover {
    border-color: #f27c24;
  }
  .profile-avatar-circle img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .avatar-hover-overlay {
    position: absolute;
    inset: 0;
    background: rgba(23, 63, 102, 0.72);
    color: #ffffff;
    font-size: 12px;
    font-weight: 600;
    display: flex;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 8px;
    opacity: 0;
    transition: opacity 0.2s ease;
  }
  .profile-avatar-circle:hover .avatar-hover-overlay {
    opacity: 1;
  }
  .avatar-hint {
    font-size: 12px;
    color: #5b6d80;
    margin-top: 8px;
    text-align: center;
  }
</style>

<div class="card" style="max-width: 560px; margin: 0 auto;">
  <h2 style="margin-top: 0; text-align: center;">User Profile</h2>

  <?php if ($success): ?>
    <div class="alert-success">Profile updated successfully.</div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="" enctype="multipart/form-data">
    <div class="profile-avatar-section">
      <div class="profile-avatar-circle" id="avatarCircleBtn" title="Click to change profile photo">
        <?php if ($avatarPath !== '' && is_file(__DIR__ . '/' . $avatarPath)): ?>
          <img id="avatarPreviewImg" src="<?= htmlspecialchars($avatarPath, ENT_QUOTES, 'UTF-8') ?>" alt="Profile Photo">
        <?php else: ?>
          <span id="avatarInitials"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></span>
          <img id="avatarPreviewImg" src="" alt="Profile Photo" style="display: none;">
        <?php endif; ?>
        <div class="avatar-hover-overlay">Change Photo</div>
      </div>

      <input type="file" id="avatarFileInput" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" style="display: none;">
      <div class="avatar-hint" id="selectedPhotoLabel">Click photo to choose from device or camera</div>
    </div>

    <div class="form-group">
      <label>Email</label>
      <input type="text" value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>" disabled>
    </div>

    <div class="form-group">
      <label for="role">Role <?= $allowRoleSwitch ? '<span class="badge badge-orange" style="margin-left: 6px;">DEV MODE</span>' : '' ?></label>
      <?php if ($allowRoleSwitch): ?>
        <select id="role" name="role">
          <?php foreach ($availableRoles as $rKey => $rLabel): ?>
            <option value="<?= htmlspecialchars($rKey, ENT_QUOTES, 'UTF-8') ?>" <?= $roleValue === $rKey ? 'selected' : '' ?>>
              <?= htmlspecialchars($rLabel, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">Temporary developer switch for testing all role workspaces.</div>
      <?php else: ?>
        <input type="text" id="role" value="<?= htmlspecialchars($roleValue, ENT_QUOTES, 'UTF-8') ?>" disabled>
      <?php endif; ?>
    </div>

    <div class="form-group">
      <label for="full_name">Full Name *</label>
      <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="phone">Phone / WhatsApp</label>
      <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 18px;">
      <button type="submit">Save Changes</button>
      <a href="index.php" class="btn btn-secondary">Back to Dashboard</a>
      <a href="logout.php" class="btn btn-secondary">Logout</a>
    </div>
  </form>
</div>

<script>
  (function () {
    const circleBtn = document.getElementById('avatarCircleBtn');
    const fileInput = document.getElementById('avatarFileInput');
    const previewImg = document.getElementById('avatarPreviewImg');
    const initialsSpan = document.getElementById('avatarInitials');
    const labelEl = document.getElementById('selectedPhotoLabel');

    if (circleBtn && fileInput) {
      circleBtn.addEventListener('click', function () {
        fileInput.click();
      });

      fileInput.addEventListener('change', function () {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;

        const reader = new FileReader();
        reader.onload = function (e) {
          if (previewImg && e.target && typeof e.target.result === 'string') {
            previewImg.src = e.target.result;
            previewImg.style.display = 'block';
          }
          if (initialsSpan) {
            initialsSpan.style.display = 'none';
          }
          if (labelEl) {
            labelEl.textContent = 'Selected: ' + file.name + ' (click "Save Changes" to apply)';
          }
        };
        reader.readAsDataURL(file);
      });
    }
  })();
</script>
<?php
render_footer(false);