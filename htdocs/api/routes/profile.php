<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../profile_photo_helper.php';

$auth = requireAuth();
$uid  = (int)$auth['sub'];
$dbh  = getDb();
ensureAdminSchema($dbh);
ensureGroupGovernanceSchema($dbh);

function ensureAnnouncementSchema(PDO $dbh): void {
    $dbh->exec('CREATE TABLE IF NOT EXISTS user_dismissed_announcements (
        user_id INT UNSIGNED NOT NULL, announcement_id VARCHAR(100) NOT NULL,
        dismissed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, announcement_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

if ('GET' === $method && 'announcements' === $sub) {
    ensureAnnouncementSchema($dbh);
    $stmt = $dbh->prepare('SELECT announcement_id FROM user_dismissed_announcements WHERE user_id = :uid');
    $stmt->execute([':uid' => $uid]);
    $dismissed = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [], true);
    jsonOut([
        'recipe_import_launch_v1_dismissed' => !empty($dismissed['recipe_import_launch_v1']),
        'app_update_notice_v1_dismissed' => !empty($dismissed['app_update_notice_v1']),
        'android_app_launch_v1_dismissed' => !empty($dismissed['android_app_launch_v1']),
    ]);
}

if ('POST' === $method && 'announcements' === $sub) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $announcementId = (string)($body['announcement_id'] ?? '');
    if (!in_array($announcementId, ['recipe_import_launch_v1', 'app_update_notice_v1', 'android_app_launch_v1'], true)) {
        jsonError('Unknown announcement', 422);
    }
    ensureAnnouncementSchema($dbh);
    $stmt = $dbh->prepare('INSERT IGNORE INTO user_dismissed_announcements (user_id, announcement_id) VALUES (:uid, :id)');
    $stmt->execute([':uid' => $uid, ':id' => $announcementId]);
    jsonOut(['dismissed' => true]);
}

if ('GET' === $method && 'join-expiry-notices' === $sub) {
    require_once __DIR__ . '/../join_request_helper.php';
    jsonOut(['notices' => getUnacknowledgedJoinExpiryNotices($dbh, $uid)]);
}

if ('POST' === $method && 'join-expiry-notices' === $sub) {
    require_once __DIR__ . '/../join_request_helper.php';
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $noticeId = (int)($body['notice_id'] ?? 0);
    if ($noticeId <= 0) {
        jsonError('notice_id required', 422);
    }
    acknowledgeJoinExpiryNotice($dbh, $uid, $noticeId);
    jsonOut(['acknowledged' => true]);
}

const PROFILE_MAX_PASSWORD_LEN = 256;
const PROFILE_PASSWORD_HASH_PREFIX = 'cg1:';

function profilePasswordMaterial(string $password): string {
    return base64_encode(hash('sha384', $password, true));
}

function profileHashPassword(string $password): string|false {
    $hash = password_hash(profilePasswordMaterial($password), PASSWORD_DEFAULT);
    return false === $hash ? false : PROFILE_PASSWORD_HASH_PREFIX . $hash;
}

function profileVerifyPassword(string $password, string $storedHash): bool {
    $storedHash = trim($storedHash);
    try {
        if (str_starts_with($storedHash, PROFILE_PASSWORD_HASH_PREFIX)) {
            return password_verify(
                profilePasswordMaterial($password),
                substr($storedHash, strlen(PROFILE_PASSWORD_HASH_PREFIX))
            );
        }
        return password_verify($password, $storedHash);
    } catch (Throwable $e) {
        error_log('Profile password verification failed: ' . $e->getMessage());
        return false;
    }
}

function profileUnicodeLength(string $value): int {
    $count = preg_match_all('/./us', $value, $matches);
    return false === $count ? strlen($value) : $count;
}

if ('GET' === $method && ('me' === $sub || '' === $sub)) {
    $stmt = $dbh->prepare(
        'SELECT id, username, email, role, preferred_language, profile_image_path, blocked_until, blocked_reason, created_at, last_login_at
           FROM users
          WHERE id = :id AND deleted_at IS NULL
          LIMIT 1'
    );
    $stmt->execute([':id' => $uid]);
    $user = $stmt->fetch();
    if (!$user) jsonError('User not found', 404);
    unset($user['blocked_reason']);
    $user['id'] = (int)$user['id'];
    $user['profile_image_path'] = profilePhotoUrl($user['id'], $user['profile_image_path']);
    if ('admin' === (string)($user['role'] ?? 'user')) {
        $user['admin_path'] = ADMIN_CONSOLE_PATH;
    }
    jsonOut($user);
}

