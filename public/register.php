<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$existingUser = current_user($pdo);
if ($existingUser) {
    header('Location: index.php');
    exit;
}

$errors = [];
$fullName = '';
$email = '';
$role = '';
$phone = '';

$allowedRoles = ['student', 'lecturer', 'staff', 'facilities_staff', 'field_technician'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $role = trim((string) ($_POST['role'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($fullName === '') {
        $errors[] = 'Full name is required.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if ($role === '' || !in_array($role, $allowedRoles, true)) {
        $errors[] = 'Please select an account role.';
    }
    if (strlen($password) < 6) {
        $errors[] = 'Password must be at least 6 characters.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Password confirmation does not match.';
    }

    if (empty($errors)) {
        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute(['email' => $email]);
        if ($checkStmt->fetch()) {
            $errors[] = 'Email is already registered.';
        }
    }

    if (empty($errors)) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $insertStmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, password_hash, role, phone)
             VALUES (:full_name, :email, :password_hash, :role, :phone)'
        );
        $insertStmt->execute([
            'full_name' => $fullName,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $role,
            'phone' => $phone !== '' ? $phone : null,
        ]);

        header('Location: login.php?registered=1');
        exit;
    }
}

render_header('Register', null, false);
?>
<div class="card" style="max-width: 520px; margin: 0 auto;">
  <div class="auth-logo-wrap">
    <img src="assets/logo_text_CampusOps.png" alt="CampusOps Logo">
  </div>

  <h2 style="margin-top: 0; text-align: center;">Account Registration</h2>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="">
    <div class="form-group">
      <label for="full_name">Full Name *</label>
      <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="email">Email *</label>
      <input type="email" id="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="role">Account Role *</label>
      <select
        id="role"
        name="role"
        required
        style="color: <?= $role === '' ? '#6b7280' : '#152232' ?>;"
        onchange="this.style.color = this.value === '' ? '#6b7280' : '#152232';"
      >
        <option value="" disabled <?= $role === '' ? 'selected' : '' ?> style="color: #6b7280;">--Select Role--</option>
        <option value="student" <?= $role === 'student' ? 'selected' : '' ?> style="color: #152232;">Student</option>
        <option value="lecturer" <?= $role === 'lecturer' ? 'selected' : '' ?> style="color: #152232;">Lecturer</option>
        <option value="staff" <?= $role === 'staff' ? 'selected' : '' ?> style="color: #152232;">Staff</option>
        <option value="facilities_staff" <?= $role === 'facilities_staff' ? 'selected' : '' ?> style="color: #152232;">Facilities Staff</option>
        <option value="field_technician" <?= $role === 'field_technician' ? 'selected' : '' ?> style="color: #152232;">Field Technician</option>
      </select>
    </div>

    <div class="form-group">
      <label for="phone">Phone / WhatsApp</label>
      <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div class="form-group">
      <label for="password">Password (min. 6 characters) *</label>
      <input type="password" id="password" name="password" required>
    </div>

    <div class="form-group">
      <label for="confirm_password">Confirm Password *</label>
      <input type="password" id="confirm_password" name="confirm_password" required>
    </div>

    <button type="submit">Register</button>
    <a href="login.php" class="btn btn-secondary">Already have an account? Login</a>
  </form>
</div>
<?php
render_footer();