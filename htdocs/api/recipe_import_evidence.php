<?php
declare(strict_types=1);

function recipeImportCompactEvidence(string $evidence): string {
    $lines = preg_split('/\R/u', html_entity_decode($evidence, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [];
    $unique = [];
    $result = [];
    $bytes = 0;
    foreach ($lines as $line) {
        $line = preg_replace('/\s+/u', ' ', trim($line)) ?: '';
        if ('' === $line) continue;
        $key = mb_strtolower($line, 'UTF-8');
        if (isset($unique[$key])) continue;
        $lineBytes = strlen($line) + 1;
        if ($bytes + $lineBytes > 24000) break;
        $unique[$key] = true;
        $result[] = $line;
        $bytes += $lineBytes;
    }
    return implode("\n", $result);
}

function recipeImportFindRecipeObject(mixed $data): ?array {
    if (!is_array($data)) return null;
    $types = array_map('strtolower', (array)($data['@type'] ?? []));
    if (in_array('recipe', $types, true)) return $data;
    foreach ($data as $value) {
        $recipe = recipeImportFindRecipeObject($value);
        if ($recipe) return $recipe;
    }
    return null;
}

function recipeImportStructuredRecipeEvidence(DOMXPath $xpath): string {
    foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $node) {
        $recipe = recipeImportFindRecipeObject(json_decode($node->textContent, true));
        if (!$recipe) continue;
        $ingredients = array_values(array_filter(array_map('trim', array_map('strval', (array)($recipe['recipeIngredient'] ?? [])))));
        if (!$ingredients) continue;
        $lines = [];
        if (!empty($recipe['name'])) $lines[] = 'Title: ' . trim((string)$recipe['name']);
        if (!empty($recipe['recipeYield'])) $lines[] = 'Yield: ' . trim((string)$recipe['recipeYield']);
        return recipeImportCompactEvidence(implode("\n", array_merge($lines, $ingredients)));
    }

    $ingredients = [];
    foreach ($xpath->query('//*[@itemprop="recipeIngredient"]') ?: [] as $node) {
        $value = trim((string)($node->getAttribute('content') ?: $node->textContent));
        if ('' !== $value) $ingredients[] = $value;
    }
    return $ingredients ? recipeImportCompactEvidence(implode("\n", $ingredients)) : '';
}

function recipeImportRemoveHtmlNoise(DOMXPath $xpath): void {
    foreach ($xpath->query('//script|//style|//noscript|//template|//svg|//canvas|//iframe|//form|//button|//input|//select|//textarea|//nav|//header|//footer|//aside') ?: [] as $node) {
        $node->parentNode?->removeChild($node);
    }
    $noisePattern = '/(?:^|[-_\s])(ad|advert|advertisement|banner|breadcrumb|comment|consent|cookie|footer|header|menu|nav|newsletter|popup|promo|related|recommend|share|sidebar|social|subscribe)(?:$|[-_\s])/i';
    foreach ($xpath->query('//*') ?: [] as $node) {
        $role = strtolower(trim($node->getAttribute('role')));
        $attributes = $node->getAttribute('id') . ' ' . $node->getAttribute('class');
        if ('true' === strtolower($node->getAttribute('aria-hidden')) || $node->hasAttribute('hidden') ||
            in_array($role, ['banner', 'complementary', 'contentinfo', 'navigation'], true) || preg_match($noisePattern, $attributes)) {
            $node->parentNode?->removeChild($node);
        }
    }
}

function recipeImportExtractHtmlEvidence(string $html): string {
    if (!class_exists('DOMDocument')) throw new RuntimeException('recipe_html_parser_unavailable');
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $structured = recipeImportStructuredRecipeEvidence($xpath);
    if ('' !== $structured) return $structured;

    recipeImportRemoveHtmlNoise($xpath);
    $content = $xpath->query('//article | //main | //*[@role="main"]')->item(0) ?: $dom->documentElement;
    return recipeImportCompactEvidence((string)($content?->textContent ?? ''));
}
