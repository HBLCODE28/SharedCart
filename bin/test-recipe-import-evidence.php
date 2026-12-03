#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../htdocs/api/recipe_import_evidence.php';

function expectRecipeEvidence(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$worker = (string)file_get_contents(__DIR__ . '/recipe-import-worker.php');
expectRecipeEvidence(!str_contains($worker, 'estimated_cost_usd = :cost, reserved_cost_usd = :cost'), 'worker reuses a PDO named placeholder');
expectRecipeEvidence(str_contains($worker, "recipeImportLogDiagnostic(\$dbh, (string)\$job['id'], 'push_failed'"), 'push failure can fail a completed recipe import');
expectRecipeEvidence(!str_contains($worker, "'is_staple' => ['type' => 'boolean']"), 'worker asks the model to classify staple products');
expectRecipeEvidence('שמן זית' === recipeImportHebrewIngredientName('olive oil'), 'known ingredient was not translated');
expectRecipeEvidence(true === recipeImportLocalizeIngredients(['ingredients' => [['name' => 'unmapped ingredient', 'needs_review' => false]]])['ingredients'][0]['needs_review'], 'unmapped English ingredient was not flagged for review');

$legacyResult = recipeImportLocalizeIngredients(['ingredients' => [['name' => 'salt', 'purchase_quantity' => 1, 'needs_review' => false, 'is_staple' => true]]]);
expectRecipeEvidence(!array_key_exists('is_staple', $legacyResult['ingredients'][0]), 'legacy staple flag survived result normalization');
$route = (string)file_get_contents(__DIR__ . '/../htdocs/api/routes/recipe-imports.php');
expectRecipeEvidence(str_contains($route, 'VALUES (:group_id, :user_id, :name, 0, 0, :quantity)'), 'new grocery items must always be regular items');

if (!class_exists('DOMDocument')) {
    fwrite(STDOUT, "recipe import evidence checks skipped: PHP DOM extension is unavailable\n");
    exit(0);
}

$jsonLd = '<html><head><style>.ad { display:none }</style><script>alert("noise")</script><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Recipe","name":"Chicken curry","recipeYield":"4 servings","recipeIngredient":["2 chicken breasts","1 onion"]}]}</script></head><body><nav>Navigation</nav><article>Unrelated visible page text</article></body></html>';
$evidence = recipeImportExtractHtmlEvidence($jsonLd);
expectRecipeEvidence(str_contains($evidence, '2 chicken breasts'), 'JSON-LD ingredient was lost');
expectRecipeEvidence(!str_contains($evidence, 'Unrelated visible page text'), 'JSON-LD did not take priority');
expectRecipeEvidence(!str_contains($evidence, 'alert'), 'script content was included');

$fallback = '<html><body><header>Site heading</header><nav>Recipes menu</nav><aside class="related-content">Related recipes</aside><div class="cookie-banner">Cookie settings</div><main><h1>Tomato soup</h1><p>2 tomatoes</p><p>1 onion</p></main><footer>Newsletter</footer><script>tracking()</script><style>.x{color:red}</style></body></html>';
$evidence = recipeImportExtractHtmlEvidence($fallback);
expectRecipeEvidence(str_contains($evidence, '2 tomatoes'), 'fallback recipe text was lost');
expectRecipeEvidence(!str_contains($evidence, 'Cookie settings'), 'cookie content was included');
expectRecipeEvidence(!str_contains($evidence, 'Related recipes'), 'related content was included');
expectRecipeEvidence(!str_contains($evidence, 'tracking'), 'fallback script content was included');

$microdata = '<html><body><span itemprop="recipeIngredient">3 eggs</span><meta itemprop="recipeIngredient" content="1 tbsp oil"></body></html>';
$evidence = recipeImportExtractHtmlEvidence($microdata);
expectRecipeEvidence(str_contains($evidence, '3 eggs') && str_contains($evidence, '1 tbsp oil'), 'microdata ingredients were lost');

fwrite(STDOUT, "recipe import evidence checks passed\n");
