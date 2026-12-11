<?php
declare(strict_types=1);

require_once __DIR__ . '/../app_bootstrap.php';
require_once __DIR__ . '/fcm_helper.php';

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

function formatItemTakenPushPayload(string $language, string $actorName, string $itemName, int $itemId, int $groupId = 0): array {
    $lang = strtolower(trim(explode('-', $language)[0] ?? 'he'));
    $actor = trim($actorName) !== '' ? trim($actorName) : 'SharedCart';
    $item = trim($itemName);

    $templates = [
        'he' => ['title' => 'סל שיתופי', 'body' => $actor . ' לקח/ה את הפריט שהוספת: ' . $item],
        'en' => ['title' => 'SharedCart', 'body' => $actor . ' picked up the item you added: ' . $item],
        'ar' => ['title' => 'سلة مشتركة', 'body' => $actor . ' أخذ المنتج الذي أضفته: ' . $item],
        'es' => ['title' => 'SharedCart', 'body' => $actor . ' recogió el producto que añadiste: ' . $item],
        'fr' => ['title' => 'SharedCart', 'body' => $actor . ' a pris l’article que vous avez ajouté : ' . $item],
        'pt' => ['title' => 'SharedCart', 'body' => $actor . ' pegou o item que você adicionou: ' . $item],
        'ru' => ['title' => 'SharedCart', 'body' => $actor . ' взял(а) добавленный вами товар: ' . $item],
        'zh' => ['title' => 'SharedCart', 'body' => $actor . ' 已购买你添加的商品：' . $item],
        'hi' => ['title' => 'SharedCart', 'body' => $actor . ' ने आपका जोड़ा आइटम ले लिया: ' . $item],
        'bn' => ['title' => 'SharedCart', 'body' => $actor . ' আপনার যোগ করা পণ্যটি নিয়েছে: ' . $item],
        'ur' => ['title' => 'SharedCart', 'body' => $actor . ' نے آپ کی شامل کردہ شے لے لی: ' . $item],
    ];

    $copy = $templates[$lang] ?? $templates['en'];
    return [
        'title' => $copy['title'],
        'body' => $copy['body'],
        'tag' => 'item-taken-' . $itemId,
        'url' => $groupId > 0 ? '/index.html?group=' . $groupId : '/index.html',
    ];
}

function sendBrowserPush(PDO $dbh, int $userId, array $payload): bool {
    ensurePushSchema($dbh);
    $fcmSent = sendFcmPush($dbh, $userId, $payload);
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
    sendBrowserPush($dbh, $userId, [
        'title' => 'SharedCart',
        'body' => 'Recipe ingredients are ready for review.',
        'tag' => 'recipe-import-' . $importId,
        'url' => '/index.html?recipe_import=' . rawurlencode($importId),
    ]);
}
