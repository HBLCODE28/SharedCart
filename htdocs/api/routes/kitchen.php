<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';

$auth = requireAuth();
$uid = (int)$auth['sub'];
$dbh = getDb();

const KITCHEN_AREAS = ['fridge_inside', 'fridge_door', 'vegetable_drawers', 'freezer', 'pantry'];
const KITCHEN_MAX_PHOTOS_PER_AREA = 3;

function kitchenExtraTableMissing(PDOException $e): bool {
    $code = (string)$e->getCode();
    if ('42S02' === $code) return true;
    $msg = strtolower($e->getMessage());
    return str_contains($msg, 'kitchen_area_photo_slots') &&
        (str_contains($msg, "doesn't exist") || str_contains($msg, 'no such table') || str_contains($msg, 'not found'));
}

function kitchenCanAccess(PDO $dbh, int $groupId, int $userId): bool {
    $stmt = $dbh->prepare(
        'SELECT 1
          FROM `groups` g
          LEFT JOIN group_members gm
            ON gm.group_id = g.id
           AND gm.user_id = :member_user_id
         WHERE g.id = :group_id
           AND g.deleted_at IS NULL
           AND (gm.user_id IS NOT NULL OR g.created_by = :creator_user_id)
          LIMIT 1'
    );
    $stmt->execute([
        ':group_id' => $groupId,
        ':member_user_id' => $userId,
        ':creator_user_id' => $userId,
    ]);
    return (bool)$stmt->fetch();
}

function kitchenRestoreApprovedMembership(PDO $dbh, int $groupId, int $userId): bool {
    $approved = $dbh->prepare(
        'SELECT 1
           FROM group_join_requests r
           JOIN `groups` g ON g.id = r.group_id AND g.deleted_at IS NULL
           JOIN users u ON u.id = r.user_id AND u.deleted_at IS NULL
          WHERE r.group_id = :group_id
            AND r.user_id = :user_id
            AND r.status = "approved"
          LIMIT 1'
    );
    $approved->execute([':group_id' => $groupId, ':user_id' => $userId]);
    if (!$approved->fetch()) return false;

    $restore = $dbh->prepare(
        'INSERT IGNORE INTO group_members (group_id, user_id)
         VALUES (:group_id, :user_id)'
    );
    $restore->execute([':group_id' => $groupId, ':user_id' => $userId]);

    return kitchenCanAccess($dbh, $groupId, $userId);
}

function kitchenCleanExpiredPreviousImages(PDO $dbh, int $groupId): void {
    $stmt = $dbh->prepare(
        'SELECT id, previous_image_path
           FROM kitchen_area_photos
          WHERE group_id = :group_id
            AND previous_image_path IS NOT NULL
            AND previous_image_expires_at <= UTC_TIMESTAMP()'
    );
    $stmt->execute([':group_id' => $groupId]);
    foreach ($stmt->fetchAll() as $row) {
        deleteUploadedKitchenImage((string)$row['previous_image_path']);
        $clear = $dbh->prepare(
            'UPDATE kitchen_area_photos
                SET previous_image_path = NULL, previous_image_expires_at = NULL
              WHERE id = :id'
        );
        $clear->execute([':id' => (int)$row['id']]);
    }

    try {
        $extraStmt = $dbh->prepare(
            'SELECT id, previous_image_path
               FROM kitchen_area_photo_slots
              WHERE group_id = :group_id
                AND previous_image_path IS NOT NULL
                AND previous_image_expires_at <= UTC_TIMESTAMP()'
        );
        $extraStmt->execute([':group_id' => $groupId]);
        foreach ($extraStmt->fetchAll() as $row) {
            deleteUploadedKitchenImage((string)$row['previous_image_path']);
            $clear = $dbh->prepare(
                'UPDATE kitchen_area_photo_slots
                    SET previous_image_path = NULL, previous_image_expires_at = NULL
                  WHERE id = :id'
            );
            $clear->execute([':id' => (int)$row['id']]);
        }
    } catch (PDOException $e) {
        if (!kitchenExtraTableMissing($e)) throw $e;
    }
}

function kitchenParseSlot(mixed $raw, int $default = 1): int {
    if ($raw === null || $raw === '') return $default;
    if (!is_numeric($raw)) jsonError('Invalid photo slot', 400);
    $slot = (int)$raw;
    if ($slot < 1 || $slot > KITCHEN_MAX_PHOTOS_PER_AREA) {
        jsonError('Invalid photo slot', 400);
    }
    return $slot;
}

