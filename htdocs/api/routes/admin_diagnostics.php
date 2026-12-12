<?php
declare(strict_types=1);

require_once __DIR__ . '/../diagnostics_helper.php';
require_once __DIR__ . '/../join_request_helper.php';

ensureDiagnosticsSchema($dbh);

function diagnosticPage(): array { $page=max(1,(int)($_GET['page']??1)); $per=min(100,max(10,(int)($_GET['per_page']??25))); return [$page,$per,($page-1)*$per]; }
function diagnosticsTableExists(PDO $db, string $table): bool { try { return (bool)$db->query('SHOW TABLES LIKE '.$db->quote($table))->fetchColumn(); } catch (Throwable) { return false; } }
function diagnosticsOverview(PDO $db): array {
    purgeExpiredGroupJoinRequests($db);
    $count = static function(string $sql) use ($db): int { try { return (int)$db->query($sql)->fetchColumn(); } catch(Throwable) { return 0; } };
    $scalar = static function(string $sql) use ($db): mixed { try { return $db->query($sql)->fetchColumn(); } catch(Throwable) { return null; } };
    $manifest=diagnosticsVerifyManifest();
    $jobs=$db->query("SELECT j.job_key,j.job_name,j.expected_interval_seconds,j.status,j.started_at,j.completed_at,j.error_details FROM scheduled_job_executions j JOIN (SELECT job_key,MAX(started_at) latest FROM scheduled_job_executions GROUP BY job_key) latest ON latest.job_key=j.job_key AND latest.latest=j.started_at ORDER BY j.job_key")->fetchAll();
    foreach($jobs as &$job){$latest=strtotime((string)($job['completed_at']?:$job['started_at']).' UTC');$deadline=$latest+(int)$job['expected_interval_seconds']*2; $job['health']=$job['status']==='running'&&time()-strtotime((string)$job['started_at'].' UTC')>(int)$job['expected_interval_seconds']*2?'overdue':($job['status']==='failed'?'failed':(time()>$deadline?'overdue':($job['status']==='running'?'running':'healthy')));}
    $services=[
      ['key'=>'database','status'=>'healthy','last_verification'=>gmdate('c'),'response_ms'=>null],
      ['key'=>'php_api','status'=>'healthy','last_verification'=>gmdate('c'),'response_ms'=>null],
      ['key'=>'openai_api','status'=>defined('OPENAI_API_KEY')&&trim((string)constant('OPENAI_API_KEY'))!==''?'unknown':'not_configured','last_verification'=>null],
      ['key'=>'recipe_import_worker','status'=>'unknown','last_verification'=>$scalar("SELECT MAX(completed_at) FROM scheduled_job_executions WHERE job_key='recipe_import_worker'")],
      ['key'=>'join_request_expiry','status'=>'healthy','last_verification'=>gmdate('c')],
      ['key'=>'shopping_sync','status'=>$count("SELECT COUNT(*) FROM sync_operations WHERE started_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR) AND state IN ('permanently_failed','server_failure')")?'degraded':'unknown','last_verification'=>$scalar('SELECT MAX(updated_at) FROM sync_operations')],
      ['key'=>'email','status'=>defined('SMTP_HOST')?'unknown':'not_configured','last_verification'=>null],
    ];
    return ['generated_at'=>gmdate('c'),'definitions'=>['active_user'=>'A user with an activity_log row, login, or successful synchronization event in the period.','active_group'=>'A non-deleted group with an activity_log row in the last 30 days.'],
      'metrics'=>[
        'users'=>$count('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL'),'new_users_7d'=>$count('SELECT COUNT(*) FROM users WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY)'),'new_users_30d'=>$count('SELECT COUNT(*) FROM users WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)'),
        'active_users_today'=>$count("SELECT COUNT(DISTINCT user_id) FROM activity_log WHERE created_at>=UTC_DATE()"),'active_users_7d'=>$count("SELECT COUNT(DISTINCT user_id) FROM activity_log WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY)"),'active_users_30d'=>$count("SELECT COUNT(DISTINCT user_id) FROM activity_log WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)"),
        'groups'=>$count('SELECT COUNT(*) FROM `groups` WHERE deleted_at IS NULL'),'active_groups'=>$count("SELECT COUNT(DISTINCT group_id) FROM activity_log WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)"),'shopping_items'=>$count('SELECT COUNT(*) FROM grocery_items WHERE deleted_at IS NULL'), 'shopping_lists'=>$count('SELECT COUNT(*) FROM `groups` WHERE deleted_at IS NULL'),
        'pending_join_requests'=>diagnosticsTableExists($db,'group_join_requests')?$count("SELECT COUNT(*) FROM group_join_requests WHERE status='pending'"):null,'join_requests_expiring'=>diagnosticsTableExists($db,'group_join_requests')?$count("SELECT COUNT(*) FROM group_join_requests WHERE status='pending' AND requested_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".JOIN_REQUEST_EXPIRING_SOON_HOURS." HOUR) AND requested_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".JOIN_REQUEST_EXPIRY_HOURS." HOUR)"):null,'join_requests_expired'=>diagnosticsTableExists($db,'group_join_requests')?$count("SELECT COUNT(*) FROM group_join_requests WHERE status='pending' AND requested_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".JOIN_REQUEST_EXPIRY_HOURS." HOUR)"):null,
        'open_incidents'=>$count("SELECT COUNT(*) FROM diagnostic_incidents WHERE status IN ('open','investigating','reopened')"),'critical_incidents'=>$count("SELECT COUNT(*) FROM diagnostic_incidents WHERE status IN ('open','investigating','reopened') AND severity='critical'"),'warnings'=>$count("SELECT COUNT(*) FROM diagnostic_incidents WHERE status IN ('open','investigating','reopened') AND severity='warning'"),
        'failed_sync_operations'=>$count("SELECT COUNT(*) FROM sync_operations WHERE started_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY) AND state='permanently_failed'"), 'sync_success_rate'=>$scalar("SELECT ROUND(100*SUM(state='success')/NULLIF(COUNT(*),0),2) FROM sync_operations WHERE started_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)"),
      ],'services'=>$services,'jobs'=>$jobs,'version'=>$manifest,
      'alerts'=>$db->query("SELECT id,severity,summary,last_seen_at FROM admin_system_alerts WHERE resolved_at IS NULL ORDER BY FIELD(severity,'critical','error','warning','info'),last_seen_at DESC LIMIT 30")->fetchAll(),
      'limitations'=>['PHP cannot read Apache or operating-system logs unless the web-server account is explicitly granted that access; this report only includes application telemetry.','Historical activity predating this upgrade has no request correlation or synchronization receipt.']];
}
function diagnosticsReport(PDO $db): array {
    $scope=(string)($_GET['scope']??'24h'); $hours=['1h'=>1,'24h'=>24,'7d'=>168,'30d'=>720][$scope]??24;
    $request=trim((string)($_GET['request_id']??'')); $incident=(int)($_GET['incident_id']??0); $import=trim((string)($_GET['recipe_import_id']??'')); $sync=trim((string)($_GET['sync_operation_id']??''));
    $where=['e.created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL '.$hours.' HOUR)'];$params=[];
    if($request!==''&&preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$request)){$where[]='e.request_id=:request';$params[':request']=$request;}
    if($incident>0){$where[]='e.incident_id=:incident';$params[':incident']=$incident;}
    if($import!==''&&preg_match('/^[a-f0-9-]{36}$/iD',$import)){$where[]='e.recipe_import_id=:import';$params[':import']=$import;}
    if($sync!==''&&preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$sync)){$where[]='e.sync_operation_id=:sync';$params[':sync']=$sync;}
    $stmt=$db->prepare('SELECT e.* FROM diagnostic_events e WHERE '.implode(' AND ',$where).' ORDER BY e.created_at ASC LIMIT 1000');$stmt->execute($params);$events=$stmt->fetchAll();
    foreach($events as &$event){$event['details_json']=diagnosticsRedact(json_decode((string)$event['details_json'],true)?:[]);}
    $selected=$incident?$db->prepare('SELECT * FROM diagnostic_incidents WHERE id=? LIMIT 1'):null;if($selected){$selected->execute([$incident]);$selected=$selected->fetch()?:null;}
    return ['schema_version'=>SHARED_CART_DIAGNOSTICS_SCHEMA_VERSION,'report_type'=>'sharedcart_codex_diagnostics','generated_at'=>gmdate('c'),'selected_scope'=>['scope'=>$scope,'hours'=>$hours,'incident_id'=>$incident?:null,'request_id'=>$request?:null,'recipe_import_id'=>$import?:null,'sync_operation_id'=>$sync?:null],'application_version'=>diagnosticsReleaseManifest(),'environment'=>['php_version'=>PHP_VERSION,'sapi'=>PHP_SAPI,'database'=>'connected'],'selected_incident'=>$selected,'correlated_events'=>$events,'events_truncated'=>count($events)>=1000,'metrics'=>diagnosticsOverview($db)['metrics'],'known_limitations'=>['No raw recipe/list content, credentials, tokens, cookies, user emails, prompt/response payloads, or server logs are exported.','Only application-instrumented events can be correlated.'],'redaction'=>['server_side'=>true,'fields'=>'allowlisted event fields plus recursive secret redaction']];
}

