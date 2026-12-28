<?php
// Items routes: GET/POST /api/items?group_id=X, PATCH /api/items/{id}/complete, DELETE /api/items/{id}
require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../email_helper.php';
require_once __DIR__ . '/../push_helper.php';

$auth = requireAuth();
$uid  = $auth['sub'];
$dbh  = getDb();
ensureAdminSchema($dbh);
try {
    ensureItemSharingSchema($dbh);
} catch (Throwable $e) {
    error_log('Item sharing schema init failed: ' . $e->getMessage());
}

function isMember(PDO $dbh, int $groupId, int $uid): bool {
    // Check if user belongs to a group.
    // Input: PDO instance, group ID, user ID.
    // Output: bool.
    $stmt = $dbh->prepare(
        'SELECT 1 FROM group_members gm JOIN `groups` g ON g.id = gm.group_id AND g.deleted_at IS NULL WHERE gm.group_id = :g AND gm.user_id = :u LIMIT 1'
    );
    $stmt->execute([':g' => $groupId, ':u' => $uid]);
    return (bool)$stmt->fetch();
}

function logActivity(PDO $dbh, int $groupId, int $userId, ?int $itemId, string $action, string $itemName, int $quantity = 1): void {
    // Insert a row into activity_log.
    // Input: PDO, group ID, user ID, item ID or null, action string, item name snapshot.
    // Output: void.
    $qty = max(1, min(MAX_QUANTITY, $quantity));
    $itemName = trim($itemName);
    if ('' === $itemName) {
        $itemName = 'פריט ללא שם';
    }
    try {
        $stmt = $dbh->prepare(
            'INSERT INTO activity_log (group_id, user_id, item_id, action, item_name, quantity)
             VALUES (:g, :u, :i, :a, :n, :q)'
        );
        $stmt->execute([':g' => $groupId, ':u' => $userId, ':i' => $itemId, ':a' => $action, ':n' => $itemName, ':q' => $qty]);
    } catch (PDOException $e) {
        $stmt = $dbh->prepare(
            'INSERT INTO activity_log (group_id, user_id, item_id, action, item_name)
             VALUES (:g, :u, :i, :a, :n)'
        );
        $stmt->execute([':g' => $groupId, ':u' => $userId, ':i' => $itemId, ':a' => $action, ':n' => $itemName]);
    }
}

