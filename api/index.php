<?php
$path = ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: 'index.php';
$public = __DIR__ . '/../public/';

if (preg_match('#^assets/[\w-]+\.png$#', $path) && is_file($public . $path)) {
    header('Content-Type: image/png');
    readfile($public . $path);
} elseif (preg_match('#^\w+\.php$#', $path) && is_file($public . $path)) {
    $_SERVER['SCRIPT_NAME'] = '/' . $path;
    require $public . $path;
} else {
    http_response_code(404);
    echo 'Not found';
}
