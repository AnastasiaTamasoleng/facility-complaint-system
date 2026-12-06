<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function current_user(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, role, phone, avatar_path, created_at
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    return $user;
}

function require_login(PDO $pdo, string $redirectTo = 'login.php'): array
{
    $user = current_user($pdo);
    if (!$user) {
        header('Location: ' . $redirectTo);
        exit;
    }
    return $user;
}

function has_role(array $user, array $allowedRoles): bool
{
    return in_array($user['role'] ?? '', $allowedRoles, true);
}