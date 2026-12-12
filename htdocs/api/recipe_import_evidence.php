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

/**
 * Deterministic manual pre-filter for raw recipe text before AI verification.
 * Extracts the ingredients section (if present) or filters out cooking steps,
 * stories, URLs, and hashtags so the AI mainly verifies and normalizes items.
 */
function recipeImportManualPreFilter(string $rawText): string {
    $compact = recipeImportCompactEvidence($rawText);
    if ('' === $compact) return '';

    $lines = preg_split('/\R/u', $compact) ?: [];
    $ingredientHeaderRe = '/^(?:מצרכים|מרכיבים|חומרים|רכיבים|למתכון|ingredients?|what you(?:\'ll| will)? need)\s*:?$/iu';
    $stopHeaderRe = '/^(?:אופן ההכנה|הוראות הכנה|הכנה|שלבי הכנה|הוראות|הערות|instructions?|directions?|method|preparation|steps?|notes?|how to make)\s*:?$/iu';
    $unitOrQtyRe = '/(?:^|\s)(?:\d+(?:[.,\/]\d+)?|[¼½¾⅓⅔⅛]|כוס(?:ות)?|כף|כפות|כפית|כפיות|גרם|גר\'|ק"ג|קילו|מ"ל|ליטר|חבילת?|שקית|פחית|יח\'|יחידות|קורט|שיני|שן|בצל|cups?|tbsp|tsp|tablespoons?|teaspoons?|grams?|kg|ml|liters?|oz|lbs?|pounds?|cloves?|cans?|packs?|pinch)(?:\s|$)/iu';
    $bulletRe = '/^(?:[-•*▪▫●◦✓✔]|\d+[.)])\s+/u';

    $inSection = false;
    $sectionLines = [];
    $candidateLines = [];

    foreach ($lines as $line) {
        $clean = preg_replace('/https?:\/\/\S+|#\S+/u', '', $line) ?? $line;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?: '';
        if ('' === $clean) continue;

        if (preg_match($ingredientHeaderRe, $clean)) {
            $inSection = true;
            continue;
        }
        if (preg_match($stopHeaderRe, $clean)) {
            if ($inSection) break;
            continue;
        }

        $len = mb_strlen($clean, 'UTF-8');
        if ($inSection) {
            if ($len <= 140) $sectionLines[] = $clean;
            continue;
        }

        if ($len > 110) continue;
        if (preg_match($bulletRe, $clean) || preg_match($unitOrQtyRe, $clean) || $len <= 45) {
            $candidateLines[] = $clean;
        }
    }

    $chosen = count($sectionLines) >= 2 ? $sectionLines : $candidateLines;
    if (count($chosen) >= 2) {
        return "Pre-filtered ingredients (verify and normalize):\n" . implode("\n", array_slice($chosen, 0, 80));
    }
    return $compact;
}

function recipeImportHebrewIngredientName(string $name): string {
    $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?: ''), 'UTF-8');
    $translations = [
        'avocado' => 'אבוקדו', 'black pepper' => 'פלפל שחור', 'bread crumbs' => 'פירורי לחם',
        'broccoli' => 'ברוקולי', 'brown sugar' => 'סוכר חום', 'butter' => 'חמאה',
        'canola oil' => 'שמן קנולה', 'carrot' => 'גזר', 'carrots' => 'גזרים', 'cheddar' => 'צ׳דר',
        'cheese' => 'גבינה', 'chickpeas' => 'גרגרי חומוס', 'chicken breast' => 'חזה עוף',
        'chicken breasts' => 'חזה עוף', 'chicken stock' => 'ציר עוף', 'chicken thighs' => 'ירכי עוף',
        'cream' => 'שמנת', 'cucumber' => 'מלפפון', 'cucumbers' => 'מלפפונים', 'cumin' => 'כמון',
        'curry powder' => 'אבקת קארי', 'eggs' => 'ביצים', 'flour' => 'קמח', 'garlic' => 'שום',
        'ginger' => 'ג׳ינג׳ר', 'ground beef' => 'בשר בקר טחון', 'honey' => 'דבש', 'lemon' => 'לימון',
        'lentils' => 'עדשים', 'lime' => 'ליים', 'milk' => 'חלב', 'mozzarella' => 'מוצרלה',
        'mushrooms' => 'פטריות', 'oats' => 'שיבולת שועל', 'olive oil' => 'שמן זית', 'onion' => 'בצל',
        'onions' => 'בצלים', 'paprika' => 'פפריקה', 'parmesan' => 'פרמזן', 'pasta' => 'פסטה',
        'peas' => 'אפונה', 'potato' => 'תפוח אדמה', 'potatoes' => 'תפוחי אדמה', 'rice' => 'אורז',
        'salmon' => 'סלמון', 'salt' => 'מלח', 'soy sauce' => 'רוטב סויה', 'spinach' => 'תרד',
        'sugar' => 'סוכר', 'tomato' => 'עגבנייה', 'tomatoes' => 'עגבניות', 'tomato paste' => 'רסק עגבניות',
        'tuna' => 'טונה', 'turmeric' => 'כורכום', 'vegetable oil' => 'שמן צמחי',
    ];
    return $translations[$normalized] ?? $name;
}

function recipeImportLocalizeIngredients(array $result): array {
    foreach ((array)($result['ingredients'] ?? []) as $index => $ingredient) {
        if (!is_array($ingredient)) continue;
        // Older cached and ready imports may contain this retired model field.
        unset($result['ingredients'][$index]['is_staple']);
        $originalName = trim((string)($ingredient['name'] ?? ''));
        $translatedName = recipeImportHebrewIngredientName($originalName);
        $result['ingredients'][$index]['name'] = $translatedName;
        if ($translatedName === $originalName && preg_match('/[A-Za-z]/', $originalName)) {
            $result['ingredients'][$index]['needs_review'] = true;
        }
    }
    return $result;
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
