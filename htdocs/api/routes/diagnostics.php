<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app_bootstrap.php';
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../diagnostics_helper.php';

if ($method !== 'POST') jsonError('Method not allowed', 405);
$body=json_decode((string)file_get_contents('php://input'),true);
if(!is_array($body)||strlen((string)json_encode($body))>12000) jsonError('Invalid diagnostic payload',422);
$type=preg_replace('/[^a-z0-9_.-]/i','',(string)($body['type']??''));
if(!in_array($type,['frontend_exception','promise_rejection','sync_acknowledgment','sync_retry','client_version','android_crash'],true)) jsonError('Unsupported diagnostic event',422);
$userId = null;
if ($type === 'android_crash') {
    $token = trim((string)($_COOKIE[AUTH_COOKIE_NAME] ?? ''));
    if ('' === $token && !empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(.+)$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
        $token = trim($m[1]);
    }
    if ('' !== $token) {
        $payload = jwtDecode($token);
        if (is_array($payload) && !empty($payload['sub'])) $userId = (int)$payload['sub'];
    }
} else {
    $auth = requireAuth();
    $userId = (int)$auth['sub'];
}
$db=getDb(); ensureDiagnosticsSchema($db);
$frontend=diagnosticsSafeText($body['frontend_version']??'',80);$worker=diagnosticsSafeText($body['service_worker_version']??'',80);
if($type==='client_version'){
  $key=hash('sha256',$frontend.'|'.$worker);$db->prepare('INSERT INTO client_version_observations (version_key,frontend_version,service_worker_version,first_seen_at,last_seen_at) VALUES (?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE observation_count=observation_count+1,last_seen_at=UTC_TIMESTAMP()')->execute([$key,$frontend?:null,$worker?:null]);
  jsonOut(['ok'=>true,'request_id'=>diagnosticsRequestId()]);
}
$syncId=trim((string)($body['sync_operation_id']??''));
if($syncId!==''&&!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$syncId))$syncId='';
$severity = $type === 'android_crash' ? 'error' : ($type === 'frontend_exception' ? 'warning' : 'info');
$category = $type === 'android_crash' ? 'android' : 'frontend';
$component = $type === 'android_crash' ? 'android_app' : (($type === 'sync_acknowledgment' || $type === 'sync_retry') ? 'synchronization' : 'frontend');
diagnosticsLog($db,['severity'=>$severity,'category'=>$category,'component'=>$component,'event_code'=>$type,'request_id'=>diagnosticsRequestId(),'sync_operation_id'=>$syncId?:null,'user_id'=>$userId,'group_id'=>isset($body['group_id'])?(int)$body['group_id']:null,'frontend_version'=>$frontend,'service_worker_version'=>$worker,'message'=>diagnosticsSafeText($body['message']??$type, 3500),'details'=>['http_status'=>isset($body['http_status'])?(int)$body['http_status']:null,'operation_type'=>diagnosticsSafeText($body['operation_type']??'',32),'state'=>diagnosticsSafeText($body['state']??'',48),'stacktrace'=>diagnosticsSafeText($body['stacktrace']??'',3000)]]);
jsonOut(['ok'=>true,'request_id'=>diagnosticsRequestId()]);
