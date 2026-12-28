<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../recipe_import_helper.php';
require_once __DIR__ . '/../recipe_import_evidence.php';
require_once __DIR__ . '/../recipe_import_fetcher.php';

$auth = requireAuth();
$uid = (int)$auth['sub'];
$dbh = getDb();
ensureRecipeImportSchema($dbh);

if ('GET' === $method && null === $id && isset($_GET['report'])) {
    requireAdmin();
    $budget = recipeImportBudgetStatus($dbh);
    $rows = $dbh->query(
        "SELECT r.id AS recipe_import_id, r.state, r.source_type, r.created_at,
                r.reserved_cost_usd, r.estimated_cost_usd, r.input_tokens, r.output_tokens,
                COUNT(u.id) AS api_calls,
                COALESCE(SUM(u.media_seconds), 0) AS transcribed_seconds,
                COALESCE(SUM(u.image_count), 0) AS images_sent
           FROM recipe_imports r
           LEFT JOIN recipe_import_usage u ON u.recipe_import_id = r.id
          GROUP BY r.id, r.state, r.source_type, r.created_at, r.reserved_cost_usd,
                   r.estimated_cost_usd, r.input_tokens, r.output_tokens
          ORDER BY r.created_at DESC"
    )->fetchAll();
    jsonOut([
        'exported_at' => gmdate('c'),
        'currency' => 'USD',
        'budget' => $budget,
        'recipes' => $rows,
        'totals' => [
            'recipe_count' => count($rows),
            'reserved_usd' => array_sum(array_map(static fn(array $row): float => (float)$row['reserved_cost_usd'], $rows)),
            'estimated_usd' => array_sum(array_map(static fn(array $row): float => (float)$row['estimated_cost_usd'], $rows)),
        ],
    ]);
}

if ('GET' === $method && null !== $id) {
    $statement = $dbh->prepare(
        'SELECT id, group_id, state, source_type, result_json, created_at, ready_at, expires_at, failure_code
           FROM recipe_imports
          WHERE id = :id AND user_id = :user_id
          LIMIT 1'
    );
    $statement->execute([':id' => (string)$id, ':user_id' => $uid]);
    $import = $statement->fetch();
    if (!$import) jsonError('Recipe import not found', 404);
    if (!empty($import['expires_at']) && strtotime((string)$import['expires_at'] . ' UTC') <= time()) {
        jsonError('Recipe import expired', 410);
    }
    $import['result'] = $import['result_json'] ? json_decode((string)$import['result_json'], true) : null;
    if (is_array($import['result'])) $import['result'] = recipeImportLocalizeIngredients($import['result']);
    unset($import['result_json']);
    jsonOut($import);
}

