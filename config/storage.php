<?php
declare(strict_types=1);

// Returns a Cloudinary URL, or a local path when Cloudinary isn't configured
function store_file(string $tmp, string $relPath): ?string
{
    $cloud = getenv('CLOUDINARY_CLOUD');

    if (!$cloud) {
        $target = __DIR__ . '/../public/' . $relPath;
        return move_uploaded_file($tmp, $target) ? $relPath : null;
    }

    $time = time();
    $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloud}/auto/upload");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => [
            'file' => new CURLFile($tmp),
            'api_key' => getenv('CLOUDINARY_KEY'),
            'timestamp' => $time,
            'signature' => sha1("timestamp={$time}" . getenv('CLOUDINARY_SECRET')),
        ],
    ]);

    $res = json_decode((string) curl_exec($ch), true);

    if (!isset($res['secure_url'])) {
        error_log('Cloudinary upload failed: ' . ($res['error']['message'] ?? curl_error($ch)));
        return null;
    }

    return $res['secure_url'];
}
