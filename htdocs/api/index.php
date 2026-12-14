<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

require_once __DIR__ . '/../app_bootstrap.php';
require_once __DIR__ . '/admin_helper.php';
require_once __DIR__ . '/diagnostics_helper.php';
require_once __DIR__ . '/maintenance_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
diagnosticsRequestId();

if ('OPTIONS' === $method) {
    http_response_code(204);
    exit;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$scriptName  = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/api/index.php');
$apiBase     = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

if ('' !== $apiBase && '/' !== $apiBase && str_starts_with($requestPath, $apiBase . '/')) {
    $relativePath = substr($requestPath, strlen($apiBase));
} elseif ($requestPath === $apiBase) {
    $relativePath = '/';
} else {
    $relativePath = preg_replace('#^.*?/api(?:/|$)#', '/', $requestPath, 1) ?? '/';
}

$parts    = array_values(array_filter(explode('/', trim($relativePath, '/')), 'strlen'));
$resource = $parts[0] ?? '';
$id = null;
$sub = '';
$adminSection = '';
$adminId = null;
$adminAction = '';
$serverResponseLogged = false;

if ('auth' === $resource || 'invite' === $resource || 'profile' === $resource) {
    $sub = $parts[1] ?? '';
} elseif ('push' === $resource) {
    $sub = $parts[1] ?? '';
    $id = $parts[2] ?? null;
} elseif ('recipe-imports' === $resource) {
    $id = isset($parts[1]) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', (string)$parts[1])
        ? strtolower((string)$parts[1])
        : null;
    $sub = $parts[2] ?? '';
} elseif ('admin' === $resource) {
    $adminSection = $parts[1] ?? 'overview';
    if (isset($parts[2]) && ctype_digit((string)$parts[2])) {
        $adminId = (int)$parts[2];
        $adminAction = $parts[3] ?? '';
    } else {
        $adminAction = $parts[2] ?? '';
    }
} else {
    $id  = isset($parts[1]) && ctype_digit((string)$parts[1]) ? (int)$parts[1] : null;
    $sub = $parts[2] ?? '';
}

register_shutdown_function(static function () use (&$serverResponseLogged, $relativePath): void {
    $lastError = error_get_last();
    $fatalTypes = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    $isFatal = is_array($lastError) && in_array((int)($lastError['type'] ?? 0), $fatalTypes, true);
    $statusCode = (int)(http_response_code() ?: 200);
    if (!$isFatal && $statusCode < 500) return;
    if ($serverResponseLogged) return;
    if ($isFatal && $statusCode < 500) {
        $statusCode = 500;
        http_response_code($statusCode);
    }

    try {
        $message = 'HTTP ' . $statusCode . ' server response';
        if ($isFatal) {
            $fatalMessage = (string)($lastError['message'] ?? 'Unknown fatal PHP error');
            $fatalMessage = preg_replace('/Bearer\s+[^\s]+/i', 'Bearer [redacted]', $fatalMessage) ?: '';
            $fatalMessage = preg_replace('/sk-[A-Za-z0-9_-]+/', '[redacted]', $fatalMessage) ?: '';
            $fatalFile = basename((string)($lastError['file'] ?? 'unknown'));
            $fatalLine = max(0, (int)($lastError['line'] ?? 0));
            $message .= ': ' . substr($fatalMessage, 0, 350) . ' (' . $fatalFile . ':' . $fatalLine . ')';
        }
        logSystemEvent(getDb(), 'server_response_error', $message, $relativePath);
    } catch (Throwable $ignored) {
    }
});

try {
    if ('maintenance' === $resource && 'GET' === $method) {
        jsonOut(getMaintenanceState());
    }

    $maintenanceState = getMaintenanceState();
    if (!empty($maintenanceState['enabled']) && !in_array($resource, ['admin', 'maintenance', 'auth'], true)) {
        http_response_code(503);
        echo json_encode([
            'error' => $maintenanceState['message'],
            'maintenance' => true,
            'message' => $maintenanceState['message'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $schemaDb = getDb();
    $schemaDb->exec("SET time_zone = '+00:00'");
    ensureItemSharingSchema($schemaDb);
    ensureAdminSchema($schemaDb);

    match ($resource) {
        'auth'          => require __DIR__ . '/routes/auth.php',
        'invite'        => require __DIR__ . '/routes/invite.php',
        'profile'       => require __DIR__ . '/routes/profile.php',
        'groups'        => require __DIR__ . '/routes/groups.php',
        'items'         => require __DIR__ . '/routes/items.php',
        'kitchen'       => require __DIR__ . '/routes/kitchen.php',
        'notifications' => require __DIR__ . '/routes/notifications.php',
        'push'          => require __DIR__ . '/routes/push.php',
        'activity'      => require __DIR__ . '/routes/activity.php',
        'reports'       => require __DIR__ . '/routes/reports.php',
        'recipe-imports' => require __DIR__ . '/routes/recipe-imports.php',
        'diagnostics'   => require __DIR__ . '/routes/diagnostics.php',
        'admin'         => require __DIR__ . '/routes/admin.php',
        default         => jsonError('Not found', 404),
    };
} catch (PDOException $e) {
    $serverResponseLogged = true;
    error_log('Database operation failed: ' . $e->getMessage());
    try { logSystemEvent(getDb(), 'database_error', $e->getMessage(), $relativePath); } catch (Throwable $ignored) {}
    try { diagnosticsLog(getDb(), ['severity'=>'error','category'=>'database','component'=>'api','event_code'=>'database_exception','http_status'=>500,'endpoint'=>$relativePath,'http_method'=>$method,'message'=>$e->getMessage(),'source_file'=>basename($e->getFile()),'source_line'=>$e->getLine()]); } catch (Throwable $ignored) {}
    jsonError('Database operation failed', 500);
} catch (Throwable $e) {
    $serverResponseLogged = true;
    error_log('API failure: ' . $e->getMessage());
    try { logSystemEvent(getDb(), 'api_error', $e->getMessage(), $relativePath); } catch (Throwable $ignored) {}
    try { diagnosticsLog(getDb(), ['severity'=>'error','category'=>'php','component'=>'api','event_code'=>'unhandled_exception','http_status'=>500,'endpoint'=>$relativePath,'http_method'=>$method,'message'=>$e->getMessage(),'source_file'=>basename($e->getFile()),'source_line'=>$e->getLine()]); } catch (Throwable $ignored) {}
    jsonError('Server operation failed', 500);
}
