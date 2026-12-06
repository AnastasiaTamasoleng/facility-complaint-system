<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

if (current_user($pdo)) {
    header('Location: index.php');
    exit;
}

$errors = [];
$email = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if ($phone === '') {
        $errors[] = 'Phone number is required.';
    }

    if (empty($errors)) {
        $stmt = $pdo->prepare('SELECT id, phone FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $userRow = $stmt->fetch();

        $normalizedInputPhone = preg_replace('/\D+/', '', $phone) ?? '';
        $normalizedDbPhone = $userRow && $userRow['phone'] !== null
            ? (preg_replace('/\D+/', '', (string) $userRow['phone']) ?? '')
            : '';

        if (!$userRow || $normalizedDbPhone === '' || $normalizedInputPhone !== $normalizedDbPhone) {
            $errors[] = 'Email and phone number do not match our records.';
        } else {
            session_regenerate_id(true);
            $_SESSION['reset_user_id'] = (int) $userRow['id'];
            $_SESSION['reset_verified_at'] = time();
            header('Location: reset_password.php');
            exit;
        }
    }
}

render_header('Forgot Password', null, false);
?>
<div class="card" style="max-width: 440px; margin: 0 auto;">
  <div class="auth-logo-wrap">
    <img src="assets/logo_text_CampusOps.png" alt="CampusOps Logo">
  </div>

  <h2 style="margin-top: 0; text-align: center;">Forgot Password</h2>
  <p style="font-size: 13px; color: #5b6d80; text-align: center; margin-top: -4px; margin-bottom: 16px;">
    Enter your registered email and phone number to verify your account.
  </p>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="">
    <div class="form-group">
      <label for="email">Email *</label>
      <input type="email" id="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="phone">Phone / WhatsApp *</label>
      <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <button type="submit">Verify & Continue</button>
    <a href="login.php" class="btn btn-secondary">Back to Login</a>
  </form>
</div>
<?php
render_footer(false);