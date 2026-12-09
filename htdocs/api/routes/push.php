<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../push_helper.php';
$auth = requireAuth();
$uid = (int)$auth['sub'];
$dbh = getDb();
ensurePushSchema($dbh);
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
