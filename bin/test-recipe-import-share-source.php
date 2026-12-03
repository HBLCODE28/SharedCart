#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../htdocs/api/recipe_import_source.php';

function expectRecipeShareSource(bool $condition, string $message): void {
    if ($condition) return;
    fwrite(STDERR, "FAILED: {$message}\n");
    exit(1);
}

expectRecipeShareSource(
    recipeImportSharedTextHasRecipeContent("2 tomatoes\n1 onion\n3 eggs"),
    'multi-line ingredients take precedence over a shared URL'
);
expectRecipeShareSource(
    recipeImportSharedTextHasRecipeContent('Ingredients: 2 tomatoes, 1 onion, 3 eggs'),
    'single-line labelled ingredients take precedence over a shared URL'
);
expectRecipeShareSource(
    !recipeImportSharedTextHasRecipeContent('https://example.com/recipe'),
    'a bare shared URL remains a URL source'
);
expectRecipeShareSource(
    !recipeImportSharedTextHasRecipeContent('A recipe title'),
    'a title alone remains a URL source when one is supplied'
);

$selected = <<<'TEXT'
200g golden caster sugar
200g unsalted butter
softened plus extra for the tins
4 large eggs
200g self-raising flour
2 tbsp cocoa powder
1 tsp baking powder
½ tsp vanilla extract
2 tbsp milk
TEXT;
$url = 'https://www.bbcgoodfood.com/recipes/easy-chocolate-cake#:~:text=For%20the%20cake-,200g%20golden%20caster%20sugar,2%20tbsp%20milk,-For%20the%20buttercream';
foreach ([['', $selected], [$url, $selected], ['', $selected . "\n" . $url], [$url, $selected . "\n" . $url]] as [$sharedUrl, $sharedText]) {
    $resolved = recipeImportResolveTextSource($sharedUrl, $sharedText);
    expectRecipeShareSource('text' === $resolved['source_type'], 'BBC selection must use text');
    expectRecipeShareSource('' === $resolved['source_url'], 'BBC selection must not fetch the URL');
    expectRecipeShareSource($selected === $resolved['source_text'], 'all selected lines, notes and fraction must be preserved');
}
foreach ([[$url, 'Easy chocolate cake'], ['', $url], ['', 'Easy chocolate cake' . "\n" . $url]] as [$sharedUrl, $sharedText]) {
    $resolved = recipeImportResolveTextSource($sharedUrl, $sharedText);
    expectRecipeShareSource('url' === $resolved['source_type'] && $url === $resolved['source_url'], 'URL-only or title plus URL must remain a link import');
}
expectRecipeShareSource('text' === recipeImportResolveTextSource($url, '½ tsp vanilla extract')['source_type'], 'single selected ingredient must take priority');
expectRecipeShareSource('text' === recipeImportResolveTextSource($url, "2 ביצים\n200 גרם קמח")['source_type'], 'Hebrew selection must take priority');
foreach (['htdocs/share.php', 'htdocs/api/routes/recipe-imports.php'] as $path) {
    expectRecipeShareSource(str_contains(file_get_contents(__DIR__ . '/../' . $path), 'recipeImportResolveTextSource('), 'both entry points must use the shared source resolver');
}

fwrite(STDOUT, "recipe import share-source checks passed\n");
