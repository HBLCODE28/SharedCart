#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../htdocs/api/recipe_import_helper.php';

function recipeImportQaHealthCheck(): array {
    $command = [PHP_BINARY, __DIR__ . '/recipe-import-worker.php', '--health-check'];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) return ['ok' => false, 'message' => 'Unable to start the OpenAI health check'];
    $output = trim((string)stream_get_contents($pipes[1]));
    $error = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return [
        'ok' => 0 === $status,
        'message' => recipeImportSafeDiagnosticText('' !== $output ? $output : $error),
    ];
}

$withOpenAi = in_array('--with-openai', $argv, true);
$report = [
    'generated_at' => gmdate('c'),
    'checks' => [
        'php_version' => PHP_VERSION,
        'curl_extension' => function_exists('curl_init'),
        'dom_extension' => class_exists('DOMDocument'),
        'openai_key_configured' => recipeImportOpenAiKeyConfigured(),
        'recipe_model' => defined('OPENAI_RECIPE_MODEL') ? (string)OPENAI_RECIPE_MODEL : 'gpt-6-luna',
        'storage_directory' => recipeImportStorageDirectory(),
        'storage_writable' => is_dir(recipeImportStorageDirectory()) && is_writable(recipeImportStorageDirectory()),
    ],
];

try {
    $dbh = getDb();
    ensureRecipeImportSchema($dbh);
    $report['budget'] = recipeImportBudgetStatus($dbh);
    $report['state_counts'] = $dbh->query('SELECT state, COUNT(*) AS count FROM recipe_imports GROUP BY state')->fetchAll();
    $report['active_imports'] = $dbh->query(
        "SELECT id, state, source_type, created_at, started_at,
                TIMESTAMPDIFF(SECOND, COALESCE(started_at, created_at), UTC_TIMESTAMP()) AS age_seconds
           FROM recipe_imports
          WHERE state IN ('queued', 'processing', 'needs_input')
          ORDER BY created_at ASC
          LIMIT 20"
    )->fetchAll();
    $report['recent_failures'] = $dbh->query(
        "SELECT id, source_type, failure_code, created_at, failed_at
           FROM recipe_imports
          WHERE state = 'failed'
          ORDER BY failed_at DESC
          LIMIT 20"
    )->fetchAll();
    $report['recent_diagnostics'] = $dbh->query(
        "SELECT recipe_import_id, event_name, status_code, openai_request_id, details_json, created_at
           FROM recipe_import_diagnostics
          ORDER BY id DESC
          LIMIT 40"
    )->fetchAll();
} catch (Throwable $e) {
    $report['database_error'] = recipeImportSafeDiagnosticText($e->getMessage());
}

if ($withOpenAi) $report['openai_health'] = recipeImportQaHealthCheck();

fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
exit(isset($report['database_error']) || ($withOpenAi && empty($report['openai_health']['ok'])) ? 1 : 0);