$action=$adminAction ?: 'overview';
if('GET'===$method && $action==='overview') jsonOut(diagnosticsOverview($dbh));
if('GET'===$method && $action==='incidents') { [$page,$per,$offset]=diagnosticPage();$where=['1=1'];$params=[];foreach(['severity','status','component'] as $filter){$value=trim((string)($_GET[$filter]??''));if($value!==''){$where[]='i.'.$filter.'=:'.$filter;$params[':'.$filter]=$value;}}$id=(int)($_GET['incident_id']??0);if($id){$where[]='i.id=:id';$params[':id']=$id;}$sql=implode(' AND ',$where);$c=$dbh->prepare('SELECT COUNT(*) FROM diagnostic_incidents i WHERE '.$sql);$c->execute($params);$s=$dbh->prepare('SELECT i.* FROM diagnostic_incidents i WHERE '.$sql.' ORDER BY i.last_seen_at DESC LIMIT :l OFFSET :o');foreach($params as $k=>$v)$s->bindValue($k,$v);$s->bindValue(':l',$per,PDO::PARAM_INT);$s->bindValue(':o',$offset,PDO::PARAM_INT);$s->execute();jsonOut(['items'=>$s->fetchAll(),'page'=>$page,'per_page'=>$per,'total'=>(int)$c->fetchColumn()]); }
if('GET'===$method && $action==='report') { adminAudit($dbh,$adminUserId,'diagnostic_report_export','diagnostics'); jsonOut(diagnosticsReport($dbh)); }
if('GET'===$method && $action==='sync') { [$page,$per,$offset]=diagnosticPage();$c=(int)$dbh->query('SELECT COUNT(*) FROM sync_operations')->fetchColumn();$s=$dbh->prepare('SELECT * FROM sync_operations ORDER BY started_at DESC LIMIT :l OFFSET :o');$s->bindValue(':l',$per,PDO::PARAM_INT);$s->bindValue(':o',$offset,PDO::PARAM_INT);$s->execute();jsonOut(['items'=>$s->fetchAll(),'page'=>$page,'per_page'=>$per,'total'=>$c]); }
if('GET'===$method && $action==='versions') jsonOut(diagnosticsVerifyManifest());
if('GET'===$method && $action==='jobs') jsonOut(diagnosticsOverview($dbh)['jobs']);
if('PATCH'===$method && $action==='incident') { $body=json_decode((string)file_get_contents('php://input'),true)?:[];$id=(int)($body['id']??0);$status=(string)($body['status']??'');if(!$id||!in_array($status,['open','investigating','resolved','reopened'],true))jsonError('Invalid incident update',422);$note=diagnosticsSafeText($body['note']??'',1000);$dbh->prepare('UPDATE diagnostic_incidents SET status=?,resolved_at=IF(?="resolved",UTC_TIMESTAMP(),NULL),resolved_by=IF(?="resolved",?,NULL),resolution_note=IF(?="resolved",?,NULL) WHERE id=?')->execute([$status,$status,$adminUserId,$status,$note?:null,$id]);$dbh->prepare('INSERT INTO diagnostic_incident_history (incident_id,admin_user_id,action,note) VALUES (?,?,?,?)')->execute([$id,$adminUserId,$status,$note?:null]);adminAudit($dbh,$adminUserId,'incident_'.$status,'diagnostic_incident',$id);jsonOut(['message'=>'Incident updated']); }
jsonError('Not found',404);
