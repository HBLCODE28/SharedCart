<?php
declare(strict_types=1);

require_once __DIR__ . '/api/recipe_import_helper.php';
require_once __DIR__ . '/api/recipe_import_fetcher.php';

if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$url = trim((string)($_POST['url'] ?? ''));
$text = trim((string)($_POST['text'] ?? ''));
$title = trim((string)($_POST['title'] ?? ''));
if ('' === $text && '' !== $title) $text = $title;
if (strlen($url) > 2048 || strlen($text) > 200000) {
    http_response_code(422);
    exit('Shared recipe is too large.');
}
if ('' !== $url) {
    try {
        recipeImportNormalizeFetchUrl($url);
    } catch (Throwable $e) {
        http_response_code(422);
        exit('Shared recipe link is invalid.');
    }
}
if ('' === $url && '' === $text) {
    http_response_code(422);
    exit('Share a recipe link or text.');
}

try {
    $dbh = getDb();
    ensureRecipeImportSchema($dbh);
    $id = recipeImportId();
    $statement = $dbh->prepare(
        'INSERT INTO recipe_import_shares (id, source_url, source_text, expires_at)
         VALUES (:id, :url, :text, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
    );
    $statement->execute([':id' => $id, ':url' => '' !== $url ? $url : null, ':text' => '' !== $text ? $text : null]);
    header('Cache-Control: no-store');
    header('Location: /index.html?recipe_share=' . rawurlencode($id), true, 303);
} catch (Throwable $e) {
    error_log('Recipe share staging failed: ' . $e->getMessage());
    http_response_code(503);
    exit('Recipe sharing is temporarily unavailable.');
}
