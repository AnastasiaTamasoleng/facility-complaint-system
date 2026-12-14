<?php

$public = realpath(__DIR__ . '/../public');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = trim(rawurldecode($path ?? '/'), '/');

if ($path === '') {
    $path = 'index.php';
} elseif (!str_contains($path, '.')) {
    $path .= '.php';
}

$file = realpath($public . DIRECTORY_SEPARATOR . $path);

if (
    !$file ||
    !str_starts_with($file, $public . DIRECTORY_SEPARATOR) ||
    !is_file($file)
) {
    http_response_code(404);
    exit('Page not found');
}

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

// Static files are sent as they are; only .php files are executed
$static = [
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon', 'css' => 'text/css', 'js' => 'application/javascript',
];

if (isset($static[$ext])) {
    header('Content-Type: ' . $static[$ext]);
    header('Cache-Control: public, max-age=86400');
    readfile($file);
    exit;
}

if ($ext !== 'php') {
    http_response_code(404);
    exit('Page not found');
}

$_SERVER['SCRIPT_NAME'] = '/' . $path;
require $file;