function purgeExpiredCompletedItems(PDO $dbh, int $groupId): int {
    // Remove completed items that have stayed checked for a full day.
    // This keeps the shared list tidy without clearing the rest of the list.
    $resetStaples = $dbh->prepare(
        'UPDATE grocery_items
            SET is_completed = 0, completed_by = NULL, completed_at = NULL
          WHERE group_id = :g
            AND deleted_at IS NULL
            AND is_staple = 1
            AND is_not_needed = 0
            AND is_completed = 1
            AND completed_at IS NOT NULL
            AND (
                (staple_repeat_every IS NULL AND completed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . (int)COMPLETED_ITEM_RETENTION_HOURS . ' HOUR))
                OR (staple_repeat_every IS NOT NULL AND completed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL (staple_repeat_every * CASE staple_repeat_unit WHEN \'weeks\' THEN 7 ELSE 1 END) DAY))
            )'
    );
    $resetStaples->execute([':g' => $groupId]);

    $stmt = $dbh->prepare(
        'UPDATE grocery_items
            SET deleted_at = UTC_TIMESTAMP(), deleted_by = NULL
          WHERE group_id = :g
            AND deleted_at IS NULL
            AND is_staple = 0
            AND is_not_needed = 0
            AND is_completed = 1
            AND completed_at IS NOT NULL
            AND completed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . (int)COMPLETED_ITEM_RETENTION_HOURS . ' HOUR)'
    );
    $stmt->bindValue(':g', $groupId, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->rowCount();
}

function fetchItemContext(PDO $dbh, int $itemId): ?array {
    $stmt = $dbh->prepare(
        'SELECT i.id, i.group_id, i.created_by, i.name, i.image_path, i.is_staple, i.is_not_needed, i.staple_repeat_every, i.staple_repeat_unit, i.quantity AS base_quantity, i.is_completed,
                g.name AS group_name,
                u.username AS creator_name,
                u.preferred_language AS creator_language
           FROM grocery_items i
           JOIN `groups` g ON g.id = i.group_id AND g.deleted_at IS NULL
           JOIN users u ON u.id = i.created_by AND u.deleted_at IS NULL
          WHERE i.id = :id
            AND i.deleted_at IS NULL
          LIMIT 1'
    );
    $stmt->execute([':id' => $itemId]);
    $item = $stmt->fetch();

    return $item ?: null;
}

function fetchContributionSummary(PDO $dbh, int $itemId, int $uid): array {
    $stmt = $dbh->prepare(
        'SELECT COALESCE(SUM(quantity), 0) AS total_extra
           FROM item_contributions
          WHERE item_id = :id'
    );
    $stmt->execute([':id' => $itemId]);
    $totalExtra = (int)($stmt->fetchColumn() ?: 0);

    $stmt = $dbh->prepare(
        'SELECT COALESCE(SUM(quantity), 0)
           FROM item_contributions
          WHERE item_id = :id AND user_id = :uid'
    );
    $stmt->execute([':id' => $itemId, ':uid' => $uid]);
    $myContribution = (int)($stmt->fetchColumn() ?: 0);

    return [
        'total_extra' => $totalExtra,
        'my_contribution' => $myContribution,
    ];
}

function fetchItemCommentSummary(PDO $dbh, int $itemId): array {
    $stmt = $dbh->prepare(
        'SELECT c.body, c.created_at, UNIX_TIMESTAMP(c.created_at) AS created_ts, u.username
           FROM item_comments c
           JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
          WHERE c.item_id = :id
            AND c.deleted_at IS NULL
          ORDER BY c.id DESC
          LIMIT 1'
    );
    $stmt->execute([':id' => $itemId]);
    $comment = $stmt->fetch();

    $countStmt = $dbh->prepare('SELECT COUNT(*) FROM item_comments WHERE item_id = :id AND deleted_at IS NULL');
    $countStmt->execute([':id' => $itemId]);

    return [
        'comment_count' => (int)($countStmt->fetchColumn() ?: 0),
        'latest_comment_body' => $comment ? (string)$comment['body'] : null,
        'latest_comment_created_at' => $comment ? (string)$comment['created_at'] : null,
        'latest_comment_ts' => $comment ? (int)$comment['created_ts'] : null,
        'latest_comment_user' => $comment ? (string)$comment['username'] : null,
    ];
}

function fetchItemSuggestions(PDO $dbh, int $groupId): array {
    $stmt = $dbh->prepare(
        'SELECT name
           FROM (
                SELECT i.name AS name
                  FROM grocery_items i
                 WHERE i.group_id = :g_items AND i.deleted_at IS NULL
                UNION
                SELECT al.item_name AS name
                  FROM activity_log al
                 WHERE al.group_id = :g_activity
           ) names
          ORDER BY name ASC
          LIMIT 12'
    );
    $stmt->execute([
        ':g_items' => $groupId,
        ':g_activity' => $groupId,
    ]);
    return array_values(array_unique(array_filter(array_map(
        static fn($row) => trim((string)($row['name'] ?? '')),
        $stmt->fetchAll()
    ))));
}

function notifyCreatorAndContributors(PDO $dbh, array $item, int $actorId, string $eventType, int $amount = 1): void {
    $recipientIds = [];

    if ((int)$item['created_by'] !== $actorId) {
        $recipientIds[(int)$item['created_by']] = true;
    }

    $stmt = $dbh->prepare(
        'SELECT DISTINCT user_id
           FROM item_contributions
          WHERE item_id = :id
            AND user_id <> :actor'
    );
    $stmt->execute([':id' => (int)$item['id'], ':actor' => $actorId]);
    foreach ($stmt->fetchAll() as $row) {
        $recipientIds[(int)$row['user_id']] = true;
    }

    foreach (array_keys($recipientIds) as $recipientId) {
        insertNotification($dbh, (int)$recipientId, (int)$item['id'], $actorId, $eventType, $amount);
    }
}

function getItemTotals(PDO $dbh, int $itemId, int $uid): ?array {
    $item = fetchItemContext($dbh, $itemId);
    if (!$item) {
        return null;
    }

    $summary = fetchContributionSummary($dbh, $itemId, $uid);

    $item['base_quantity'] = (int)$item['base_quantity'];
    $item['image_path'] = (string)($item['image_path'] ?? '');
    $item['is_staple'] = (bool)($item['is_staple'] ?? false);
    $item['is_not_needed'] = (bool)($item['is_not_needed'] ?? false);
    $item['staple_repeat_every'] = null === ($item['staple_repeat_every'] ?? null) ? null : (int)$item['staple_repeat_every'];
    $item['staple_repeat_unit'] = in_array($item['staple_repeat_unit'] ?? null, ['days', 'weeks'], true) ? $item['staple_repeat_unit'] : null;
    $item['total_extra'] = $summary['total_extra'];
    $item['my_contribution_qty'] = $summary['my_contribution'];
    $item['quantity'] = $item['base_quantity'] + $summary['total_extra'];
    $item['total_limit'] = MAX_ITEM_TOTAL_QTY;
    $item['total_remaining'] = max(0, MAX_ITEM_TOTAL_QTY - $item['quantity']);
    $comments = fetchItemCommentSummary($dbh, $itemId);
    $item['comment_count'] = $comments['comment_count'];
    $item['latest_comment_body'] = $comments['latest_comment_body'];
    $item['latest_comment_created_at'] = $comments['latest_comment_created_at'];
    $item['latest_comment_ts'] = $comments['latest_comment_ts'];
    $item['latest_comment_user'] = $comments['latest_comment_user'];

    return $item;
}

function fetchItemsFallback(PDO $dbh, int $groupId, int $uid): array {
    $stmt = $dbh->prepare(
        'SELECT i.id, i.name, i.image_path, i.is_staple, i.is_not_needed, i.staple_repeat_every, i.staple_repeat_unit, i.quantity AS base_quantity,
                i.quantity AS quantity,
                i.is_completed,
                i.created_at, i.completed_at,
                UNIX_TIMESTAMP(i.created_at) AS created_ts,
                CASE WHEN i.completed_at IS NULL THEN NULL ELSE UNIX_TIMESTAMP(i.completed_at) END AS completed_ts,
                i.created_by,
                u.username AS creator,
                c.username AS completer,
                0 AS my_contribution_qty,
                ' . (int)MAX_ITEM_TOTAL_QTY . ' AS total_limit,
                GREATEST(0, ' . (int)MAX_ITEM_TOTAL_QTY . ' - i.quantity) AS total_remaining,
                (SELECT COALESCE(SUM(
                            CASE
                                WHEN al.action = \'completed\' THEN 3
                                WHEN al.action IN (\'added\', \'deleted\') THEN 2
                                WHEN al.action IN (\'contribution_added\', \'contribution_removed\') THEN 1
                                ELSE 0
                            END
                        ), 0)
                   FROM activity_log al
                  WHERE al.group_id = i.group_id
                    AND (
                        (TRIM(i.name) <> \'\' AND al.item_name = i.name)
                        OR (TRIM(i.name) = \'\' AND al.item_id = i.id)
                    )) AS usage_count
           FROM grocery_items i
           JOIN users u ON u.id = i.created_by AND u.deleted_at IS NULL
           LEFT JOIN users c ON c.id = i.completed_by AND c.deleted_at IS NULL
          WHERE i.group_id = :g
            AND i.deleted_at IS NULL
          ORDER BY i.is_completed ASC, i.is_staple DESC, usage_count DESC, i.created_at DESC'
    );
    $stmt->execute([':g' => $groupId]);
    $items = $stmt->fetchAll();

    // The primary list query may fall back when an optional column or aggregate
    // is unavailable. Enrich each row separately so quantities and comments
    // still reflect the current database state.
    foreach ($items as &$item) {
        $itemId = (int)$item['id'];
        $baseQuantity = (int)($item['base_quantity'] ?? $item['quantity'] ?? 0);

        try {
            $summary = fetchContributionSummary($dbh, $itemId, $uid);
            $item['total_extra'] = (int)$summary['total_extra'];
            $item['my_contribution_qty'] = (int)$summary['my_contribution'];
            $item['quantity'] = $baseQuantity + (int)$summary['total_extra'];
            $item['total_remaining'] = max(0, MAX_ITEM_TOTAL_QTY - (int)$item['quantity']);
        } catch (Throwable $e) {
            error_log('Fallback contribution summary failed for item ' . $itemId . ': ' . $e->getMessage());
            $item['total_extra'] = 0;
            $item['my_contribution_qty'] = 0;
            $item['quantity'] = $baseQuantity;
            $item['total_remaining'] = max(0, MAX_ITEM_TOTAL_QTY - $baseQuantity);
        }

        try {
            $comments = fetchItemCommentSummary($dbh, $itemId);
            $item['comment_count'] = $comments['comment_count'];
            $item['latest_comment_body'] = $comments['latest_comment_body'];
            $item['latest_comment_created_at'] = $comments['latest_comment_created_at'];
            $item['latest_comment_ts'] = $comments['latest_comment_ts'];
            $item['latest_comment_user'] = $comments['latest_comment_user'];
        } catch (Throwable $e) {
            error_log('Fallback comment summary failed for item ' . $itemId . ': ' . $e->getMessage());
            $item['comment_count'] = 0;
            $item['latest_comment_body'] = null;
            $item['latest_comment_created_at'] = null;
            $item['latest_comment_ts'] = null;
            $item['latest_comment_user'] = null;
        }
    }
    unset($item);

    return $items;
}

// POST /api/items/{id}/contribution
// DELETE /api/items/{id}/contribution
if ('contribution' === $sub && null !== $id && ('POST' === $method || 'DELETE' === $method)) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $qty = max(1, min(MAX_QUANTITY, (int)($body['quantity'] ?? 1)));

    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);
    if ((int)$item['is_completed'] === 1) jsonError('Item already completed', 400);

    $current = fetchContributionSummary($dbh, $id, $uid);
    $currentUserQty = $current['my_contribution'];

    $dbh->beginTransaction();

    if ('POST' === $method) {
        $currentTotal = (int)$item['base_quantity'] + $current['total_extra'];
        $remaining = MAX_ITEM_TOTAL_QTY - $currentTotal;
        if ($remaining <= 0 || $qty > $remaining) {
            if ($dbh->inTransaction()) $dbh->rollBack();
            jsonError('Contribution limit reached', 400);
        }

        $stmt = $dbh->prepare(
            'INSERT INTO item_contributions (item_id, user_id, quantity)
             VALUES (:i, :u, :q)
             ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)'
        );
        $stmt->execute([':i' => $id, ':u' => $uid, ':q' => $qty]);

        logActivity($dbh, (int)$item['group_id'], $uid, $id, 'contribution_added', $item['name'], $qty);
        if ((int)$item['created_by'] !== $uid) {
            insertNotification($dbh, (int)$item['created_by'], (int)$item['id'], $uid, 'contribution_added', $qty);
        }
    } else {
        if ($currentUserQty < $qty) {
            if ($dbh->inTransaction()) $dbh->rollBack();
            jsonError('You can only remove your own added quantity', 400);
        }

        if ($currentUserQty === $qty) {
            $stmt = $dbh->prepare(
                'DELETE FROM item_contributions WHERE item_id = :i AND user_id = :u'
            );
            $stmt->execute([':i' => $id, ':u' => $uid]);
        } else {
            $stmt = $dbh->prepare(
                'UPDATE item_contributions
                    SET quantity = quantity - :q
                  WHERE item_id = :i AND user_id = :u'
            );
            $stmt->execute([':i' => $id, ':u' => $uid, ':q' => $qty]);
        }

        logActivity($dbh, (int)$item['group_id'], $uid, $id, 'contribution_removed', $item['name'], $qty);
        if ((int)$item['created_by'] !== $uid) {
            insertNotification($dbh, (int)$item['created_by'], (int)$item['id'], $uid, 'contribution_removed', $qty);
        }
    }

    $dbh->commit();
    $updated = getItemTotals($dbh, $id, $uid);
    jsonOut([
        'message' => 'Contribution updated',
        'item' => $updated,
    ]);
}

// PATCH /api/items/{id}/list-status
// Shared group state: keep items in either the shopping or not-needed list.
if ('list-status' === $sub && null !== $id && 'PATCH' === $method) {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body) || !array_key_exists('is_not_needed', $body)
        || !in_array($body['is_not_needed'], [true, false, 0, 1], true)) {
        jsonError('Invalid list status', 400);
    }
    $isNotNeeded = (int)(bool)$body['is_not_needed'];
    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);

    // Reset any completed mark when changing lists, avoiding accidental
    // deletion by the 24-hour completion cleanup.
    $stmt = $dbh->prepare(
        'UPDATE grocery_items
            SET is_not_needed = :status,
                is_completed = 0, completed_by = NULL, completed_at = NULL
          WHERE id = :id AND deleted_at IS NULL'
    );
    $stmt->execute([':status' => $isNotNeeded, ':id' => $id]);
    jsonOut(['message' => 'List status updated', 'is_not_needed' => (bool)$isNotNeeded]);
}

// PATCH /api/items/{id}/complete
// PATCH /api/items/{id}/uncomplete
if ('uncomplete' === $sub && null !== $id && 'PATCH' === $method) {
    $stmt = $dbh->prepare(
        'SELECT group_id, is_completed FROM grocery_items WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $item = $stmt->fetch();

    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);
    if (!$item['is_completed']) jsonOut(['message' => 'Already uncompleted']);

    $stmt = $dbh->prepare(
        'UPDATE grocery_items SET is_completed=0, completed_by=NULL, completed_at=NULL WHERE id=:id'
    );
    $stmt->execute([':id' => $id]);
    jsonOut(['message' => 'Uncompleted']);
}

// PATCH /api/items/{id}/type
if ('type' === $sub && null !== $id && 'PATCH' === $method) {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body) || !array_key_exists('is_staple', $body) || !is_bool($body['is_staple'])) {
        jsonError('Invalid item type', 422);
    }
    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);
    // Restart completion retention when converting, so an old staple cannot
    // immediately disappear under regular-item cleanup.
    $stmt = $dbh->prepare('UPDATE grocery_items SET is_staple = :staple,
        staple_repeat_every = NULL, staple_repeat_unit = NULL,
        is_completed = 0, completed_by = NULL, completed_at = NULL
        WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':staple' => $body['is_staple'] ? 1 : 0, ':id' => $id]);
    jsonOut(['message' => 'Item type updated', 'is_staple' => $body['is_staple']]);
}

