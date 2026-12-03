<?php
declare(strict_types=1);

// Keep source selection independent of the database and the network.
function recipeImportSharedTextWithoutUrls(string $text): string {
    return trim((string)preg_replace('~https?://[^\s<>"\']+~iu', '', $text));
}

function recipeImportSharedTextHasRecipeContent(string $text): bool {
    $withoutUrls = recipeImportSharedTextWithoutUrls($text);
    if ('' === $withoutUrls) return false;
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $withoutUrls) ?: [])));
    if (count($lines) >= 2 && preg_match('/^.{12,}$/us', $withoutUrls)) return true;
    if (preg_match('/^.{20,}$/us', $withoutUrls) &&
        preg_match('/(?:^|[^a-z])ingredients?(?:$|[^a-z])|מצרכים|מרכיבים/iu', $withoutUrls)) return true;
    // A single selected ingredient can also be shared with a source link.
    return (bool)preg_match('/^\s*["\'“‘•-]?\s*(?:\d|[¼½¾⅓⅔⅛⅜⅝⅞])[^\r\n]*\p{L}/u', $withoutUrls);
}

/** @return array{source_type:string,source_url:string,source_text:string} */
function recipeImportResolveTextSource(string $url, string $text): array {
    $url = trim($url);
    $text = trim($text);
    if (recipeImportSharedTextHasRecipeContent($text)) {
        // Import only the selection, never expand it to the full linked recipe.
        return ['source_type' => 'text', 'source_url' => '', 'source_text' => recipeImportSharedTextWithoutUrls($text)];
    }
    if ('' === $url && preg_match('~https?://[^\s<>"\']+~iu', $text, $match)) {
        $url = rtrim((string)$match[0], '.,;:!?)\]}');
    }
    return ['source_type' => '' !== $url ? 'url' : 'text', 'source_url' => $url, 'source_text' => $text];
}
