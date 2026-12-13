<?php
declare(strict_types=1);

function profilePhotoFile(?string $key): ?string {
    if (!$key || !preg_match('/^[a-f0-9]{32}\.jpg$/D', $key)) return null;
    return dirname(__DIR__, 2) . '/profile-photos/' . $key;
}

function profilePhotoUrl(int $userId, ?string $key): ?string {
    return profilePhotoFile($key) ? '/api/profile/photo?user_id=' . $userId . '&v=' . substr($key, 0, 32) : null;
}

function deleteProfilePhoto(?string $key): void {
    $file = profilePhotoFile($key);
    if ($file && is_file($file)) @unlink($file);
}

function deleteUserProfilePhoto(PDO $dbh, int $userId, bool $clearColumn = false): void {
    try {
        $stmt = $dbh->prepare('SELECT profile_image_path FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $key = $stmt->fetchColumn();
        if ($clearColumn) {
            $dbh->prepare('UPDATE users SET profile_image_path = NULL WHERE id = :id')->execute([':id' => $userId]);
        }
        deleteProfilePhoto(is_string($key) ? $key : null);
    } catch (Throwable $e) {
        // Ignore if the optional profile_image_path column has not been migrated yet.
    }
}

function profilePhotoJpeg(string $file): string {
    $size = filesize($file);
    $info = @getimagesize($file);
    if (!$size || $size > 2 * 1024 * 1024 || !$info ||
        !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) ||
        $info[0] * $info[1] > 12000000 || $info[0] > 8000 || $info[1] > 8000) {
        throw new InvalidArgumentException('Invalid image');
    }
    if (!function_exists('imagecreatefromstring')) throw new RuntimeException('GD required');
    $source = @imagecreatefromstring((string)file_get_contents($file));
    if (!$source) throw new InvalidArgumentException('Invalid image');
    try {
        // Rotation and re-encoding remove location/EXIF data from the shared photo.
        if (IMAGETYPE_JPEG === $info[2] && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            $orientation = (int)($exif['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($source, IMG_FLIP_HORIZONTAL);
            $angle = match ($orientation) { 3, 4 => 180, 6, 7 => -90, 5, 8 => 90, default => 0 };
            if ($angle) {
                $rotated = imagerotate($source, $angle, 0);
                if (!$rotated) throw new RuntimeException('Image rotation failed');
                imagedestroy($source);
                $source = $rotated;
            }
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 640 / max($width, $height));
        $image = imagecreatetruecolor(max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale)));
        try {
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $width, $height);
            ob_start();
            try { if (!imagejpeg($image, null, 82)) throw new RuntimeException('Image encoding failed'); return (string)ob_get_contents(); }
            finally { ob_end_clean(); }
        } finally { imagedestroy($image); }
    } finally { imagedestroy($source); }
}

function saveProfilePhoto(array $upload): string {
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
        throw new InvalidArgumentException('Photo upload required');
    }
    $bytes = profilePhotoJpeg($upload['tmp_name']);
    $key = bin2hex(random_bytes(16)) . '.jpg';
    $file = profilePhotoFile($key);
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Photo storage unavailable');
    if (file_put_contents($file, $bytes, LOCK_EX) !== strlen($bytes)) {
        @unlink($file);
        throw new RuntimeException('Photo storage unavailable');
    }
    return $key;
}

function profilePhotoMutationAllowed(array $server): bool {
    // Native bearer requests do not use browser cookies. Cross-site forms cannot set this header.
    if (preg_match('/^Bearer\s+\S+/i', (string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? ''))) return true;
    if ('cross-site' === ($server['HTTP_SEC_FETCH_SITE'] ?? '')) return false;
    $origin = (string)($server['HTTP_ORIGIN'] ?? '');
    if ('' === $origin) return 'same-origin' === ($server['HTTP_SEC_FETCH_SITE'] ?? '');
    $parts = parse_url($origin);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) return false;
    $host = strtolower((string)($parts['host'] ?? ''));
    if (isset($parts['port'])) $host .= ':' . $parts['port'];
    return $host !== '' && $host === strtolower((string)($server['HTTP_HOST'] ?? ''));
}
