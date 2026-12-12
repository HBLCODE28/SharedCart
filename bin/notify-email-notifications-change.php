#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * One-time notification script for group creators who previously enabled
 * email notifications (groups.notify_creator_on_item_taken = 1).
 *
 * Sends one email per user informing them that email notifications have been
 * replaced with regular (in-app & push) notifications.
 *
 * Usage:
 *   php bin/notify-email-notifications-change.php --dry-run
 *   php bin/notify-email-notifications-change.php --send
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$args = array_slice($argv, 1);
$doSend = in_array('--send', $args, true);
$dryRun = !$doSend;

require_once __DIR__ . '/../htdocs/app_bootstrap.php';
require_once __DIR__ . '/../htdocs/api/email_helper.php';

$dbh = getDb();
$dbh->exec("SET time_zone = '+00:00'");

$dbh->exec(
    'CREATE TABLE IF NOT EXISTS email_notification_migration_notices (
        user_id INT UNSIGNED NOT NULL,
        notified_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$stmt = $dbh->query(
    'SELECT u.id AS user_id,
            u.username,
            u.email,
            u.preferred_language,
            g.name AS group_name
       FROM `groups` g
       JOIN users u ON u.id = g.created_by AND u.deleted_at IS NULL
       LEFT JOIN email_notification_migration_notices m ON m.user_id = u.id
      WHERE g.deleted_at IS NULL
        AND g.notify_creator_on_item_taken = 1
        AND m.user_id IS NULL
      ORDER BY u.id ASC, g.id ASC'
);

$byUser = [];
foreach ($stmt->fetchAll() as $row) {
    $uid = (int)$row['user_id'];
    if (!isset($byUser[$uid])) {
        $byUser[$uid] = [
            'user_id' => $uid,
            'username' => (string)($row['username'] ?? ''),
            'email' => trim((string)($row['email'] ?? '')),
            'language' => (string)($row['preferred_language'] ?? 'he'),
            'groups' => [],
        ];
    }
    $groupName = trim((string)($row['group_name'] ?? ''));
    if ($groupName !== '' && !in_array($groupName, $byUser[$uid]['groups'], true)) {
        $byUser[$uid]['groups'][] = $groupName;
    }
}

echo ($dryRun ? "[DRY-RUN] " : "[SEND] ") . 'Pending users to notify: ' . count($byUser) . PHP_EOL;

$sentCount = 0;
$failedCount = 0;
$recordStmt = $dbh->prepare('INSERT IGNORE INTO email_notification_migration_notices (user_id) VALUES (:uid)');

foreach ($byUser as $entry) {
    if ($entry['email'] === '') {
        continue;
    }
    if ($dryRun) {
        echo '  Would notify user_id=' . $entry['user_id'] . ' lang=' . $entry['language'] . ' groups=' . count($entry['groups']) . PHP_EOL;
        continue;
    }

    $ok = sendEmailNotificationsMigratedEmail(
        $entry['email'],
        $entry['username'],
        $entry['groups'],
        $entry['language']
    );
    if ($ok) {
        $recordStmt->execute([':uid' => $entry['user_id']]);
        $sentCount++;
        echo '  [SENT] user_id=' . $entry['user_id'] . ' groups=' . count($entry['groups']) . PHP_EOL;
    } else {
        $failedCount++;
        echo '  [FAIL] user_id=' . $entry['user_id'] . PHP_EOL;
    }
}

if (!$dryRun) {
    echo "Done. sent={$sentCount} failed={$failedCount}\n";
}
