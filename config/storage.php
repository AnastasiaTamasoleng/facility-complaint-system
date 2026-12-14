<?php
declare(strict_types=1);

/*
 * File storage for uploads (report photos/videos, repair photos, avatars).
 *
 *  - Cloudinary is used when CLOUDINARY_CLOUD, CLOUDINARY_KEY and CLOUDINARY_SECRET are set
 *    (required on Vercel, where the server disk is read-only). The saved value is the https URL.
 *  - Otherwise files are stored in public/uploads/<folder>/ and the saved value is the relative path
 *    (local XAMPP / Laragon / shared hosting), exactly as before.
 *
 * Requires config/env.php (loaded by config/db.php).
 */

function cloud_storage_enabled(): bool
{
    return env('CLOUDINARY_CLOUD') !== null
        && env('CLOUDINARY_KEY') !== null
        && env('CLOUDINARY_SECRET') !== null;
}

/** Vercel limits a whole request to 4.5 MB, so uploads are capped at 1 MB per file there. */
function upload_limit_bytes(int $defaultMb): int
{
    $override = env('UPLOAD_MAX_MB');
    if ($override !== null && ctype_digit($override) && (int) $override > 0) {
        return (int) $override * 1024 * 1024;
    }
    $onVercel = getenv('VERCEL') !== false && getenv('VERCEL') !== '';
    return ($onVercel ? 1 : $defaultMb) * 1024 * 1024;
}

function photo_limit_bytes(): int  { return upload_limit_bytes(8); }
function video_limit_bytes(): int  { return upload_limit_bytes(25); }
function avatar_limit_bytes(): int { return upload_limit_bytes(5); }

function upload_limit_label(int $bytes): string
{
    return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB';
}

/** Cloudinary signature: sha1 of the sorted "key=value&..." string followed by the API secret. */
function cloudinary_signature(array $params, string $secret): string
{
    ksort($params);
    $pairs = [];
    foreach ($params as $key => $value) {
        $pairs[] = $key . '=' . $value;
    }
    return sha1(implode('&', $pairs) . $secret);
}

function cloudinary_upload(string $tmp, string $folder, string $publicId): ?string
{
    $cloud = (string) env('CLOUDINARY_CLOUD');
    $params = [
        'folder'    => $folder,
        'public_id' => $publicId,
        'timestamp' => time(),
    ];
    $post = $params + [
        'api_key'   => (string) env('CLOUDINARY_KEY'),
        'signature' => cloudinary_signature($params, (string) env('CLOUDINARY_SECRET')),
        'file'      => new CURLFile($tmp),
    ];

    $ch = curl_init('https://api.cloudinary.com/v1_1/' . rawurlencode($cloud) . '/auto/upload');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $post,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    $res = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($res) || empty($res['secure_url'])) {
        error_log('[CampusOps] Cloudinary upload failed: ' . ($res['error']['message'] ?? $curlError ?: 'unknown error'));
        return null;
    }
    return (string) $res['secure_url'];
}

/**
 * Stores an uploaded file and returns the value to save in the database
 * (https URL on Cloudinary, or "uploads/<subdir>/<file>" locally). Returns null on failure.
 */
function store_upload(string $tmp, string $subdir, string $fileName): ?string
{
    if (cloud_storage_enabled()) {
        return cloudinary_upload($tmp, 'campusops/' . $subdir, pathinfo($fileName, PATHINFO_FILENAME));
    }

    $dir = __DIR__ . '/../public/uploads/' . $subdir;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log('[CampusOps] Cannot create upload directory: ' . $dir);
        return null;
    }
    if (!is_writable($dir) || !move_uploaded_file($tmp, $dir . '/' . $fileName)) {
        error_log('[CampusOps] Cannot save upload into: ' . $dir);
        return null;
    }
    return 'uploads/' . $subdir . '/' . $fileName;
}
