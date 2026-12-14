
<?php
declare(strict_types=1);

$public = realpath(__DIR__ . '/../public');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = trim($path ?? '/', '/');

if ($path === '') {
    $path = 'index.php';
} elseif (!str_ends_with($path, '.php') && !str_contains($path, '.')) {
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

require $file;
