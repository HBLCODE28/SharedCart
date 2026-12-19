<?php
declare(strict_types=1);

require_once __DIR__ . '/../app_bootstrap.php';
require_once __DIR__ . '/push_messages.php';
if (is_file(__DIR__ . '/fcm_helper.php')) {
    require_once __DIR__ . '/fcm_helper.php';
}

function ensurePushSchema(PDO $dbh): void {
    static $ready = false;
    if ($ready) return;
    $dbh->exec('CREATE TABLE IF NOT EXISTS push_subscriptions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id INT UNSIGNED NOT NULL,
        endpoint VARCHAR(512) NOT NULL, p256dh VARCHAR(255) NOT NULL, auth VARCHAR(255) NOT NULL,
        content_encoding VARCHAR(32) NOT NULL DEFAULT "aes128gcm", created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_push_endpoint (endpoint(191)), KEY idx_push_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ready = true;
}

function normalizePushEncoding(string $encoding): string {
    $value = strtolower(trim($encoding));
    return in_array($value, ['aes128gcm', 'aesgcm'], true) ? $value : 'aes128gcm';
}

function sendBrowserPush(PDO $dbh, int $userId, array $payload): bool {
    ensurePushSchema($dbh);
    $fcmSent = function_exists('sendFcmPush') ? sendFcmPush($dbh, $userId, $payload) : false;
    if (!defined('VAPID_SUBJECT') || !defined('VAPID_PUBLIC_KEY') || !defined('VAPID_PRIVATE_KEY')) return $fcmSent;
    $autoload = __DIR__ . '/../../vendor/autoload.php';
    if (!is_file($autoload)) {
        error_log('Web Push library is not installed');
        return $fcmSent;
    }

    require_once $autoload;
    $stmt = $dbh->prepare('SELECT endpoint, p256dh, auth, content_encoding FROM push_subscriptions WHERE user_id = :uid');
    $stmt->execute([':uid' => $userId]);
    $subscriptions = $stmt->fetchAll();
    if (!$subscriptions) return $fcmSent;

    $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (false === $encodedPayload) return $fcmSent;

    $push = new \Minishlink\WebPush\WebPush(
        ['VAPID' => ['subject' => VAPID_SUBJECT, 'publicKey' => VAPID_PUBLIC_KEY, 'privateKey' => VAPID_PRIVATE_KEY]],
        ['TTL' => 300, 'urgency' => 'high']
    );
    $push->setAutomaticPadding(false);

    foreach ($subscriptions as $subscription) {
        $push->queueNotification(\Minishlink\WebPush\Subscription::create([
            'endpoint' => $subscription['endpoint'],
            'publicKey' => $subscription['p256dh'],
            'authToken' => $subscription['auth'],
            'contentEncoding' => normalizePushEncoding((string)($subscription['content_encoding'] ?? 'aes128gcm')),
        ]), $encodedPayload, ['TTL' => 300, 'urgency' => 'high']);
    }

    $sent = false;
    foreach ($push->flush() as $report) {
        if ($report->isSuccess()) {
            $sent = true;
            continue;
        }
        if ($report->isSubscriptionExpired()) {
            $delete = $dbh->prepare('DELETE FROM push_subscriptions WHERE endpoint = :endpoint');
            $delete->execute([':endpoint' => $report->getRequest()->getUri()->__toString()]);
            continue;
        }
        error_log('Web Push delivery failed for user ' . $userId . ': ' . (string)$report->getReason());
    }

    return $sent || $fcmSent;
}

function recipePushReady(PDO $dbh, int $userId, string $importId): void {
    $select = $dbh->prepare('SELECT preferred_language FROM users WHERE id = :id AND deleted_at IS NULL');
    $select->execute([':id' => $userId]);
    $language = (string)($select->fetchColumn() ?: 'en');
    sendBrowserPush($dbh, $userId, formatRecipeReadyPushPayload($language, $importId));
}
