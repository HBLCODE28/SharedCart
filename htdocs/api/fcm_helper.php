<?php
declare(strict_types=1);

require_once __DIR__ . '/mobile_verification_helper.php';

function ensureFcmSchema(PDO $dbh): void {
    $dbh->exec('CREATE TABLE IF NOT EXISTS fcm_tokens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id INT UNSIGNED NOT NULL,
        token VARCHAR(512) NOT NULL, device_id VARCHAR(128) NOT NULL, platform VARCHAR(32) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_fcm_token (token(191)), UNIQUE KEY uq_fcm_user_device (user_id, device_id),
        KEY idx_fcm_user (user_id), CONSTRAINT fk_fcm_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

function fcmProjectId(): string { return mobileConfigString('FCM_PROJECT_ID'); }

function sendFcmPush(PDO $dbh, int $userId, array $payload): bool {
    ensureFcmSchema($dbh);
    $projectId = fcmProjectId();
    $credentials = mobileConfigString('FCM_SERVICE_ACCOUNT_JSON');
    if ('' === $projectId || '' === $credentials || !function_exists('curl_init')) return false;
    $token = googleServiceAccessToken($credentials, 'https://www.googleapis.com/auth/firebase.messaging');
    if (null === $token) return false;
    $select = $dbh->prepare('SELECT id, token FROM fcm_tokens WHERE user_id = :user_id AND platform = "android"');
    $select->execute([':user_id' => $userId]);
    $rows = $select->fetchAll(); $sent = false;
    foreach ($rows as $row) {
        $message = ['message' => ['token' => $row['token'], 'notification' => ['title' => (string)($payload['title'] ?? 'SharedCart'), 'body' => (string)($payload['body'] ?? '')], 'data' => [
            'tag' => (string)($payload['tag'] ?? ''), 'url' => (string)($payload['url'] ?? '/index.html'),
        ], 'android' => ['priority' => 'high']]];
        $request = curl_init('https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send');
        if (!$request) continue;
        curl_setopt_array($request, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($message), CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        $raw = curl_exec($request); $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE); curl_close($request);
        if ($status >= 200 && $status < 300) { $sent = true; continue; }
        $response = is_string($raw) ? json_decode($raw, true) : null;
        $errorCode = strtoupper((string)($response['error']['details'][0]['errorCode'] ?? ''));
        if (in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
            $dbh->prepare('DELETE FROM fcm_tokens WHERE id = :id')->execute([':id' => (int)$row['id']]);
        } else error_log('FCM delivery failed for token id ' . (int)$row['id'] . ' (HTTP ' . $status . ')');
    }
    return $sent;
}