function kitchenOccupiedSlots(PDO $dbh, int $groupId, string $area): array {
    $slots = [];
    $s1 = $dbh->prepare(
        'SELECT 1 FROM kitchen_area_photos WHERE group_id = :group_id AND area_code = :area LIMIT 1'
    );
    $s1->execute([':group_id' => $groupId, ':area' => $area]);
    if ($s1->fetchColumn()) {
        $slots[1] = true;
    }

    try {
        $extra = $dbh->prepare(
            'SELECT slot FROM kitchen_area_photo_slots WHERE group_id = :group_id AND area_code = :area ORDER BY slot ASC'
        );
        $extra->execute([':group_id' => $groupId, ':area' => $area]);
        foreach ($extra->fetchAll() as $row) {
            $slotNum = (int)$row['slot'];
            if ($slotNum >= 2 && $slotNum <= KITCHEN_MAX_PHOTOS_PER_AREA) {
                $slots[$slotNum] = true;
            }
        }
    } catch (PDOException $e) {
        if (!kitchenExtraTableMissing($e)) throw $e;
    }

    return $slots;
}

$groupId = (int)($_GET['group_id'] ?? $_POST['group_id'] ?? 0);
if (!$groupId) jsonError('group_id required');
if (!kitchenCanAccess($dbh, $groupId, $uid) && !kitchenRestoreApprovedMembership($dbh, $groupId, $uid)) {
    jsonError('Forbidden', 403);
}
kitchenCleanExpiredPreviousImages($dbh, $groupId);

