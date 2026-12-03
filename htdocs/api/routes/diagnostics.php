<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../diagnostics_helper.php';

if ($method !== 'POST') jsonError('Method not allowed', 405);
$auth=requireAuth(); $db=getDb(); ensureDiagnosticsSchema($db);
$body=json_decode((string)file_get_contents('php://input'),true);
if(!is_array($body)||strlen((string)json_encode($body))>12000) jsonError('Invalid diagnostic payload',422);
$type=preg_replace('/[^a-z0-9_.-]/i','',(string)($body['type']??''));
if(!in_array($type,['frontend_exception','promise_rejection','sync_acknowledgment','sync_retry','client_version'],true)) jsonError('Unsupported diagnostic event',422);
$frontend=diagnosticsSafeText($body['frontend_version']??'',80);$worker=diagnosticsSafeText($body['service_worker_version']??'',80);
if($type==='client_version'){
  $key=hash('sha256',$frontend.'|'.$worker);$db->prepare('INSERT INTO client_version_observations (version_key,frontend_version,service_worker_version,first_seen_at,last_seen_at) VALUES (?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE observation_count=observation_count+1,last_seen_at=UTC_TIMESTAMP()')->execute([$key,$frontend?:null,$worker?:null]);
  jsonOut(['ok'=>true,'request_id'=>diagnosticsRequestId()]);
}
$syncId=trim((string)($body['sync_operation_id']??''));
if($syncId!==''&&!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$syncId))$syncId='';
diagnosticsLog($db,['severity'=>$type==='frontend_exception'?'warning':'info','category'=>'frontend','component'=>$type==='sync_acknowledgment'||$type==='sync_retry'?'synchronization':'frontend','event_code'=>$type,'request_id'=>diagnosticsRequestId(),'sync_operation_id'=>$syncId?:null,'user_id'=>(int)$auth['sub'],'group_id'=>isset($body['group_id'])?(int)$body['group_id']:null,'frontend_version'=>$frontend,'service_worker_version'=>$worker,'message'=>diagnosticsSafeText($body['message']??$type),'details'=>['http_status'=>isset($body['http_status'])?(int)$body['http_status']:null,'operation_type'=>diagnosticsSafeText($body['operation_type']??'',32),'state'=>diagnosticsSafeText($body['state']??'',48)]]);
jsonOut(['ok'=>true,'request_id'=>diagnosticsRequestId()]);