if ('photo' === $sub && in_array($method, ['GET', 'POST', 'DELETE'], true)) {
    if ('GET' === $method) {
        $target = filter_var($_GET['user_id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$target || $target < 1) jsonError('Photo not found', 404);
        $stmt = $dbh->prepare('SELECT u.profile_image_path FROM users u
            WHERE u.id = :target AND u.deleted_at IS NULL AND
            (u.id = :viewer OR EXISTS (
                SELECT 1 FROM group_members mine
                JOIN group_members theirs ON theirs.group_id = mine.group_id
                JOIN `groups` g ON g.id = mine.group_id AND g.deleted_at IS NULL
                WHERE mine.user_id = :member AND theirs.user_id = u.id
            )) LIMIT 1');
        $stmt->execute([':target' => $target, ':viewer' => $uid, ':member' => $uid]);
        $key = $stmt->fetchColumn();
        $file = profilePhotoFile(is_string($key) ? $key : null);
        if (!$file || !is_file($file)) jsonError('Photo not found', 404);
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }
    if (!profilePhotoMutationAllowed($_SERVER)) jsonError('Forbidden', 403);
    $newKey = null;
    if ('POST' === $method) {
        try { $newKey = saveProfilePhoto($_FILES['image'] ?? []); }
        catch (InvalidArgumentException $e) { jsonError('Invalid profile photo', 422); }
    }
    try {
        $dbh->beginTransaction();
        $stmt = $dbh->prepare('SELECT profile_image_path FROM users WHERE id = :uid AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([':uid' => $uid]);
        $oldKey = $stmt->fetchColumn();
        if (false === $oldKey) throw new RuntimeException('Profile unavailable');
        $stmt = $dbh->prepare('UPDATE users SET profile_image_path = :photo WHERE id = :uid AND deleted_at IS NULL');
        $stmt->execute([':photo' => $newKey, ':uid' => $uid]);
        $dbh->commit();
    } catch (Throwable $e) {
        if ($dbh->inTransaction()) $dbh->rollBack();
        deleteProfilePhoto($newKey);
        throw $e;
    }
    deleteProfilePhoto(is_string($oldKey) ? $oldKey : null);
    jsonOut(['profile_image_path' => profilePhotoUrl($uid, $newKey)]);
}

if ('PATCH' === $method && 'username' === $sub) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $username = trim((string)($body['username'] ?? ''));

    if ('' === $username) jsonError('Username required');
    if (profileUnicodeLength($username) > MAX_USERNAME_LEN) jsonError('Username too long');
    if (preg_match('/[\x00-\x1F\x7F]/u', $username)) jsonError('Username contains unsupported characters');
    assertSafeDisplayName($username);
    assertContentAllowed($dbh, $username, $uid, 'username', 'user', $uid);

    $stmt = $dbh->prepare('SELECT id FROM users WHERE username = :username AND id <> :uid AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([':username' => $username, ':uid' => $uid]);
    if ($stmt->fetch()) jsonError('Email or username already taken', 409);

    $stmt = $dbh->prepare('UPDATE users SET username = :username WHERE id = :uid');
    $stmt->execute([':username' => $username, ':uid' => $uid]);
    jsonOut(['message' => 'Username updated', 'username' => $username]);
}


if ('PATCH' === $method && 'password' === $sub) {
    jsonError('Email verification required', 403);
}

if ('PATCH' === $method && 'language' === $sub) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $language = (string)($body['language'] ?? '');
    if (!in_array($language, ['he', 'en', 'zh', 'hi', 'es', 'fr', 'ar', 'bn', 'pt', 'ru', 'ur'], true)) jsonError('Unsupported language');
    $stmt = $dbh->prepare('UPDATE users SET preferred_language = :language WHERE id = :uid');
    $stmt->execute([':language' => $language, ':uid' => $uid]);
    jsonOut(['message' => 'Language updated', 'language' => $language]);
}

function ensureAccountDeletionCodeSchema(PDO $dbh): void {
    $dbh->exec('CREATE TABLE IF NOT EXISTS account_deletion_codes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT UNSIGNED NOT NULL,
        code_hash CHAR(64) NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_adc_user_created (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

if ('POST' === $method && 'delete-code' === $sub) {
    require_once __DIR__ . '/../email_helper.php';
    if ('admin' === ($auth['role'] ?? 'user')) {
        $admins = (int)$dbh->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND deleted_at IS NULL")->fetchColumn();
        if ($admins <= 1) jsonError('The last admin cannot be removed', 409);
    }
    $email = trim((string)($auth['email'] ?? ''));
    if ('' === $email) jsonError('Email address is required', 422);

    ensureAccountDeletionCodeSchema($dbh);

    $recent = $dbh->prepare(
        'SELECT created_at
           FROM account_deletion_codes
          WHERE user_id = :uid
            AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 45 SECOND)
          ORDER BY id DESC
          LIMIT 1'
    );
    $recent->execute([':uid' => $uid]);
    if ($recent->fetch()) {
        jsonError('Please wait before requesting another verification code', 429);
    }

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = hash('sha256', $code);

    $dbh->prepare('UPDATE account_deletion_codes SET used_at = UTC_TIMESTAMP() WHERE user_id = :uid AND used_at IS NULL')
        ->execute([':uid' => $uid]);

    $insert = $dbh->prepare(
        'INSERT INTO account_deletion_codes (user_id, code_hash, expires_at)
         VALUES (:uid, :hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))'
    );
    $insert->execute([':uid' => $uid, ':hash' => $hash]);

    $sent = sendAccountDeletionCodeEmail(
        $email,
        (string)($auth['username'] ?? ''),
        $code,
        (string)($auth['preferred_language'] ?? 'he')
    );
    if (!$sent) {
        jsonError('Could not send verification code right now', 503);
    }

    jsonOut(['message' => 'Verification code sent']);
}

if (('DELETE' === $method && ('me' === $sub || '' === $sub)) || ('POST' === $method && 'delete' === $sub)) {
    if ('admin' === ($auth['role'] ?? 'user')) {
        $admins = (int)$dbh->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND deleted_at IS NULL")->fetchColumn();
        if ($admins <= 1) jsonError('The last admin cannot be removed', 409);
    }

    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $code = trim((string)($body['code'] ?? $_GET['code'] ?? ''));
    if (!preg_match('/^\d{6}$/', $code)) {
        jsonError('A 6-digit email verification code is required', 422);
    }

    ensureAccountDeletionCodeSchema($dbh);

    $codeStmt = $dbh->prepare(
        'SELECT id, code_hash, attempts, expires_at
           FROM account_deletion_codes
          WHERE user_id = :uid
            AND used_at IS NULL
          ORDER BY id DESC
          LIMIT 1'
    );
    $codeStmt->execute([':uid' => $uid]);
    $codeRow = $codeStmt->fetch();
    if (!$codeRow) {
        jsonError('Verification code not found. Please request a new code.', 422);
    }
    if (strtotime((string)$codeRow['expires_at'] . ' UTC') <= time()) {
        $dbh->prepare('UPDATE account_deletion_codes SET used_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute([':id' => (int)$codeRow['id']]);
        jsonError('Verification code expired. Please request a new code.', 422);
    }
    if ((int)$codeRow['attempts'] >= 5) {
        $dbh->prepare('UPDATE account_deletion_codes SET used_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute([':id' => (int)$codeRow['id']]);
        jsonError('Too many invalid attempts. Please request a new code.', 429);
    }
    if (!hash_equals((string)$codeRow['code_hash'], hash('sha256', $code))) {
        $dbh->prepare('UPDATE account_deletion_codes SET attempts = attempts + 1 WHERE id = :id')
            ->execute([':id' => (int)$codeRow['id']]);
        jsonError('Incorrect verification code', 422);
    }

    $dbh->beginTransaction();
    try {
        $dbh->prepare('UPDATE account_deletion_codes SET used_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute([':id' => (int)$codeRow['id']]);
        $dbh->prepare('UPDATE `groups` SET deleted_at = UTC_TIMESTAMP(), deleted_by = :uid WHERE created_by = :uid AND deleted_at IS NULL')
            ->execute([':uid' => $uid]);
        $dbh->prepare('DELETE FROM group_members WHERE user_id = :uid')->execute([':uid' => $uid]);
        $dbh->prepare('DELETE FROM group_managers WHERE user_id = :uid OR granted_by = :uid')->execute([':uid' => $uid]);
        $stmt = $dbh->prepare('UPDATE users SET deleted_at = UTC_TIMESTAMP(), deleted_by = :uid, token_version = token_version + 1 WHERE id = :uid AND deleted_at IS NULL');
        $stmt->execute([':uid' => $uid]);
        if (1 !== $stmt->rowCount()) jsonError('User not found', 404);
        $dbh->commit();
    } catch (Throwable $e) {
        if ($dbh->inTransaction()) $dbh->rollBack();
        throw $e;
    }
    $photo = $dbh->prepare('SELECT profile_image_path FROM users WHERE id = :uid LIMIT 1');
    $photo->execute([':uid' => $uid]);
    $photoKey = $photo->fetchColumn();
    deleteProfilePhoto(is_string($photoKey) ? $photoKey : null);
    clearAuthSessionCookie();
    jsonOut(['message' => 'Account deleted']);
}

jsonError('Method not allowed', 405);
