<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../push_helper.php';
$auth = requireAuth();
$uid = (int)$auth['sub'];
$dbh = getDb();
ensurePushSchema($dbh);
if ('fcm' === $sub) {
    if (!function_exists('ensureFcmSchema')) jsonError('Android push notifications are not configured', 503);
    ensureFcmSchema($dbh);
}
if ('fcm' === $sub && 'register' === $id && 'POST' === $method) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $token = trim((string)($body['token'] ?? ''));
    $deviceId = trim((string)($body['device_id'] ?? ''));
    $platform = strtolower(trim((string)($body['platform'] ?? 'android')));
    if ('' === $token || strlen($token) > 512 || '' === $deviceId || strlen($deviceId) > 128 || 'android' !== $platform) jsonError('Invalid FCM registration', 422);
    $stmt = $dbh->prepare('INSERT INTO fcm_tokens (user_id, token, device_id, platform) VALUES (:uid, :token, :device_id, :platform) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), device_id = VALUES(device_id), platform = VALUES(platform), updated_at = UTC_TIMESTAMP()');
    $stmt->execute([':uid' => $uid, ':token' => $token, ':device_id' => $deviceId, ':platform' => $platform]);
    jsonOut(['registered' => true], 201);
}
if ('fcm' === $sub && 'unregister' === $id && 'POST' === $method) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $token = trim((string)($body['token'] ?? ''));
    $deviceId = trim((string)($body['device_id'] ?? ''));
    if ('' === $token && '' === $deviceId) jsonError('FCM token or device ID is required', 422);
    $where = '' !== $token ? 'token = :token' : 'device_id = :device_id';
    $params = [':uid' => $uid];
    $params['' !== $token ? ':token' : ':device_id'] = '' !== $token ? $token : $deviceId;
    $dbh->prepare('DELETE FROM fcm_tokens WHERE user_id = :uid AND ' . $where)->execute($params);
    jsonOut(['unregistered' => true]);
}
if ('GET' === $method) {
    if (!defined('VAPID_PUBLIC_KEY') || '' === trim((string)VAPID_PUBLIC_KEY)) jsonError('Push notifications are not configured', 503);
    jsonOut(['public_key' => VAPID_PUBLIC_KEY]);
}
if ('POST' === $method) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $endpoint = trim((string)($body['endpoint'] ?? ''));
    $keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];
    $p256dh = trim((string)($keys['p256dh'] ?? ''));
    $authKey = trim((string)($keys['auth'] ?? ''));
    $contentEncoding = normalizePushEncoding((string)($body['contentEncoding'] ?? 'aes128gcm'));
    if (!filter_var($endpoint, FILTER_VALIDATE_URL) || strlen($endpoint) > 512 || '' === $p256dh || '' === $authKey || strlen($p256dh) > 255 || strlen($authKey) > 255) jsonError('Invalid Push subscription', 422);
    $stmt = $dbh->prepare('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth, content_encoding) VALUES (:uid, :endpoint, :p256dh, :auth, :encoding) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), content_encoding = VALUES(content_encoding), updated_at = UTC_TIMESTAMP()');
    $stmt->execute([':uid' => $uid, ':endpoint' => $endpoint, ':p256dh' => $p256dh, ':auth' => $authKey, ':encoding' => $contentEncoding]);
    jsonOut(['subscribed' => true], 201);
}
jsonError('Method not allowed', 405);
