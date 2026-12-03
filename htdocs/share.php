<?php
declare(strict_types=1);

require_once __DIR__ . '/api/recipe_import_helper.php';
require_once __DIR__ . '/api/recipe_import_fetcher.php';

function recipeShareErrorRedirect(string $code): never {
    $code = preg_replace('/:.*/', '', $code) ?: 'recipe_url_fetch_failed';
    header('Cache-Control: no-store');
    header('Location: /index.html?recipe_share_error=' . rawurlencode($code), true, 303);
    exit;
}

if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$url = trim((string)($_POST['url'] ?? ''));
$text = trim((string)($_POST['text'] ?? ''));
$title = trim((string)($_POST['title'] ?? ''));
$file = $_FILES['files'] ?? null;
if ('' === $text && '' !== $title) $text = $title;
if ('' !== $url && recipeImportSharedTextHasRecipeContent($text)) {
    // Share sheets commonly include both a blocked source URL and selected ingredient text.
    // Prefer the selected text so the import can still proceed when the site rejects fetching.
    $url = '';
}
if ('' === $url && !recipeImportSharedTextHasRecipeContent($text) && preg_match('~https?://[^\s<>"\']+~iu', $text, $match)) {
    $url = rtrim((string)$match[0], '.,;:!?)\]}');
}
if (strlen($url) > 2048 || strlen($text) > 200000) {
    http_response_code(422);
    exit('Shared recipe is too large.');
}
if ('' !== $url) {
    try {
        recipeImportNormalizeFetchUrl($url);
    } catch (Throwable $e) {
        recipeShareErrorRedirect($e->getMessage());
    }
}
if ('' === $url && '' === $text && !is_array($file)) {
    http_response_code(422);
    exit('Share a recipe link or text.');
}

try {
    $dbh = getDb();
    ensureRecipeImportSchema($dbh);
    $id = recipeImportId();
    $sourceType = '' !== $url ? 'url' : 'text';
    $sourcePath = null;
    $sourceMime = null;
    if (is_array($file) && UPLOAD_ERR_NO_FILE !== (int)($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
        if (UPLOAD_ERR_OK !== (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw new RuntimeException('invalid_shared_upload');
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
            throw new RuntimeException('unsupported_shared_upload');
        }
        $directory = recipeImportStorageDirectory();
        if (!is_dir($directory) || !is_writable($directory)) throw new RuntimeException('recipe_storage_unavailable');
        $sourcePath = $directory . '/' . $id . '.' . $extension;
        if (!move_uploaded_file((string)$file['tmp_name'], $sourcePath)) throw new RuntimeException('recipe_upload_staging_failed');
        chmod($sourcePath, 0600);
        $sourceMime = $mime;
    }
    if ('url' === $sourceType) recipeImportFetchUrl($url);
    $statement = $dbh->prepare(
        'INSERT INTO recipe_import_shares (id, source_type, source_url, source_text, source_path, source_mime, expires_at)
         VALUES (:id, :source_type, :url, :text, :source_path, :source_mime, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
    );
    $statement->execute([':id' => $id, ':source_type' => $sourceType, ':url' => '' !== $url ? $url : null, ':text' => '' !== $text ? $text : null, ':source_path' => $sourcePath, ':source_mime' => $sourceMime]);
    header('Cache-Control: no-store');
    header('Location: /index.html?recipe_share=' . rawurlencode($id), true, 303);
} catch (Throwable $e) {
    if (isset($sourcePath) && is_string($sourcePath) && is_file($sourcePath)) @unlink($sourcePath);
    error_log('Recipe share staging failed: ' . $e->getMessage());
    if (str_starts_with($e->getMessage(), 'recipe_') || str_starts_with($e->getMessage(), 'unsafe_recipe_') || str_starts_with($e->getMessage(), 'invalid_recipe_')) {
        recipeShareErrorRedirect($e->getMessage());
    }
    http_response_code(503);
    exit('Recipe sharing is temporarily unavailable.');
}
