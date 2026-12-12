<?php
declare(strict_types=1);

require_once __DIR__ . '/../app_bootstrap.php';
if (is_file(__DIR__ . '/email_helper.php')) {
    require_once __DIR__ . '/email_helper.php';
}
if (is_file(__DIR__ . '/push_helper.php')) {
    require_once __DIR__ . '/push_helper.php';
}

const JOIN_REQUEST_EXPIRY_DAYS = 7;
const JOIN_REQUEST_EXPIRY_HOURS = 168;
const JOIN_REQUEST_EXPIRING_SOON_HOURS = 144;

function ensureGroupJoinRequestsTable(PDO $dbh): void {
    static $ready = false;
    if ($ready) return;
    try {
        $dbh->exec('CREATE TABLE IF NOT EXISTS group_join_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, group_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL,
            status ENUM("pending", "approved", "rejected") NOT NULL DEFAULT "pending",
            requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, resolved_at DATETIME NULL, resolved_by INT UNSIGNED NULL,
            PRIMARY KEY (id), UNIQUE KEY uq_group_join_request (group_id, user_id),
            KEY idx_group_join_request_status (group_id, status, requested_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $ready = true;
    } catch (PDOException $e) {
        error_log('Join request table setup failed: ' . $e->getMessage());
        jsonError('Join request storage unavailable', 500);
    }
}

function ensureGroupJoinExpiryNoticesTable(PDO $dbh): void {
    static $ready = false;
    if ($ready) return;
    try {
        $dbh->exec('CREATE TABLE IF NOT EXISTS group_join_expiry_notices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            group_id INT UNSIGNED NOT NULL,
            group_name VARCHAR(100) NOT NULL DEFAULT "",
            requested_at DATETIME NULL,
            expired_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            acknowledged_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_join_expiry_user_ack (user_id, acknowledged_at, expired_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $ready = true;
    } catch (PDOException $e) {
        error_log('Join expiry notice table setup failed: ' . $e->getMessage());
        jsonError('Join expiry notice storage unavailable', 500);
    }
}

/**
 * Deletes pending join requests older than JOIN_REQUEST_EXPIRY_DAYS (7 days),
 * creates in-app expiry notices, and sends best-effort email and push messages.
 */
function purgeExpiredGroupJoinRequests(PDO $dbh, ?int $groupId = null, ?int $userId = null, int $limit = 50): int {
    static $globalPurgedThisRequest = false;
    if (null === $groupId && null === $userId && $globalPurgedThisRequest) {
        return 0;
    }

    ensureGroupJoinRequestsTable($dbh);
    ensureGroupJoinExpiryNoticesTable($dbh);

    $limit = max(1, min(200, $limit));
    $where = [
        "r.status = 'pending'",
        'r.requested_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . JOIN_REQUEST_EXPIRY_DAYS . ' DAY)',
    ];
    $params = [];
    if (null !== $groupId && $groupId > 0) {
        $where[] = 'r.group_id = :group_id';
        $params[':group_id'] = $groupId;
    }
    if (null !== $userId && $userId > 0) {
        $where[] = 'r.user_id = :user_id';
        $params[':user_id'] = $userId;
    }

    $sql = 'SELECT r.id, r.group_id, r.user_id, r.requested_at,
                   COALESCE(g.name, "") AS group_name,
                   u.username, u.email, u.preferred_language, u.deleted_at AS user_deleted_at
              FROM group_join_requests r
              LEFT JOIN `groups` g ON g.id = r.group_id
              LEFT JOIN users u ON u.id = r.user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY r.requested_at ASC, r.id ASC
             LIMIT ' . $limit . '
             FOR UPDATE';

    $toNotify = [];
    $deletedCount = 0;
    $startedTransaction = !$dbh->inTransaction();

    try {
        if ($startedTransaction) {
            $dbh->beginTransaction();
        }

        $selectStmt = $dbh->prepare($sql);
        $selectStmt->execute($params);
        $expiredRows = $selectStmt->fetchAll();

        if ($expiredRows) {
            $deleteStmt = $dbh->prepare("DELETE FROM group_join_requests WHERE id = :id AND status = 'pending'");
            $insertNoticeStmt = $dbh->prepare(
                'INSERT INTO group_join_expiry_notices (user_id, group_id, group_name, requested_at, expired_at)
                 VALUES (:user_id, :group_id, :group_name, :requested_at, UTC_TIMESTAMP())'
            );

            foreach ($expiredRows as $row) {
                $deleteStmt->execute([':id' => (int)$row['id']]);
                if ($deleteStmt->rowCount() <= 0) {
                    continue;
                }
                $deletedCount++;

                if (null === $row['user_deleted_at'] && (int)$row['user_id'] > 0) {
                    $groupName = (string)($row['group_name'] ?? '');
                    $insertNoticeStmt->execute([
                        ':user_id' => (int)$row['user_id'],
                        ':group_id' => (int)$row['group_id'],
                        ':group_name' => $groupName,
                        ':requested_at' => $row['requested_at'] ?: null,
                    ]);
                    $noticeId = (int)$dbh->lastInsertId();
                    $toNotify[] = [
                        'notice_id' => $noticeId,
                        'user_id' => (int)$row['user_id'],
                        'group_id' => (int)$row['group_id'],
                        'group_name' => $groupName,
                        'username' => (string)($row['username'] ?? ''),
                        'email' => trim((string)($row['email'] ?? '')),
                        'language' => (string)($row['preferred_language'] ?? 'he'),
                    ];
                }
            }
        }

        if ($startedTransaction && $dbh->inTransaction()) {
            $dbh->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $dbh->inTransaction()) {
            $dbh->rollBack();
        }
        error_log('Expired join request cleanup failed: ' . $e->getMessage());
        return 0;
    }

    if (null === $groupId && null === $userId) {
        $globalPurgedThisRequest = true;
    }

    foreach ($toNotify as $item) {
        if ('' !== $item['email'] && function_exists('smtpConfigured') && smtpConfigured() && function_exists('sendJoinRequestExpiredEmail')) {
            try {
                sendJoinRequestExpiredEmail(
                    $item['email'],
                    $item['username'],
                    $item['group_name'],
                    $item['language']
                );
            } catch (Throwable $e) {
                error_log('Join request expiry email failed: ' . $e->getMessage());
            }
        }

        if (function_exists('formatJoinRequestExpiredPushPayload') && function_exists('sendBrowserPush')) {
            try {
                $payload = formatJoinRequestExpiredPushPayload(
                    $item['language'],
                    $item['group_name'],
                    $item['notice_id']
                );
                sendBrowserPush($dbh, $item['user_id'], $payload);
            } catch (Throwable $e) {
                error_log('Join request expiry push failed: ' . $e->getMessage());
            }
        }
    }

    return $deletedCount;
}

function getUnacknowledgedJoinExpiryNotices(PDO $dbh, int $userId, int $limit = 20): array {
    purgeExpiredGroupJoinRequests($dbh, null, $userId);
    ensureGroupJoinExpiryNoticesTable($dbh);
    $limit = max(1, min(50, $limit));
    $stmt = $dbh->prepare(
        'SELECT id, group_id, group_name, requested_at, expired_at
           FROM group_join_expiry_notices
          WHERE user_id = :uid
            AND acknowledged_at IS NULL
          ORDER BY expired_at DESC, id DESC
          LIMIT ' . $limit
    );
    $stmt->execute([':uid' => $userId]);
    return array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'group_id' => (int)$row['group_id'],
        'group_name' => (string)($row['group_name'] ?? ''),
        'requested_at' => $row['requested_at'],
        'expired_at' => $row['expired_at'],
    ], $stmt->fetchAll());
}

function acknowledgeJoinExpiryNotice(PDO $dbh, int $userId, int $noticeId): bool {
    ensureGroupJoinExpiryNoticesTable($dbh);
    $stmt = $dbh->prepare(
        'UPDATE group_join_expiry_notices
            SET acknowledged_at = UTC_TIMESTAMP()
          WHERE id = :id
            AND user_id = :uid
            AND acknowledged_at IS NULL'
    );
    $stmt->execute([':id' => $noticeId, ':uid' => $userId]);
    return $stmt->rowCount() > 0;
}
