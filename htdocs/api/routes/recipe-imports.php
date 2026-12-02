<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../secret/config.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../recipe_import_helper.php';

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
    unset($import['result_json']);
    jsonOut($import);
}

if ('POST' === $method && null === $id) {
    if (!recipeImportOpenAiKeyConfigured()) jsonError('Recipe import is not configured', 503);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) jsonError('JSON request body required', 400);

    $groupId = (int)($body['group_id'] ?? 0);
    $sourceUrl = trim((string)($body['url'] ?? ''));
    $sourceText = trim((string)($body['text'] ?? ''));
    if ($groupId <= 0 || !recipeImportUserCanAdd($dbh, $uid, $groupId)) jsonError('A permitted shopping group is required', 403);
    if ('' === $sourceUrl && '' === $sourceText) jsonError('A recipe URL or text is required', 422);
    if ('' !== $sourceUrl && (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !in_array(parse_url($sourceUrl, PHP_URL_SCHEME), ['http', 'https'], true))) {
        jsonError('Invalid recipe URL', 422);
    }
    if (strlen($sourceText) > 200000) jsonError('Recipe text is too long', 422);

    $dbh->beginTransaction();
    try {
        if (recipeImportDailyCount($dbh, $uid) >= recipeImportDailyQuota()) jsonError('Daily recipe import quota reached', 429);
        if (recipeImportActiveExists($dbh, $uid)) jsonError('Another recipe import is still processing', 409);
        $budget = recipeImportBudgetStatus($dbh);
        if (!$budget['accepting_imports']) jsonError('Monthly recipe import budget reached', 429);

        $importId = recipeImportId();
        $statement = $dbh->prepare(
            'INSERT INTO recipe_imports
                (id, user_id, group_id, source_type, source_url, source_text, reserved_cost_usd)
             VALUES
                (:id, :user_id, :group_id, :source_type, :source_url, :source_text, :reserved_cost_usd)'
        );
        $statement->execute([
            ':id' => $importId,
            ':user_id' => $uid,
            ':group_id' => $groupId,
            ':source_type' => '' !== $sourceUrl ? 'url' : 'text',
            ':source_url' => '' !== $sourceUrl ? $sourceUrl : null,
            ':source_text' => '' !== $sourceText ? $sourceText : null,
            ':reserved_cost_usd' => recipeImportMaximumCostUsd(),
        ]);
        $dbh->commit();
    } catch (Throwable $e) {
        if ($dbh->inTransaction()) $dbh->rollBack();
        throw $e;
    }

    jsonOut([
        'id' => $importId,
        'state' => RECIPE_IMPORT_STATE_QUEUED,
        'reserved_cost_usd' => recipeImportMaximumCostUsd(),
        'budget' => recipeImportBudgetStatus($dbh),
    ], 202);
}

jsonError('Method not allowed', 405);
