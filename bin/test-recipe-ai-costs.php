#!/usr/bin/env php
<?php
declare(strict_types=1);
$rates=['test-model'=>['input'=>2.0,'cached_input'=>0.5,'output'=>8.0]];
require_once __DIR__.'/../htdocs/api/recipe_import_helper.php';
require_once __DIR__.'/../htdocs/api/admin_ai_helper.php';
function checkCost(bool $ok,string $label): void { if (!$ok) {fwrite(STDERR,"FAIL $label\n");exit(1);} echo "PASS $label\n"; }
$p=recipeImportCallPrice('test-model',['input_tokens'=>1000,'input_tokens_details'=>['cached_tokens'=>500],'output_tokens'=>100],$rates);
checkCost(abs($p['estimated_cost_usd']-0.00205)<1e-10,'cached input and output priced separately');
$p2=recipeImportCallPrice('test-model',['input_tokens'=>1000000,'output_tokens'=>1000000],$rates);
checkCost($p2['estimated_cost_usd']===10.0,'cost is not capped by reservation');
checkCost(recipeImportCallPrice('unknown',['input_tokens'=>10,'output_tokens'=>1],$rates)['estimated_cost_usd']===null,'unknown rate is not zero');
checkCost(recipeImportCallPrice('test-model',[],$rates)['price_status']==='usage_missing','missing usage is not zero');
checkCost(recipeImportCallPrice('test-model',['input_tokens'=>0,'output_tokens'=>0],$rates)['estimated_cost_usd']===0.0,'reported zero usage is zero');
$summary=adminAiCostSummary([['estimated_cost_usd'=>'0.00205000','price_status'=>'estimated'],['estimated_cost_usd'=>'0.00003000','price_status'=>'legacy_estimate'],['estimated_cost_usd'=>null,'price_status'=>'rate_missing']]);
checkCost($summary['api_calls']===3 && $summary['unpriced_calls']===1 && $summary['legacy_calls']===1 && abs($summary['known_cost_usd']-.00208)<1e-10,'partial and legacy costs distinguished');
checkCost(adminAiCostSummary([])['known_cost_usd']===null,'no records is not a zero charge');