if ('POST' === $method && null !== $id && 'translate' === $sub) {
    $body = json_decode(file_get_contents('php://input'), true);
    $language = strtolower(trim((string)($body['language'] ?? '')));
    $requestedNames = array_values(array_unique(array_filter(array_map(static fn($name): string => trim((string)$name), (array)($body['names'] ?? [])))));
    if (!in_array($language, ['en', 'zh', 'hi', 'es', 'fr', 'ar', 'bn', 'pt', 'ru', 'ur'], true) || count($requestedNames) > 30) jsonError('Invalid recipe translation request', 422);
    $statement = $dbh->prepare('SELECT state, result_json FROM recipe_imports WHERE id = :id AND user_id = :user_id LIMIT 1');
    $statement->execute([':id' => (string)$id, ':user_id' => $uid]);
    $import = $statement->fetch();
    if (!$import || RECIPE_IMPORT_STATE_READY !== $import['state']) jsonError('Recipe import is not ready for translation', 409);
    $result = json_decode((string)$import['result_json'], true);
    $allowedNames = array_flip(array_map(static fn(array $ingredient): string => trim((string)($ingredient['name'] ?? '')), (array)($result['ingredients'] ?? [])));
    $requestedNames = array_values(array_filter($requestedNames, static fn(string $name): bool => isset($allowedNames[$name]) && mb_strlen($name, 'UTF-8') <= 200));
    if (!$requestedNames) jsonOut(['translations' => []]);
    $cachedStatement = $dbh->prepare('SELECT source_name, translated_name FROM recipe_import_translations WHERE recipe_import_id = :id AND language = :language');
    $cachedStatement->execute([':id' => (string)$id, ':language' => $language]);
    $translations = [];
    foreach ($cachedStatement->fetchAll() as $row) $translations[(string)$row['source_name']] = (string)$row['translated_name'];
    $missing = array_values(array_filter($requestedNames, static fn(string $name): bool => !isset($translations[$name])));
    if ($missing && recipeImportBudgetStatus($dbh)['remaining_usd'] > 0) {
        $newTranslations = recipeImportTranslateNames($missing, $language, $dbh, (string)$id);
        $save = $dbh->prepare('INSERT INTO recipe_import_translations (recipe_import_id, language, source_name, translated_name) VALUES (:id, :language, :source, :translated) ON DUPLICATE KEY UPDATE translated_name = VALUES(translated_name)');
        foreach ($newTranslations as $source => $translated) {
            $save->execute([':id' => (string)$id, ':language' => $language, ':source' => $source, ':translated' => $translated]);
            $translations[$source] = $translated;
        }
    }
    jsonOut(['translations' => array_intersect_key($translations, array_flip($requestedNames))]);
}