// PATCH /api/items/{id}/staple-repeat
if ('staple-repeat' === $sub && null !== $id && 'PATCH' === $method) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $every = filter_var($body['every'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
    $unit = (string)($body['unit'] ?? '');
    if (false === $every || !in_array($unit, ['days', 'weeks'], true)) jsonError('Invalid staple repeat interval', 422);
    if ('weeks' === $unit && $every > 52) jsonError('Invalid staple repeat interval', 422);

    $stmt = $dbh->prepare('SELECT group_id, is_staple FROM grocery_items WHERE id = :id AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([':id' => $id]);
    $item = $stmt->fetch();
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);
    if ((int)$item['is_staple'] !== 1) jsonError('Repeat scheduling is only available for staple items', 400);

    $stmt = $dbh->prepare('UPDATE grocery_items SET staple_repeat_every = :every, staple_repeat_unit = :unit WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':every' => $every, ':unit' => $unit, ':id' => $id]);
    jsonOut(['message' => 'Staple repeat interval updated', 'staple_repeat_every' => $every, 'staple_repeat_unit' => $unit]);
}

if ('complete' === $sub && null !== $id && 'PATCH' === $method) {
    $item = fetchItemContext($dbh, $id);

    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);
    if ((int)$item['is_completed'] === 1) jsonOut(['message' => 'Already completed', 'email_notification' => 'not_requested']);
    if ((int)$item['is_not_needed'] === 1) jsonError('Item is not on the shopping list', 400);

    $dbh->beginTransaction();

    $stmt = $dbh->prepare(
        'UPDATE grocery_items
            SET is_completed = 1, completed_by = :uid, completed_at = NOW()
          WHERE id = :id AND is_completed = 0 AND is_not_needed = 0 AND deleted_at IS NULL'
    );
    $stmt->execute([':uid' => $uid, ':id' => $id]);
    if ($stmt->rowCount() === 0) {
        $dbh->rollBack();
        jsonOut(['message' => 'Already handled', 'email_notification' => 'not_requested']);
    }

    // The group-management setting controls regular (in-app + push) notifications to the group creator.
    // Only notify when another participant marks an item as taken.
    $groupNotification = $dbh->prepare(
        'SELECT g.created_by AS group_creator_id,
                g.notify_creator_on_item_taken,
                u.username AS creator_username,
                u.preferred_language AS creator_language
           FROM `groups` g
           JOIN users u ON u.id = g.created_by AND u.deleted_at IS NULL
          WHERE g.id = :group_id
            AND g.deleted_at IS NULL
          LIMIT 1'
    );
    $groupNotification->execute([':group_id' => (int)$item['group_id']]);
    $groupNotificationRow = $groupNotification->fetch();

    $notifyGroupCreator = $groupNotificationRow
        && (int)$groupNotificationRow['notify_creator_on_item_taken'] === 1
        && (int)$groupNotificationRow['group_creator_id'] !== (int)$uid;

    $actorName = '';
    $needsActorName = ((int)$item['created_by'] !== (int)$uid) || $notifyGroupCreator;
    if ($needsActorName) {
        $actor = $dbh->prepare('SELECT username FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $actor->execute([':id' => $uid]);
        $actorName = (string)($actor->fetchColumn() ?: 'משתתף/ת');
    }

    notifyCreatorAndContributors($dbh, $item, $uid, 'completed', 1);
    if ($notifyGroupCreator && (int)$groupNotificationRow['group_creator_id'] !== (int)$item['created_by']) {
        insertNotification($dbh, (int)$groupNotificationRow['group_creator_id'], (int)$item['id'], $uid, 'completed', 1);
    }
    logActivity($dbh, (int)$item['group_id'], $uid, $id, 'completed', $item['name'], 1);
    $dbh->commit();

    // Send high-urgency push notifications to item creator and (when enabled) group creator.
    $browserNotification = 'not_requested';
    $pushRecipients = [];
    if ((int)$item['created_by'] !== (int)$uid) {
        $pushRecipients[(int)$item['created_by']] = (string)($item['creator_language'] ?? 'he');
    }
    if ($notifyGroupCreator) {
        $gcId = (int)$groupNotificationRow['group_creator_id'];
        if (!isset($pushRecipients[$gcId])) {
            $pushRecipients[$gcId] = (string)($groupNotificationRow['creator_language'] ?? 'he');
        }
    }
    foreach ($pushRecipients as $recipientId => $recipientLang) {
        try {
            $pushPayload = formatItemTakenPushPayload(
                $recipientLang,
                $actorName,
                (string)$item['name'],
                (int)$id,
                (int)$item['group_id']
            );
            $sent = sendBrowserPush($dbh, $recipientId, $pushPayload);
            if ($sent) {
                $browserNotification = 'sent';
            } elseif ('not_requested' === $browserNotification) {
                $browserNotification = 'not_available';
            }
        } catch (Throwable $pushError) {
            if ('sent' !== $browserNotification) {
                $browserNotification = 'failed';
            }
            error_log('Browser notification failed for item ' . $id . ': ' . $pushError->getMessage());
        }
    }

    jsonOut(['message' => 'Completed', 'email_notification' => 'not_requested', 'browser_notification' => $browserNotification]);
}

// DELETE /api/items/{id}
if (null !== $id && 'DELETE' === $method) {
    $stmt = $dbh->prepare(
        'SELECT i.group_id, i.created_by, i.name, i.image_path, i.is_staple,
                g.created_by AS group_creator_id
           FROM grocery_items i
           JOIN `groups` g ON g.id = i.group_id AND g.deleted_at IS NULL
          WHERE i.id = :id
            AND i.deleted_at IS NULL
          LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $item = $stmt->fetch();

    if (!$item) jsonError('Item not found', 404);
    $isItemCreator = (int)$item['created_by'] === (int)$uid;
    $isGroupCreator = (int)$item['group_creator_id'] === (int)$uid;
    if ((int)($item['is_staple'] ?? 0) === 1 && !$isGroupCreator) {
        jsonError('Only the group creator can delete a staple item', 403);
    }
    if (!$isItemCreator && !$isGroupCreator) jsonError('Only the item creator or group creator can delete', 403);

    $dbh->beginTransaction();
    logActivity($dbh, (int)$item['group_id'], $uid, $id, 'deleted', $item['name'], 1);

    $stmt = $dbh->prepare(
        'UPDATE grocery_items
            SET deleted_at = UTC_TIMESTAMP(), deleted_by = :uid
          WHERE id = :id AND deleted_at IS NULL'
    );
    $stmt->execute([':uid' => $uid, ':id' => $id]);
    $dbh->commit();

    jsonOut(['message' => 'Deleted']);
}

// GET /api/items?group_id=X
if ('GET' === $method && null === $id && '' === $sub) {
    $groupId = isset($_GET['group_id']) ? (int)$_GET['group_id'] : 0;
    if (!$groupId) jsonError('group_id required');
    if (!isMember($dbh, $groupId, $uid)) jsonError('Forbidden', 403);

    // Check a specific queued addition after a lost/invalid response.
    // Scope the receipt to the authenticated creator and requested group.
    if (isset($_GET['client_request_id'])) {
        $requestId = (string)$_GET['client_request_id'];
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $requestId)) jsonError('Invalid request id', 400);
        $receipt = $dbh->prepare('SELECT id FROM grocery_items WHERE group_id = :g AND created_by = :u AND client_request_id = :req LIMIT 1');
        $receipt->execute([':g'=>$groupId, ':u'=>$uid, ':req'=>$requestId]);
        $found = $receipt->fetchColumn();
        jsonOut(['id'=>$found === false ? null : (int)$found, 'confirmed'=>$found !== false]);
    }

    purgeExpiredCompletedItems($dbh, $groupId);

    try {
        $stmt = $dbh->prepare(
            'SELECT i.id, i.name, i.image_path, i.is_staple, i.is_not_needed, i.staple_repeat_every, i.staple_repeat_unit, i.quantity AS base_quantity,
                    i.quantity + COALESCE(extra.total_extra, 0) AS quantity,
                    i.is_completed,
                    i.created_at, i.completed_at,
                    UNIX_TIMESTAMP(i.created_at) AS created_ts,
                    CASE WHEN i.completed_at IS NULL THEN NULL ELSE UNIX_TIMESTAMP(i.completed_at) END AS completed_ts,
                    i.created_by,
                    u.username AS creator,
                    c.username AS completer,
                    COALESCE(my.quantity, 0) AS my_contribution_qty,
                    ' . (int)MAX_ITEM_TOTAL_QTY . ' AS total_limit,
                    GREATEST(0, ' . (int)MAX_ITEM_TOTAL_QTY . ' - (i.quantity + COALESCE(extra.total_extra, 0))) AS total_remaining,
                    (SELECT COALESCE(SUM(
                                CASE
                                    WHEN al.action = \'completed\' THEN 3
                                    WHEN al.action IN (\'added\', \'deleted\') THEN 2
                                    WHEN al.action IN (\'contribution_added\', \'contribution_removed\') THEN 1
                                    ELSE 0
                                END
                            ), 0)
                       FROM activity_log al
                      WHERE al.group_id = i.group_id
                        AND (
                            (TRIM(i.name) <> \'\' AND al.item_name = i.name)
                            OR (TRIM(i.name) = \'\' AND al.item_id = i.id)
                        )) AS usage_count,
                    ic.comment_count,
                    latest.body AS latest_comment_body,
                    latest.created_at AS latest_comment_created_at,
                    UNIX_TIMESTAMP(latest.created_at) AS latest_comment_ts,
                    latest_user.username AS latest_comment_user
               FROM grocery_items i
               JOIN users u ON u.id = i.created_by AND u.deleted_at IS NULL
               LEFT JOIN users c ON c.id = i.completed_by AND c.deleted_at IS NULL
               LEFT JOIN (
                    SELECT item_id, SUM(quantity) AS total_extra
                      FROM item_contributions
                     GROUP BY item_id
               ) extra ON extra.item_id = i.id
               LEFT JOIN (
                    SELECT item_id, SUM(quantity) AS quantity
                      FROM item_contributions
                     WHERE user_id = :uid
                     GROUP BY item_id
               ) my ON my.item_id = i.id
               LEFT JOIN (
                    SELECT c1.item_id, COUNT(*) AS comment_count
                      FROM item_comments c1
                      JOIN users u1 ON u1.id = c1.user_id AND u1.deleted_at IS NULL
                     WHERE c1.deleted_at IS NULL
                     GROUP BY c1.item_id
               ) ic ON ic.item_id = i.id
               LEFT JOIN item_comments latest ON latest.id = (
                    SELECT c2.id FROM item_comments c2
                    JOIN users u2 ON u2.id = c2.user_id AND u2.deleted_at IS NULL
                    WHERE c2.item_id = i.id AND c2.deleted_at IS NULL
                    ORDER BY c2.id DESC LIMIT 1
               )
               LEFT JOIN users latest_user ON latest_user.id = latest.user_id
              WHERE i.group_id = :g
                AND i.deleted_at IS NULL
              ORDER BY i.is_completed ASC, i.is_staple DESC, usage_count DESC, i.created_at DESC'
        );
        $stmt->execute([':g' => $groupId, ':uid' => $uid]);
        $items = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('Item list fallback used: ' . $e->getMessage());
        $items = fetchItemsFallback($dbh, $groupId, (int)$uid);
    }

    // Defensive deduplication so duplicate contribution rows can never emit the same item ID twice.
    $uniqueItems = [];
    $seenItemIds = [];
    foreach ($items as $itemRow) {
        $rowId = (int)($itemRow['id'] ?? 0);
        if ($rowId > 0 && isset($seenItemIds[$rowId])) continue;
        if ($rowId > 0) $seenItemIds[$rowId] = true;
        $uniqueItems[] = $itemRow;
    }
    $items = $uniqueItems;

    $receipts = $dbh->prepare('SELECT id, client_request_id FROM grocery_items WHERE group_id = :g AND created_by = :u AND client_request_id IS NOT NULL AND deleted_at IS NULL');
    $receipts->execute([':g'=>$groupId, ':u'=>$uid]);
    $receiptByItem = $receipts->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($items as &$item) if (isset($receiptByItem[$item['id']])) $item['client_request_id'] = $receiptByItem[$item['id']];
    unset($item);

    jsonOut([
        'items' => $items,
        'suggestions' => fetchItemSuggestions($dbh, $groupId),
        'server_now' => time()
    ]);
}

// POST /api/items
// Only the collection route creates a new item. Nested POST routes such as
// /api/items/{id}/comments and /api/items/{id}/image are handled below.
if ('POST' === $method && null === $id && '' === $sub) {
    $syncStartedAt = microtime(true);
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    $isMultipart = str_contains($contentType, 'multipart/form-data');
    $body    = $isMultipart ? $_POST : (json_decode(file_get_contents('php://input'), true) ?? []);
    $name    = trim((string)($body['name'] ?? ''));
    $groupId = (int)($body['group_id'] ?? 0);
    $qty     = max(1, min(MAX_QUANTITY, (int)($body['quantity'] ?? 1)));
    $isStaple = filter_var($body['is_staple'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $isNotNeeded = filter_var($body['is_not_needed'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $clientRequestId = trim((string)($body['client_request_id'] ?? ''));
    if ($clientRequestId !== '' && !preg_match('/^[a-f0-9-]{36}$/i', $clientRequestId)) {
        jsonError('Invalid request id', 400);
    }
    $imagePath = null;
    $hasImageUpload = $isMultipart
        && isset($_FILES['image'])
        && UPLOAD_ERR_NO_FILE !== (int)($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE);

    if ('' === $name && !$hasImageUpload) jsonError('Item name or image required');
    if (!$groupId)     jsonError('group_id required');
    if (strlen($name) > MAX_ITEM_NAME_LEN) jsonError('Name too long');
    if (!isMember($dbh, $groupId, $uid))   jsonError('Forbidden', 403);
    if ($qty > MAX_ITEM_TOTAL_QTY) jsonError('Contribution limit reached', 400);
    // Replayed requests return their original item, even if the response to the
    // first request was lost. This prevents duplicate offline additions.
    if ($clientRequestId !== '') {
        $previous = $dbh->prepare('SELECT id FROM grocery_items WHERE group_id = :g AND created_by = :uid AND client_request_id = :req LIMIT 1');
        $previous->execute([':g' => $groupId, ':uid' => $uid, ':req' => $clientRequestId]);
        $existingId = (int)($previous->fetchColumn() ?: 0);
        if ($existingId) {
            diagnosticsLog($dbh, ['severity'=>'info','category'=>'synchronization','component'=>'items','event_code'=>'duplicate_operation','sync_operation_id'=>$clientRequestId,'group_id'=>$groupId,'user_id'=>$uid,'message'=>'Item add replay was confirmed by receipt','details'=>['committed'=>true,'client_acknowledged'=>true]]);
            jsonOut(['id' => $existingId, 'message' => 'Already processed', 'replayed' => true]);
        }
    }

    if ('' !== $name) assertContentAllowed($dbh, $name, (int)$uid, 'item_name', 'item');

    if ($hasImageUpload) {
        $imagePath = saveUploadedItemImage($_FILES['image']);
    }

    // Duplicate-name handling applies only when the user supplied a name.
    // Image-only items may appear more than once.
    if ('' !== $name) {
        $stmt = $dbh->prepare(
            'SELECT id, name, is_completed
               FROM grocery_items
              WHERE group_id = :g
                AND name = :n
                AND deleted_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([':g' => $groupId, ':n' => $name]);
        $existing = $stmt->fetch();
        if ($existing) {
            $existingItem = getItemTotals($dbh, (int)$existing['id'], $uid);
            jsonOut([
                'error' => 'Item already exists',
                'existing_item' => $existingItem,
                'can_add_to_existing' => (int)$existing['is_completed'] === 0
                    && (int)($existingItem['total_remaining'] ?? MAX_ITEM_TOTAL_QTY) > 0,
            ], 409);
        }
    }

    $dbh->beginTransaction();
    $stmt = $dbh->prepare(
        'INSERT INTO grocery_items (group_id, created_by, name, image_path, is_staple, is_not_needed, quantity, client_request_id) VALUES (:g, :u, :n, :img, :staple, :not_needed, :q, :req)'
    );
    try {
        $stmt->execute([':g' => $groupId, ':u' => $uid, ':n' => $name, ':img' => $imagePath, ':staple' => $isStaple ? 1 : 0, ':not_needed' => $isNotNeeded ? 1 : 0, ':q' => $qty, ':req' => $clientRequestId !== '' ? $clientRequestId : null]);
    } catch (PDOException $e) {
        $dbh->rollBack();
        if ($clientRequestId !== '' && (string)$e->getCode() === '23000') {
            $previous = $dbh->prepare('SELECT id FROM grocery_items WHERE group_id = :g AND created_by = :uid AND client_request_id = :req LIMIT 1');
            $previous->execute([':g' => $groupId, ':uid' => $uid, ':req' => $clientRequestId]);
            $existingId = (int)($previous->fetchColumn() ?: 0);
            if ($existingId) jsonOut(['id' => $existingId, 'message' => 'Already processed', 'replayed' => true]);
        }
        throw $e;
    }
    $itemId = (int)$dbh->lastInsertId();

    logActivity($dbh, $groupId, $uid, $itemId, 'added', $name, $qty);
    $dbh->commit();

    if ($clientRequestId !== '') diagnosticsLog($dbh, ['severity'=>'info','category'=>'synchronization','component'=>'items','event_code'=>'item_add_committed','sync_operation_id'=>$clientRequestId,'group_id'=>$groupId,'user_id'=>$uid,'message'=>'Item addition committed','details'=>['committed'=>true,'duration_ms'=>(int)round((microtime(true)-$syncStartedAt)*1000)]]);

    jsonOut(['id' => $itemId, 'name' => $name, 'image_path' => $imagePath, 'is_staple' => $isStaple, 'is_not_needed' => $isNotNeeded, 'quantity' => $qty], 201);
}

// POST /api/items/{id}/comments
// GET  /api/items/{id}/comments
if ('comments' === $sub && null !== $id) {
    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);

    if ('GET' === $method) {
        $stmt = $dbh->prepare(
            'SELECT c.id, c.body, c.created_at, UNIX_TIMESTAMP(c.created_at) AS created_ts, u.username
               FROM item_comments c
               JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
              WHERE c.item_id = :id
                AND c.deleted_at IS NULL
              ORDER BY c.id DESC'
        );
        $stmt->execute([':id' => $id]);
        jsonOut([
            'items' => $stmt->fetchAll(),
            'server_now' => time(),
        ]);
    }

    if ('POST' === $method) {
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $comment = trim((string)($body['body'] ?? ''));
        if ('' === $comment) jsonError('Comment required');
        $commentLength = preg_match_all('/./us', $comment, $matches);
        if (false === $commentLength) {
            $commentLength = strlen($comment);
        }
        if ($commentLength > 500) jsonError('Comment too long');
        assertContentAllowed($dbh, $comment, (int)$uid, 'comment', 'item', (int)$id);

        $stmt = $dbh->prepare('SELECT username FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $uid]);
        $username = (string)($stmt->fetchColumn() ?: 'משתתף/ת');

        $emailPayload = null;
        if ((int)$item['created_by'] !== (int)$uid) {
            $stmt = $dbh->prepare(
                'SELECT username, email
                   FROM users
                  WHERE id = :id
                    AND deleted_at IS NULL
                  LIMIT 1'
            );
            $stmt->execute([':id' => (int)$item['created_by']]);
            $owner = $stmt->fetch();
            if ($owner) {
                $emailPayload = [
                    'to' => (string)$owner['email'],
                    'recipient_name' => (string)$owner['username'],
                ];
            }
        }

        $stmt = $dbh->prepare(
            'INSERT INTO item_comments (item_id, user_id, body)
             VALUES (:i, :u, :b)'
        );
        $stmt->execute([':i' => $id, ':u' => $uid, ':b' => $comment]);
        $commentId = (int)$dbh->lastInsertId();

        $emailNotification = 'not_requested';
        if ((int)$item['created_by'] !== (int)$uid) {
            try {
                sendBrowserPush($dbh, (int)$item['created_by'], [
                    'title' => 'SharedCart',
                    'body' => $username . ': ' . mb_substr($comment, 0, 120, 'UTF-8'),
                    'tag' => 'item-comment-' . $id,
                    'url' => '/index.html?group=' . (int)$item['group_id'],
                ]);
            } catch (Throwable $e) {
                error_log('Comment push notification failed for item ' . $id . ': ' . $e->getMessage());
            }
        }

        jsonOut([
            'message' => 'Comment added',
            'email_notification' => $emailNotification,
            'comment' => [
                'id' => $commentId,
                'body' => $comment,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'created_ts' => time(),
                'username' => $username,
            ],
        ], 201);
    }

    jsonError('Method not allowed', 405);
}

// GET /api/items/{id}/image
if ('image' === $sub && null !== $id && 'GET' === $method) {
    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);

    $rawPath = trim((string)($item['image_path'] ?? ''));
    if ('' === $rawPath) jsonError('Image not found', 404);

    $cleanRel = ltrim(preg_replace('#^\./+#', '', $rawPath) ?? $rawPath, '/');
    $htdocsRoot = realpath(__DIR__ . '/../..');
    $absPath = $htdocsRoot ? realpath($htdocsRoot . DIRECTORY_SEPARATOR . $cleanRel) : false;
    $allowedUploads = $htdocsRoot ? realpath($htdocsRoot . DIRECTORY_SEPARATOR . 'uploads') : false;
    $allowedImg = $htdocsRoot ? realpath($htdocsRoot . DIRECTORY_SEPARATOR . 'img') : false;
    $isAllowed = is_string($absPath) && is_file($absPath) && (
        (is_string($allowedUploads) && str_starts_with($absPath, $allowedUploads . DIRECTORY_SEPARATOR)) ||
        (is_string($allowedImg) && str_starts_with($absPath, $allowedImg . DIRECTORY_SEPARATOR))
    );
    if (!$isAllowed) jsonError('Image file not found', 404);

    $mime = function_exists('finfo_open')
        ? (string)((new finfo(FILEINFO_MIME_TYPE))->file($absPath) ?: 'image/jpeg')
        : 'image/jpeg';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        jsonError('Unsupported image format', 415);
    }

    header_remove('Content-Type');
    header_remove('Pragma');
    header_remove('Expires');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($absPath));
    header('Cache-Control: private, max-age=3600');
    readfile($absPath);
    exit;
}

// POST /api/items/{id}/image
if ('image' === $sub && null !== $id && 'POST' === $method) {
    $item = fetchItemContext($dbh, $id);
    if (!$item) jsonError('Item not found', 404);
    if (!isMember($dbh, (int)$item['group_id'], $uid)) jsonError('Forbidden', 403);

    if (!isset($_FILES['image'])) jsonError('Image upload failed', 400);
    $newPath = saveUploadedItemImage($_FILES['image']);
    $oldPath = (string)($item['image_path'] ?? '');

    $stmt = $dbh->prepare('UPDATE grocery_items SET image_path = :img WHERE id = :id');
    $stmt->execute([':img' => $newPath, ':id' => $id]);
    deleteUploadedItemImage($oldPath);

    jsonOut([
        'message' => 'Image updated',
        'image_path' => $newPath,
    ]);
}

jsonError('Method not allowed', 405);
