<?php
declare(strict_types=1);

/* Central operational diagnostics. This helper is deliberately best-effort: a
 * failed diagnostic write must never interrupt a customer request. */

const SHARED_CART_DIAGNOSTICS_SCHEMA_VERSION = 1;

function diagnosticsRequestId(): string {
    static $id = null;
    if ($id !== null) return $id;
    $candidate = trim((string)($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
    $id = preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $candidate)
        ? $candidate
        : bin2hex(random_bytes(16));
    header('X-Request-ID: ' . $id);
    return $id;
}

function diagnosticsSafeText(mixed $value, int $limit = 800): string {
    $text = trim((string)$value);
    $patterns = [
        '/(?:Bearer|Basic)\s+[A-Za-z0-9._~+\/-]+=*/i',
        '/\bsk-[A-Za-z0-9_-]+\b/i',
        '/\b(?:password|passwd|secret|api[_-]?key|token|cookie|authorization)\s*[=:]\s*[^\s,;]+/i',
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
        '/([?&](?:token|key|signature|authorization|password)=[^&#\s]+)/i',
    ];
    foreach ($patterns as $pattern) $text = preg_replace($pattern, '[redacted]', $text) ?? $text;
    $text = preg_replace('#https?://([^/\s]+)(?:/[^\s?]*)?(?:\?[^\s]*)?#i', 'https://$1/[redacted-url]', $text) ?? $text;
    return function_exists('mb_substr') ? mb_substr($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit);
}

function diagnosticsRedact(mixed $value, int $depth = 0): mixed {
    if ($depth > 8) return '[truncated]';
    if (is_string($value)) return diagnosticsSafeText($value);
    if (is_int($value) || is_float($value) || is_bool($value) || $value === null) return $value;
    if (!is_array($value)) return '[unsupported]';
    $blocked = ['authorization','cookie','set-cookie','session','password','passwd','secret','api_key','openai_api_key','access_token','refresh_token','email','source_text','source_url','result_json','prompt','response','recipe','item_name','name'];
    $out = [];
    foreach ($value as $key => $item) {
        $normalized = strtolower((string)$key);
        $out[$key] = in_array($normalized, $blocked, true) || str_contains($normalized, 'token') || str_contains($normalized, 'secret')
            ? '[redacted]'
            : diagnosticsRedact($item, $depth + 1);
    }
    return $out;
}

function diagnosticsJson(mixed $value, int $limit = 12000): ?string {
    $json = json_encode(diagnosticsRedact($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) return null;
    return strlen($json) > $limit ? substr($json, 0, $limit) . '"[truncated]"' : $json;
}

function ensureDiagnosticsSchema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS diagnostic_incidents (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, fingerprint CHAR(64) NOT NULL,
            severity ENUM('critical','error','warning','info') NOT NULL, category VARCHAR(64) NOT NULL,
            component VARCHAR(64) NOT NULL, summary VARCHAR(255) NOT NULL, status ENUM('open','investigating','resolved','reopened') NOT NULL DEFAULT 'open',
            first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, occurrence_count INT UNSIGNED NOT NULL DEFAULT 1,
            affected_users INT UNSIGNED NOT NULL DEFAULT 0, resolved_at DATETIME NULL, resolved_by INT UNSIGNED NULL, resolution_note VARCHAR(1000) NULL,
            PRIMARY KEY(id), UNIQUE KEY uq_diagnostic_incident_fingerprint(fingerprint), KEY idx_diagnostic_incident_status(status,last_seen_at), KEY idx_diagnostic_incident_filter(severity,component,last_seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS diagnostic_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, incident_id BIGINT UNSIGNED NULL, request_id VARCHAR(64) NULL,
            recipe_import_id CHAR(36) NULL, sync_operation_id VARCHAR(64) NULL, job_execution_id CHAR(36) NULL,
            severity ENUM('critical','error','warning','info') NOT NULL, category VARCHAR(64) NOT NULL, component VARCHAR(64) NOT NULL,
            event_code VARCHAR(80) NULL, http_status SMALLINT UNSIGNED NULL, endpoint VARCHAR(190) NULL, http_method VARCHAR(10) NULL,
            source_file VARCHAR(190) NULL, source_function VARCHAR(190) NULL, source_line INT UNSIGNED NULL,
            user_id INT UNSIGNED NULL, group_id INT UNSIGNED NULL, application_version VARCHAR(80) NULL, frontend_version VARCHAR(80) NULL, service_worker_version VARCHAR(80) NULL,
            message VARCHAR(1000) NOT NULL, details_json TEXT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(id), KEY idx_diagnostic_event_incident(incident_id,created_at), KEY idx_diagnostic_event_request(request_id,created_at), KEY idx_diagnostic_event_recipe(recipe_import_id,created_at), KEY idx_diagnostic_event_sync(sync_operation_id,created_at), KEY idx_diagnostic_event_created(created_at), KEY idx_diagnostic_event_filter(severity,component,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS diagnostic_incident_history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, incident_id BIGINT UNSIGNED NOT NULL, admin_user_id INT UNSIGNED NULL,
            action VARCHAR(32) NOT NULL, note VARCHAR(1000) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(id), KEY idx_diagnostic_incident_history(incident_id,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS sync_operations (
            id VARCHAR(64) NOT NULL, request_id VARCHAR(64) NULL, client_operation_id VARCHAR(64) NULL, group_id INT UNSIGNED NULL, user_id INT UNSIGNED NULL,
            operation_type VARCHAR(32) NOT NULL, state VARCHAR(48) NOT NULL, retry_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            http_status SMALLINT UNSIGNED NULL, duration_ms INT UNSIGNED NULL, committed TINYINT(1) NULL, client_acknowledged TINYINT(1) NULL, verified TINYINT(1) NULL,
            frontend_version VARCHAR(80) NULL, service_worker_version VARCHAR(80) NULL, error_code VARCHAR(80) NULL, details_json TEXT NULL,
            started_at DATETIME NOT NULL, completed_at DATETIME NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY(id), KEY idx_sync_operations_created(started_at), KEY idx_sync_operations_group(group_id,started_at), KEY idx_sync_operations_state(state,started_at), KEY idx_sync_operations_request(request_id,started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS scheduled_job_executions (
            id CHAR(36) NOT NULL, job_key VARCHAR(80) NOT NULL, job_name VARCHAR(120) NOT NULL, expected_interval_seconds INT UNSIGNED NOT NULL,
            status ENUM('running','success','failed') NOT NULL, started_at DATETIME NOT NULL, completed_at DATETIME NULL, duration_ms INT UNSIGNED NULL,
            processed_count INT UNSIGNED NOT NULL DEFAULT 0, success_count INT UNSIGNED NOT NULL DEFAULT 0, failure_count INT UNSIGNED NOT NULL DEFAULT 0, error_details VARCHAR(1000) NULL,
            PRIMARY KEY(id), KEY idx_scheduled_job_status(job_key,started_at), KEY idx_scheduled_job_completed(job_key,completed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS admin_system_alerts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, alert_key VARCHAR(128) NOT NULL, severity ENUM('critical','error','warning','info') NOT NULL,
            summary VARCHAR(255) NOT NULL, details_json TEXT NULL, first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, resolved_at DATETIME NULL,
            PRIMARY KEY(id), UNIQUE KEY uq_admin_system_alert(alert_key), KEY idx_admin_system_alert_open(resolved_at,severity,last_seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS client_version_observations (
            version_key CHAR(64) NOT NULL, frontend_version VARCHAR(80) NULL, service_worker_version VARCHAR(80) NULL,
            first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, observation_count INT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY(version_key), KEY idx_client_version_seen(last_seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('Diagnostics schema setup failed: ' . $e->getMessage()); }
}

function diagnosticsFingerprint(array $event): string {
    $basis = implode('|', [strtolower((string)($event['component'] ?? 'application')), strtolower((string)($event['event_code'] ?? 'unknown')), strtolower((string)($event['category'] ?? 'error')), (string)($event['endpoint'] ?? ''), (string)($event['source_file'] ?? ''), (string)($event['source_line'] ?? '')]);
    return hash('sha256', $basis);
}

function diagnosticsSeverity(string $severity): string { return in_array($severity, ['critical','error','warning','info'], true) ? $severity : 'error'; }

function diagnosticsLog(PDO $db, array $event): ?int {
    try {
        ensureDiagnosticsSchema($db);
        $severity = diagnosticsSeverity((string)($event['severity'] ?? 'error'));
        $event['component'] = preg_replace('/[^a-z0-9_.-]/i', '', (string)($event['component'] ?? 'application')) ?: 'application';
        $event['category'] = preg_replace('/[^a-z0-9_.-]/i', '', (string)($event['category'] ?? 'application_error')) ?: 'application_error';
        $event['event_code'] = preg_replace('/[^a-z0-9_.-]/i', '', (string)($event['event_code'] ?? 'unknown')) ?: 'unknown';
        $message = diagnosticsSafeText($event['message'] ?? $event['event_code'], 1000);
        $fingerprint = diagnosticsFingerprint($event);
        $now = gmdate('Y-m-d H:i:s');
        $incident = $db->prepare("INSERT INTO diagnostic_incidents (fingerprint,severity,category,component,summary,status,first_seen_at,last_seen_at) VALUES (?,?,?,?,?,'open',?,?) ON DUPLICATE KEY UPDATE severity=VALUES(severity),summary=VALUES(summary),last_seen_at=VALUES(last_seen_at),occurrence_count=occurrence_count+1,status=IF(status='resolved','reopened',status),resolved_at=IF(status='resolved',NULL,resolved_at),resolution_note=IF(status='resolved',NULL,resolution_note)");
        $incident->execute([$fingerprint,$severity,$event['category'],$event['component'],substr($message,0,255),$now,$now]);
        $find = $db->prepare('SELECT id FROM diagnostic_incidents WHERE fingerprint = ? LIMIT 1'); $find->execute([$fingerprint]); $incidentId = (int)$find->fetchColumn();
        $stmt = $db->prepare('INSERT INTO diagnostic_events (incident_id,request_id,recipe_import_id,sync_operation_id,job_execution_id,severity,category,component,event_code,http_status,endpoint,http_method,source_file,source_function,source_line,user_id,group_id,application_version,frontend_version,service_worker_version,message,details_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$incidentId, $event['request_id'] ?? diagnosticsRequestId(), $event['recipe_import_id'] ?? null, $event['sync_operation_id'] ?? null, $event['job_execution_id'] ?? null, $severity, $event['category'], $event['component'], $event['event_code'], isset($event['http_status']) ? (int)$event['http_status'] : null, diagnosticsSafeText($event['endpoint'] ?? '',190), strtoupper(substr((string)($event['http_method'] ?? ''),0,10)) ?: null, diagnosticsSafeText($event['source_file'] ?? '',190), diagnosticsSafeText($event['source_function'] ?? '',190), isset($event['source_line']) ? (int)$event['source_line'] : null, isset($event['user_id']) ? (int)$event['user_id'] : null, isset($event['group_id']) ? (int)$event['group_id'] : null, diagnosticsSafeText($event['application_version'] ?? '',80), diagnosticsSafeText($event['frontend_version'] ?? '',80), diagnosticsSafeText($event['service_worker_version'] ?? '',80), $message, diagnosticsJson($event['details'] ?? [])]);
        if (!empty($event['sync_operation_id'])) {
            $details = is_array($event['details'] ?? null) ? $event['details'] : [];
            $state = match ((string)($event['event_code'] ?? '')) { 'item_add_committed','sync_acknowledgment' => 'success', 'duplicate_operation' => 'duplicate_operation', default => (string)($details['state'] ?? 'awaiting_verification') };
            $sync = $db->prepare("INSERT INTO sync_operations (id,request_id,client_operation_id,group_id,user_id,operation_type,state,retry_count,http_status,duration_ms,committed,client_acknowledged,verified,error_code,details_json,started_at,completed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,IF(? IN ('success','duplicate_operation','permanently_failed'),UTC_TIMESTAMP(),NULL)) ON DUPLICATE KEY UPDATE state=VALUES(state),retry_count=GREATEST(retry_count,VALUES(retry_count)),http_status=COALESCE(VALUES(http_status),http_status),duration_ms=COALESCE(VALUES(duration_ms),duration_ms),committed=COALESCE(VALUES(committed),committed),client_acknowledged=COALESCE(VALUES(client_acknowledged),client_acknowledged),verified=COALESCE(VALUES(verified),verified),error_code=COALESCE(VALUES(error_code),error_code),details_json=VALUES(details_json),completed_at=COALESCE(VALUES(completed_at),completed_at)");
            $sync->execute([(string)$event['sync_operation_id'], $event['request_id'] ?? diagnosticsRequestId(), (string)$event['sync_operation_id'], $event['group_id'] ?? null, $event['user_id'] ?? null, diagnosticsSafeText($details['operation_type'] ?? 'unknown',32), $state, max(0,(int)($details['retry_count'] ?? 0)), isset($event['http_status'])?(int)$event['http_status']:($details['http_status']??null), isset($details['duration_ms'])?(int)$details['duration_ms']:null, isset($details['committed'])?(int)(bool)$details['committed']:null, isset($details['client_acknowledged'])?(int)(bool)$details['client_acknowledged']:null, isset($details['verified'])?(int)(bool)$details['verified']:null, diagnosticsSafeText($details['error_code'] ?? '',80)?:null, diagnosticsJson($details), gmdate('Y-m-d H:i:s'), $state]);
        }
        return $incidentId;
    } catch (Throwable $e) { error_log('Diagnostic event logging failed: ' . $e->getMessage()); return null; }
}

function diagnosticsJobStart(PDO $db, string $key, string $name, int $expectedSeconds): string {
    $id = sprintf('%s-%s-%s-%s-%s', substr(bin2hex(random_bytes(16)),0,8),substr(bin2hex(random_bytes(8)),0,4),substr(bin2hex(random_bytes(8)),0,4),substr(bin2hex(random_bytes(8)),0,4),substr(bin2hex(random_bytes(16)),0,12));
    try { ensureDiagnosticsSchema($db); $db->prepare("INSERT INTO scheduled_job_executions (id,job_key,job_name,expected_interval_seconds,status,started_at) VALUES (?,?,?,?, 'running',UTC_TIMESTAMP())")->execute([$id,$key,$name,max(60,$expectedSeconds)]); } catch (Throwable $e) { error_log('Job heartbeat start failed: '.$e->getMessage()); }
    return $id;
}

function diagnosticsJobFinish(PDO $db, string $id, bool $ok, int $processed = 0, int $success = 0, int $failed = 0, string $error = ''): void {
    try { $db->prepare("UPDATE scheduled_job_executions SET status=?,completed_at=UTC_TIMESTAMP(),duration_ms=TIMESTAMPDIFF(MICROSECOND,started_at,UTC_TIMESTAMP()) DIV 1000,processed_count=?,success_count=?,failure_count=?,error_details=? WHERE id=?")->execute([$ok?'success':'failed',max(0,$processed),max(0,$success),max(0,$failed),diagnosticsSafeText($error,1000) ?: null,$id]); } catch (Throwable $e) { error_log('Job heartbeat finish failed: '.$e->getMessage()); }
}

function diagnosticsReleaseManifest(): array {
    $path = dirname(__DIR__) . '/version.json';
    $json = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    return is_array($json) ? $json : ['status' => 'not_configured'];
}

function diagnosticsVerifyManifest(): array {
    $manifest = diagnosticsReleaseManifest();
    if (($manifest['status'] ?? '') === 'not_configured') return ['status'=>'not_configured','files'=>[]];
    $root = dirname(dirname(__DIR__)); $files=[]; $overall='healthy';
    foreach ((array)($manifest['files'] ?? []) as $relative => $expected) {
        if (!preg_match('#^(?!\.\.)(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+$#', (string)$relative)) continue;
        $path = $root . '/' . $relative;
        $actual = is_file($path) ? hash_file('sha256',$path) : null;
        $status = $actual === null ? 'missing' : (hash_equals((string)$expected,$actual) ? 'match' : 'mismatch');
        if ($status !== 'match') $overall='degraded';
        $files[]=['path'=>$relative,'status'=>$status,'expected_sha256'=>$expected,'actual_sha256'=>$actual];
    }
    return ['status'=>$overall,'manifest'=>$manifest,'files'=>$files,'verified_at'=>gmdate('c')];
}