if ('POST' === $method && null !== $id && 'confirm' === $sub) {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body) || !is_array($body['items'] ?? null)) jsonError('Recipe review items are required', 400);
    if (count($body['items']) > 80) jsonError('Too many recipe items', 422);

    $dbh->beginTransaction();
    try {
        $importStatement = $dbh->prepare(
            "SELECT group_id, state, result_json, expires_at
               FROM recipe_imports
              WHERE id = :id AND user_id = :user_id
              FOR UPDATE"
        );
        $importStatement->execute([':id' => (string)$id, ':user_id' => $uid]);
        $import = $importStatement->fetch();
        if (!$import) jsonError('Recipe import not found', 404);
        if (RECIPE_IMPORT_STATE_READY !== $import['state']) jsonError('Recipe import is not ready for confirmation', 409);
        if (!empty($import['expires_at']) && strtotime((string)$import['expires_at'] . ' UTC') <= time()) {
            jsonError('Recipe import expired', 410);
        }
        $groupId = (int)$import['group_id'];
        if (!$groupId || !recipeImportUserCanAdd($dbh, $uid, $groupId)) jsonError('Shopping group access was removed', 403);

        $result = json_decode((string)$import['result_json'], true);
        $ingredients = is_array($result['ingredients'] ?? null) ? $result['ingredients'] : [];
        if (!$ingredients) jsonError('Recipe import has no ingredients to confirm', 409);
        $seenIndexes = [];
        $created = 0;
        $updated = 0;

        foreach ($body['items'] as $item) {
            if (!is_array($item)) jsonError('Invalid recipe review item', 422);
            $index = filter_var($item['source_index'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (false === $index || !array_key_exists($index, $ingredients) || isset($seenIndexes[$index])) {
                jsonError('Invalid recipe ingredient selection', 422);
            }
            $seenIndexes[$index] = true;
            if (!filter_var($item['selected'] ?? false, FILTER_VALIDATE_BOOLEAN)) continue;

            $name = trim((string)($item['name'] ?? ''));
            $quantity = filter_var($item['purchase_quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
            $decision = (string)($item['duplicate_decision'] ?? '');
            if ('' === $name || strlen($name) > 200 || false === $quantity) jsonError('Invalid recipe ingredient', 422);
            if (!in_array($decision, ['', 'keep', 'increase', 'replace'], true)) jsonError('Invalid duplicate decision', 422);

            $existingStatement = $dbh->prepare(
                'SELECT id, quantity
                   FROM grocery_items
                  WHERE group_id = :group_id AND name = :name AND deleted_at IS NULL
                  LIMIT 1
                  FOR UPDATE'
            );
            $existingStatement->execute([':group_id' => $groupId, ':name' => $name]);
            $existing = $existingStatement->fetch();
            if ($existing) {
                if ('' === $decision) jsonError('Choose how to handle each duplicate ingredient', 409);
                if ('keep' === $decision) continue;
                $newQuantity = 'increase' === $decision ? (int)$existing['quantity'] + $quantity : $quantity;
                if ($newQuantity > 999) jsonError('Ingredient quantity is too high', 422);
                $updateStatement = $dbh->prepare('UPDATE grocery_items SET quantity = :quantity WHERE id = :id AND deleted_at IS NULL');
                $updateStatement->execute([':quantity' => $newQuantity, ':id' => (int)$existing['id']]);
                $activity = $dbh->prepare('INSERT INTO activity_log (group_id, user_id, item_id, action, item_name, quantity) VALUES (:group_id, :user_id, :item_id, "added", :name, :quantity)');
                $activity->execute([':group_id' => $groupId, ':user_id' => $uid, ':item_id' => (int)$existing['id'], ':name' => $name, ':quantity' => $quantity]);
                $updated++;
                continue;
            }
            if ('' !== $decision) jsonError('Duplicate decision is only valid for an existing ingredient', 422);
            $createStatement = $dbh->prepare(
                'INSERT INTO grocery_items (group_id, created_by, name, is_staple, is_not_needed, quantity)
                 VALUES (:group_id, :user_id, :name, 0, 0, :quantity)'
            );
            $createStatement->execute([':group_id' => $groupId, ':user_id' => $uid, ':name' => $name, ':quantity' => $quantity]);
            $itemId = (int)$dbh->lastInsertId();
            $activity = $dbh->prepare('INSERT INTO activity_log (group_id, user_id, item_id, action, item_name, quantity) VALUES (:group_id, :user_id, :item_id, "added", :name, :quantity)');
            $activity->execute([':group_id' => $groupId, ':user_id' => $uid, ':item_id' => $itemId, ':name' => $name, ':quantity' => $quantity]);
            $created++;
        }
        $done = $dbh->prepare("UPDATE recipe_imports SET state = 'applied', applied_at = UTC_TIMESTAMP(), result_json = NULL, source_text = NULL, source_url = NULL WHERE id = :id AND state = 'ready'");
        $done->execute([':id' => (string)$id]);
        $dbh->commit();
    } catch (Throwable $e) {
        if ($dbh->inTransaction()) $dbh->rollBack();
        throw $e;
    }
    jsonOut(['state' => 'applied', 'created_items' => $created, 'updated_items' => $updated]);
}

if ('POST' === $method && null === $id && 'upload' === ($_GET['action'] ?? '')) {
    $file = $_FILES['file'] ?? $_FILES['files'] ?? null;
    if (!is_array($file) || UPLOAD_ERR_OK !== (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        jsonError('Image or video file is required', 400);
    }
    $size = (int)($file['size'] ?? 0);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
    $imageMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $videoMimes = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
    if (isset($imageMimes[$mime]) && $size > 0 && $size <= 12 * 1024 * 1024 && false !== @getimagesize((string)$file['tmp_name'])) {
        $sourceType = 'image';
        $extension = $imageMimes[$mime];
    } elseif (isset($videoMimes[$mime]) && $size > 0 && $size <= 80 * 1024 * 1024) {
        $sourceType = 'video';
        $extension = $videoMimes[$mime];
    } else {
        jsonError('Unsupported recipe media file', 422);
    }
    $directory = recipeImportStorageDirectory();
    if (!is_dir($directory) || !is_writable($directory)) {
        jsonError('Recipe storage is unavailable', 503);
    }
    $shareId = recipeImportId();
    $sourcePath = $directory . '/' . $shareId . '.' . $extension;
    if (!move_uploaded_file((string)$file['tmp_name'], $sourcePath)) {
        jsonError('Could not stage recipe upload', 500);
    }
    chmod($sourcePath, 0600);
    $stmt = $dbh->prepare(
        'INSERT INTO recipe_import_shares (id, source_type, source_path, source_mime, expires_at)
         VALUES (:id, :source_type, :source_path, :source_mime, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
    );
    $stmt->execute([
        ':id' => $shareId,
        ':source_type' => $sourceType,
        ':source_path' => $sourcePath,
        ':source_mime' => $mime,
    ]);
    jsonOut(['share_id' => $shareId, 'source_type' => $sourceType], 201);
}

if ('POST' === $method && null === $id) {
    // Record pre-queue failures without user IDs, group IDs, URLs or recipe text.
    $reject = static function (string $reason, string $message, int $status) use ($dbh): void {
        if ($dbh->inTransaction()) $dbh->rollBack();
        recipeImportLogDiagnostic($dbh, null, 'import_rejected', ['failure_code' => $reason, 'status_code' => $status]);
        jsonError($message, $status);
    };
    if (!recipeImportOpenAiKeyConfigured()) $reject('key_not_configured', 'Recipe import is not configured', 503);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) $reject('invalid_json_body', 'JSON request body required', 400);

    $groupId = (int)($body['group_id'] ?? 0);
    $sourceUrl = trim((string)($body['url'] ?? ''));
    $sourceText = trim((string)($body['text'] ?? ''));
    $shareId = trim((string)($body['share_id'] ?? ''));
    if ($groupId <= 0 || !recipeImportUserCanAdd($dbh, $uid, $groupId)) $reject('group_not_permitted', 'A permitted shopping group is required', 403);
    if ('' !== $shareId && !preg_match('/^[a-f0-9-]{36}$/i', $shareId)) $reject('invalid_share', 'Invalid shared recipe', 422);
    if ('' === $shareId) {
        $source = recipeImportResolveTextSource($sourceUrl, $sourceText);
        $sourceUrl = $source['source_url'];
        $sourceText = $source['source_text'];
        $sourceType = $source['source_type'];
    }
    if ('' === $shareId && '' === $sourceUrl && '' === $sourceText) $reject('missing_source', 'A recipe URL or text is required', 422);
    if ('' !== $sourceUrl && (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !in_array(parse_url($sourceUrl, PHP_URL_SCHEME), ['http', 'https'], true))) {
        $reject('invalid_recipe_url', 'Invalid recipe URL', 422);
    }
    if (strlen($sourceText) > 200000) $reject('recipe_text_too_long', 'Recipe text is too long', 422);
    if ('' !== $sourceUrl && '' === $shareId) {
        try {
            recipeImportFetchUrl($sourceUrl);
        } catch (Throwable $e) {
            $code = preg_replace('/:.*/', '', $e->getMessage()) ?: 'recipe_url_fetch_failed';
            $reject('recipe_url_fetch_failed', $code, 422);
        }
    }

    recipeImportReleaseStaleProcessing($dbh);
    $dbh->beginTransaction();
    try {
        if ('' !== $shareId) {
            $share = $dbh->prepare(
                'SELECT source_type, source_url, source_text, source_path
                   FROM recipe_import_shares
                  WHERE id = :id AND claimed_at IS NULL AND expires_at > UTC_TIMESTAMP()
                  FOR UPDATE'
            );
            $share->execute([':id' => strtolower($shareId)]);
            $sharedSource = $share->fetch();
            if (!$sharedSource) $reject('share_expired_or_used', 'Shared recipe expired or was already used', 410);
            $sourceUrl = trim((string)($sharedSource['source_url'] ?? ''));
            $sourceText = trim((string)($sharedSource['source_text'] ?? ''));
            $sourcePath = trim((string)($sharedSource['source_path'] ?? ''));
            $sourceType = (string)($sharedSource['source_type'] ?? '');
            // Also normalize pending shares staged by older app versions.
            if (in_array($sourceType, ['url', 'text'], true)) {
                $source = recipeImportResolveTextSource($sourceUrl, $sourceText);
                $sourceUrl = $source['source_url'];
                $sourceText = $source['source_text'];
                $sourceType = $source['source_type'];
            }
            if (!in_array($sourceType, ['url', 'text', 'image', 'video'], true) ||
                ('image' !== $sourceType && 'video' !== $sourceType && '' === $sourceUrl && '' === $sourceText) ||
                (in_array($sourceType, ['image', 'video'], true) && '' === $sourcePath)) $reject('missing_source', 'Shared recipe has no usable content', 422);
            $claimShare = $dbh->prepare('UPDATE recipe_import_shares SET claimed_at = UTC_TIMESTAMP() WHERE id = :id AND claimed_at IS NULL');
            $claimShare->execute([':id' => strtolower($shareId)]);
        }
        if ('' !== $sourceUrl && (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !in_array(parse_url($sourceUrl, PHP_URL_SCHEME), ['http', 'https'], true))) {
            $reject('invalid_recipe_url', 'Invalid recipe URL', 422);
        }
        if (strlen($sourceText) > 200000) $reject('recipe_text_too_long', 'Recipe text is too long', 422);
        if (recipeImportDailyCount($dbh, $uid) >= recipeImportDailyQuota()) $reject('daily_quota_reached', 'Daily recipe import quota reached', 429);
        if (recipeImportActiveExists($dbh, $uid)) $reject('import_already_active', 'Another recipe import is still processing', 409);
        $budget = recipeImportBudgetStatus($dbh);
        if (!$budget['accepting_imports']) $reject('monthly_budget_reached', 'Monthly recipe import budget reached', 429);

        $importId = recipeImportId();
        $statement = $dbh->prepare(
            'INSERT INTO recipe_imports
                (id, user_id, group_id, source_type, source_url, source_text, source_path, reserved_cost_usd)
             VALUES
                (:id, :user_id, :group_id, :source_type, :source_url, :source_text, :source_path, :reserved_cost_usd)'
        );
        $statement->execute([
            ':id' => $importId,
            ':user_id' => $uid,
            ':group_id' => $groupId,
            ':source_type' => $sourceType ?? ('' !== $sourceUrl ? 'url' : 'text'),
            ':source_url' => '' !== $sourceUrl ? $sourceUrl : null,
            ':source_text' => '' !== $sourceText ? $sourceText : null,
            ':source_path' => $sourcePath ?? null,
            ':reserved_cost_usd' => recipeImportMaximumCostUsd(),
        ]);
        $dbh->commit();
    } catch (Throwable $e) {
        if ($dbh->inTransaction()) $dbh->rollBack();
        throw $e;
    }

    recipeImportLogDiagnostic($dbh, $importId, 'queued', [
        'source_type' => $sourceType ?? ('' !== $sourceUrl ? 'url' : 'text'),
        'status_code' => 202,
    ]);

    // Trigger the lock-guarded background worker immediately so imports finish in seconds
    // instead of waiting for the next cron tick.
    $workerScript = dirname(__DIR__, 3) . '/bin/run-recipe-import-worker.sh';
    if (function_exists('exec') && is_file($workerScript)) {
        @exec('nohup /bin/bash ' . escapeshellarg($workerScript) . ' >/dev/null 2>&1 &');
    }

    jsonOut([
        'id' => $importId,
        'state' => RECIPE_IMPORT_STATE_QUEUED,
        'reserved_cost_usd' => recipeImportMaximumCostUsd(),
        'budget' => recipeImportBudgetStatus($dbh),
    ], 202);
}

jsonError('Method not allowed', 405);
