#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__.'/../htdocs/api/admin_ai_helper.php';
function check(bool $ok,string $label): void { if (!$ok) {fwrite(STDERR,"FAIL $label\n");exit(1);} echo "PASS $label\n"; }
$e=adminAiEvent(['recipe_import_id'=>'00000000-0000-0000-0000-000000000000','event_name'=>'openai_request_failed','status_code'=>429,'openai_request_id'=>'req_abc123','created_at'=>'2026-12-03 12:00:00','details_json'=>json_encode(['api_error'=>'Your current quota exceeded. sk-SECRET_PRIVATE','api_error_code'=>'insufficient_quota','duration_ms'=>123,'remaining_tokens'=>'20','source_text'=>'PRIVATE_RECIPE','email'=>'person@example.org','message'=>'SECRET_MESSAGE','model'=>'gpt-example','api_error_type'=>'sk-SECRET','url'=>'https://private.example'])]);
check($e['http_status']===429 && $e['openai_request_id']==='req_abc123','HTTP and request ID retained');
check($e['details']['duration_ms']===123 && $e['details']['remaining_tokens']===20,'numeric diagnostics retained');
check($e['details']['api_error_code']==='insufficient_quota' && str_contains($e['hint'],'billing'),'quota hint');
$j=json_encode($e);foreach(['SECRET','PRIVATE_RECIPE','person@example.org','private.example'] as $secret)check(!str_contains($j,$secret),'private value omitted');
check(adminAiFailure('recipe_url_http_403')==='recipe_url_http_403','URL failure retained');
check(adminAiFailure('privateusername')==='unclassified_failure','arbitrary failure removed');
check(adminAiHint(null,'queue_timeout')!==null,'queue timeout hint');
check(adminAiIdentifier('sk-private')===null && adminAiRequestId('person@example.org')===null,'invalid identifier rejected');
check(adminAiEvent(['details_json'=>'broken'])['details']===[],'invalid historical JSON tolerated');
check(adminAiEvent(['event_name'=>'queued','status_code'=>202])['hint']===null,'queue success not flagged');
check(adminAiEvent(['event_name'=>'openai_request_failed','status_code'=>0])['hint']!==null,'network failure hint');
$rejection=adminAiEvent(['event_name'=>'import_rejected','status_code'=>429,'details_json'=>'{"failure_code":"monthly_budget_reached"}']);
check(str_contains($rejection['hint'],'application quota'),'local quota distinguished from provider quota');
