#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../htdocs/api/recipe_import_helper.php';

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

fwrite(STDOUT, "recipe import share-source checks passed\n");