if ('GET' === $method && 'image' === ($_GET['action'] ?? '')) {
    $area = trim((string)($_GET['area'] ?? ''));
    if (!in_array($area, KITCHEN_AREAS, true)) jsonError('Invalid kitchen area', 400);
    $slot = kitchenParseSlot($_GET['slot'] ?? null, 1);

    $rawPath = '';
    if (1 === $slot) {
        $stmt = $dbh->prepare(
            'SELECT image_path
               FROM kitchen_area_photos
              WHERE group_id = :group_id AND area_code = :area
              LIMIT 1'
        );
        $stmt->execute([':group_id' => $groupId, ':area' => $area]);
        $rawPath = trim((string)($stmt->fetchColumn() ?: ''));
    } else {
        try {
            $stmt = $dbh->prepare(
                'SELECT image_path
                   FROM kitchen_area_photo_slots
                  WHERE group_id = :group_id AND area_code = :area AND slot = :slot
                  LIMIT 1'
            );
            $stmt->execute([':group_id' => $groupId, ':area' => $area, ':slot' => $slot]);
            $rawPath = trim((string)($stmt->fetchColumn() ?: ''));
        } catch (PDOException $e) {
            if (!kitchenExtraTableMissing($e)) throw $e;
            $rawPath = '';
        }
    }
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

if ('GET' === $method) {
    $stmt = $dbh->prepare(
        'SELECT kp.area_code, kp.image_path, kp.previous_image_path, kp.previous_image_expires_at,
                kp.updated_at, UNIX_TIMESTAMP(kp.updated_at) AS updated_ts, u.username AS updated_by
           FROM kitchen_area_photos kp
           JOIN users u ON u.id = kp.created_by AND u.deleted_at IS NULL
          WHERE kp.group_id = :group_id
          ORDER BY kp.area_code ASC'
    );
    $stmt->execute([':group_id' => $groupId]);
    $byArea = [];
    foreach ($stmt->fetchAll() as $row) {
        $areaCode = (string)$row['area_code'];
        $byArea[$areaCode][1] = [
            'slot' => 1,
            'image_path' => (string)$row['image_path'],
            'previous_image_path' => $row['previous_image_path'],
            'previous_image_expires_at' => $row['previous_image_expires_at'],
            'updated_at' => $row['updated_at'],
            'updated_ts' => (int)$row['updated_ts'],
            'updated_by' => $row['updated_by'],
        ];
    }

    try {
        $extraStmt = $dbh->prepare(
            'SELECT ks.area_code, ks.slot, ks.image_path, ks.previous_image_path, ks.previous_image_expires_at,
                    ks.updated_at, UNIX_TIMESTAMP(ks.updated_at) AS updated_ts, u.username AS updated_by
               FROM kitchen_area_photo_slots ks
               JOIN users u ON u.id = ks.created_by AND u.deleted_at IS NULL
              WHERE ks.group_id = :group_id
              ORDER BY ks.area_code ASC, ks.slot ASC'
        );
        $extraStmt->execute([':group_id' => $groupId]);
        foreach ($extraStmt->fetchAll() as $row) {
            $areaCode = (string)$row['area_code'];
            $slotNum = (int)$row['slot'];
            if ($slotNum < 2 || $slotNum > KITCHEN_MAX_PHOTOS_PER_AREA) continue;
            $byArea[$areaCode][$slotNum] = [
                'slot' => $slotNum,
                'image_path' => (string)$row['image_path'],
                'previous_image_path' => $row['previous_image_path'],
                'previous_image_expires_at' => $row['previous_image_expires_at'],
                'updated_at' => $row['updated_at'],
                'updated_ts' => (int)$row['updated_ts'],
                'updated_by' => $row['updated_by'],
            ];
        }
    } catch (PDOException $e) {
        if (!kitchenExtraTableMissing($e)) throw $e;
    }

    $areasOut = [];
    foreach ($byArea as $areaCode => $slotMap) {
        ksort($slotMap);
        $photos = array_values($slotMap);
        if (!$photos) continue;
        $primary = $photos[0];
        $latest = $primary;
        foreach ($photos as $photoItem) {
            if ((int)$photoItem['updated_ts'] > (int)$latest['updated_ts']) {
                $latest = $photoItem;
            }
        }
        $areasOut[] = [
            'area_code' => $areaCode,
            'image_path' => $primary['image_path'],
            'previous_image_path' => $primary['previous_image_path'],
            'previous_image_expires_at' => $primary['previous_image_expires_at'],
            'updated_at' => $latest['updated_at'],
            'updated_ts' => (int)$latest['updated_ts'],
            'updated_by' => $latest['updated_by'],
            'photos' => $photos,
        ];
    }

    jsonOut([
        'areas' => $areasOut,
        'server_now' => time(),
        'max_photos_per_area' => KITCHEN_MAX_PHOTOS_PER_AREA,
    ]);
}

$area = trim((string)($_GET['area'] ?? $_POST['area'] ?? ''));
if (!in_array($area, KITCHEN_AREAS, true)) jsonError('Invalid kitchen area');

if ('POST' === $method) {
    if (!isset($_FILES['image'])) jsonError('Image upload failed', 400);

    $rawSlot = $_GET['slot'] ?? $_POST['slot'] ?? null;
    $mode = trim((string)($_GET['mode'] ?? $_POST['mode'] ?? ''));

    if ($rawSlot !== null && $rawSlot !== '' && 'add' !== $mode) {
        $targetSlot = kitchenParseSlot($rawSlot, 1);
    } else {
        $occupied = kitchenOccupiedSlots($dbh, $groupId, $area);
        $targetSlot = 0;
        for ($candidate = 1; $candidate <= KITCHEN_MAX_PHOTOS_PER_AREA; $candidate++) {
            if (empty($occupied[$candidate])) {
                $targetSlot = $candidate;
                break;
            }
        }
        if (0 === $targetSlot) {
            jsonError('Maximum 3 photos per kitchen area', 400);
        }
    }

    $newPath = saveUploadedKitchenImage($_FILES['image']);

    if (1 === $targetSlot) {
        $existingStmt = $dbh->prepare(
            'SELECT id, image_path, previous_image_path
               FROM kitchen_area_photos
              WHERE group_id = :group_id AND area_code = :area
              LIMIT 1'
        );
        $existingStmt->execute([':group_id' => $groupId, ':area' => $area]);
        $existing = $existingStmt->fetch();

        if ($existing) {
            deleteUploadedKitchenImage((string)($existing['previous_image_path'] ?? ''));
            $stmt = $dbh->prepare(
                'UPDATE kitchen_area_photos
                    SET image_path = :image_path,
                        previous_image_path = :previous_image_path,
                        previous_image_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . (int)KITCHEN_PREVIOUS_IMAGE_RETENTION_HOURS . ' HOUR),
                        created_by = :user_id
                  WHERE id = :id'
            );
            $stmt->execute([
                ':image_path' => $newPath,
                ':previous_image_path' => (string)$existing['image_path'],
                ':user_id' => $uid,
                ':id' => (int)$existing['id'],
            ]);
        } else {
            $stmt = $dbh->prepare(
                'INSERT INTO kitchen_area_photos (group_id, area_code, image_path, created_by)
                 VALUES (:group_id, :area, :image_path, :user_id)'
            );
            $stmt->execute([':group_id' => $groupId, ':area' => $area, ':image_path' => $newPath, ':user_id' => $uid]);
        }
    } else {
        try {
            $existingStmt = $dbh->prepare(
                'SELECT id, image_path, previous_image_path
                   FROM kitchen_area_photo_slots
                  WHERE group_id = :group_id AND area_code = :area AND slot = :slot
                  LIMIT 1'
            );
            $existingStmt->execute([':group_id' => $groupId, ':area' => $area, ':slot' => $targetSlot]);
            $existing = $existingStmt->fetch();

            if ($existing) {
                deleteUploadedKitchenImage((string)($existing['previous_image_path'] ?? ''));
                $stmt = $dbh->prepare(
                    'UPDATE kitchen_area_photo_slots
                        SET image_path = :image_path,
                            previous_image_path = :previous_image_path,
                            previous_image_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . (int)KITCHEN_PREVIOUS_IMAGE_RETENTION_HOURS . ' HOUR),
                            created_by = :user_id
                      WHERE id = :id'
                );
                $stmt->execute([
                    ':image_path' => $newPath,
                    ':previous_image_path' => (string)$existing['image_path'],
                    ':user_id' => $uid,
                    ':id' => (int)$existing['id'],
                ]);
            } else {
                $stmt = $dbh->prepare(
                    'INSERT INTO kitchen_area_photo_slots (group_id, area_code, slot, image_path, created_by)
                     VALUES (:group_id, :area, :slot, :image_path, :user_id)'
                );
                $stmt->execute([
                    ':group_id' => $groupId,
                    ':area' => $area,
                    ':slot' => $targetSlot,
                    ':image_path' => $newPath,
                    ':user_id' => $uid,
                ]);
            }
        } catch (PDOException $e) {
            deleteUploadedKitchenImage($newPath);
            if (kitchenExtraTableMissing($e)) {
                jsonError('Multiple kitchen photos require the database migration to be applied first', 503);
            }
            throw $e;
        }
    }

    jsonOut(['message' => 'Kitchen photo updated', 'slot' => $targetSlot], 201);
}

if ('PATCH' === $method && 'restore' === ($_GET['action'] ?? '')) {
    $slot = kitchenParseSlot($_GET['slot'] ?? $_POST['slot'] ?? null, 1);

    if (1 === $slot) {
        $stmt = $dbh->prepare(
            'SELECT id, image_path, previous_image_path, previous_image_expires_at
               FROM kitchen_area_photos
              WHERE group_id = :group_id AND area_code = :area
              LIMIT 1'
        );
        $stmt->execute([':group_id' => $groupId, ':area' => $area]);
        $photo = $stmt->fetch();
        if (!$photo || empty($photo['previous_image_path']) || empty($photo['previous_image_expires_at'])) {
            jsonError('No previous image to restore', 404);
        }
        $restore = $dbh->prepare(
            'UPDATE kitchen_area_photos
                SET image_path = :image_path,
                    previous_image_path = NULL,
                    previous_image_expires_at = NULL
              WHERE id = :id'
        );
        $restore->execute([
            ':image_path' => (string)$photo['previous_image_path'],
            ':id' => (int)$photo['id'],
        ]);
        deleteUploadedKitchenImage((string)$photo['image_path']);
        jsonOut(['message' => 'Previous kitchen photo restored']);
    }

    try {
        $stmt = $dbh->prepare(
            'SELECT id, image_path, previous_image_path, previous_image_expires_at
               FROM kitchen_area_photo_slots
              WHERE group_id = :group_id AND area_code = :area AND slot = :slot
              LIMIT 1'
        );
        $stmt->execute([':group_id' => $groupId, ':area' => $area, ':slot' => $slot]);
        $photo = $stmt->fetch();
        if (!$photo || empty($photo['previous_image_path']) || empty($photo['previous_image_expires_at'])) {
            jsonError('No previous image to restore', 404);
        }
        $restore = $dbh->prepare(
            'UPDATE kitchen_area_photo_slots
                SET image_path = :image_path,
                    previous_image_path = NULL,
                    previous_image_expires_at = NULL
              WHERE id = :id'
        );
        $restore->execute([
            ':image_path' => (string)$photo['previous_image_path'],
            ':id' => (int)$photo['id'],
        ]);
        deleteUploadedKitchenImage((string)$photo['image_path']);
        jsonOut(['message' => 'Previous kitchen photo restored']);
    } catch (PDOException $e) {
        if (kitchenExtraTableMissing($e)) jsonError('No previous image to restore', 404);
        throw $e;
    }
}

if ('DELETE' === $method) {
    $slot = kitchenParseSlot($_GET['slot'] ?? null, 1);

    if (1 === $slot) {
        $stmt = $dbh->prepare(
            'SELECT id, image_path, previous_image_path
               FROM kitchen_area_photos
              WHERE group_id = :group_id AND area_code = :area
              LIMIT 1'
        );
        $stmt->execute([':group_id' => $groupId, ':area' => $area]);
        $primary = $stmt->fetch();
        if (!$primary) jsonError('Image not found', 404);

        $extraRows = [];
        try {
            $extraStmt = $dbh->prepare(
                'SELECT id, slot, image_path, previous_image_path, previous_image_expires_at, created_by, updated_at
                   FROM kitchen_area_photo_slots
                  WHERE group_id = :group_id AND area_code = :area
                  ORDER BY slot ASC'
            );
            $extraStmt->execute([':group_id' => $groupId, ':area' => $area]);
            $extraRows = $extraStmt->fetchAll();
        } catch (PDOException $e) {
            if (!kitchenExtraTableMissing($e)) throw $e;
        }

        if ($extraRows) {
            $promoted = array_shift($extraRows);
            $promoteStmt = $dbh->prepare(
                'UPDATE kitchen_area_photos
                    SET image_path = :image_path,
                        previous_image_path = :previous_image_path,
                        previous_image_expires_at = :previous_image_expires_at,
                        created_by = :created_by,
                        updated_at = :updated_at
                  WHERE id = :id'
            );
            $promoteStmt->execute([
                ':image_path' => (string)$promoted['image_path'],
                ':previous_image_path' => $promoted['previous_image_path'],
                ':previous_image_expires_at' => $promoted['previous_image_expires_at'],
                ':created_by' => (int)$promoted['created_by'],
                ':updated_at' => $promoted['updated_at'],
                ':id' => (int)$primary['id'],
            ]);
            $delPromoted = $dbh->prepare('DELETE FROM kitchen_area_photo_slots WHERE id = :id');
            $delPromoted->execute([':id' => (int)$promoted['id']]);

            $nextSlot = 2;
            foreach ($extraRows as $rem) {
                if ((int)$rem['slot'] !== $nextSlot) {
                    $shift = $dbh->prepare('UPDATE kitchen_area_photo_slots SET slot = :slot WHERE id = :id');
                    $shift->execute([':slot' => $nextSlot, ':id' => (int)$rem['id']]);
                }
                $nextSlot++;
            }
        } else {
            $del = $dbh->prepare('DELETE FROM kitchen_area_photos WHERE id = :id');
            $del->execute([':id' => (int)$primary['id']]);
        }

        deleteUploadedKitchenImage((string)$primary['image_path']);
        if (!empty($primary['previous_image_path'])) {
            deleteUploadedKitchenImage((string)$primary['previous_image_path']);
        }
        jsonOut(['message' => 'Kitchen photo deleted']);
    }

    try {
        $stmt = $dbh->prepare(
            'SELECT id, image_path, previous_image_path
               FROM kitchen_area_photo_slots
              WHERE group_id = :group_id AND area_code = :area AND slot = :slot
              LIMIT 1'
        );
        $stmt->execute([':group_id' => $groupId, ':area' => $area, ':slot' => $slot]);
        $target = $stmt->fetch();
        if (!$target) jsonError('Image not found', 404);

        $del = $dbh->prepare('DELETE FROM kitchen_area_photo_slots WHERE id = :id');
        $del->execute([':id' => (int)$target['id']]);

        $remStmt = $dbh->prepare(
            'SELECT id, slot
               FROM kitchen_area_photo_slots
              WHERE group_id = :group_id AND area_code = :area
              ORDER BY slot ASC'
        );
        $remStmt->execute([':group_id' => $groupId, ':area' => $area]);
        $nextSlot = 2;
        foreach ($remStmt->fetchAll() as $rem) {
            if ((int)$rem['slot'] !== $nextSlot) {
                $shift = $dbh->prepare('UPDATE kitchen_area_photo_slots SET slot = :slot WHERE id = :id');
                $shift->execute([':slot' => $nextSlot, ':id' => (int)$rem['id']]);
            }
            $nextSlot++;
        }

        deleteUploadedKitchenImage((string)$target['image_path']);
        if (!empty($target['previous_image_path'])) {
            deleteUploadedKitchenImage((string)$target['previous_image_path']);
        }
        jsonOut(['message' => 'Kitchen photo deleted']);
    } catch (PDOException $e) {
        if (kitchenExtraTableMissing($e)) jsonError('Image not found', 404);
        throw $e;
    }
}

jsonError('Method not allowed', 405);
