<?php
declare(strict_types=1);

require_once __DIR__ . '/../app_bootstrap.php';
require_once __DIR__ . '/recipe_import_source.php';
require_once __DIR__ . '/diagnostics_helper.php';

const RECIPE_IMPORT_STATE_QUEUED = 'queued';
const RECIPE_IMPORT_STATE_READY = 'ready';
const RECIPE_IMPORT_STATE_FAILED = 'failed';

function recipeImportMonthlyBudgetUsd(): float {
    return defined('RECIPE_IMPORT_MONTHLY_BUDGET_USD')
        ? max(0.0, (float)constant('RECIPE_IMPORT_MONTHLY_BUDGET_USD'))
        : 15.0;
}

function recipeImportMaximumCostUsd(): float {
    return defined('RECIPE_IMPORT_MAX_COST_USD')
        ? max(0.001, (float)constant('RECIPE_IMPORT_MAX_COST_USD'))
        : 0.03;
}

function recipeImportDailyQuota(): int {
    return defined('RECIPE_IMPORT_DAILY_QUOTA')
        ? max(1, (int)constant('RECIPE_IMPORT_DAILY_QUOTA'))
        : 4;
}

function recipeImportProcessingTimeoutMinutes(): int {
    return defined('RECIPE_IMPORT_PROCESSING_TIMEOUT_MINUTES')
        ? min(60, max(3, (int)constant('RECIPE_IMPORT_PROCESSING_TIMEOUT_MINUTES')))
        : 10;
}

function recipeImportOpenAiKeyConfigured(): bool {
    return defined('OPENAI_API_KEY') && '' !== trim((string)constant('OPENAI_API_KEY'));
}

function recipeImportStorageDirectory(): string {
    return defined('RECIPE_IMPORT_STORAGE_DIR')
        ? rtrim((string)constant('RECIPE_IMPORT_STORAGE_DIR'), '/')
        : '/var/www/sharedcart-private/recipe-imports';
}

// Rates are USD per million tokens, supplied by the site administrator.
// Without a model-specific rate, report unknown rather than invent a price.
function recipeImportCallPrice(string $model, array $usage, ?array $overrideRates = null): array {
    $input = isset($usage['input_tokens']) && is_numeric($usage['input_tokens']) ? max(0, (int)$usage['input_tokens']) : null;
    $output = isset($usage['output_tokens']) && is_numeric($usage['output_tokens']) ? max(0, (int)$usage['output_tokens']) : null;
    $cached = $input === null ? null : min($input, max(0, (int)($usage['input_tokens_details']['cached_tokens'] ?? 0)));
    $rates = $overrideRates ?? (defined('RECIPE_IMPORT_MODEL_RATES_USD') ? constant('RECIPE_IMPORT_MODEL_RATES_USD') : []);
    $rate = is_array($rates) ? ($rates[$model] ?? null) : null;
    $valid = static fn($v): bool => is_numeric($v) && is_finite((float)$v) && (float)$v >= 0;
    $priced = is_array($rate) && $valid($rate['input'] ?? null) && $valid($rate['output'] ?? null) && (!$cached || $valid($rate['cached_input'] ?? null));
    $cost = $priced && $input !== null && $output !== null ? round((($input - $cached) * (float)$rate['input'] + $cached * (float)($rate['cached_input'] ?? 0) + $output * (float)$rate['output']) / 1000000, 8) : null;
    return ['input_tokens'=>$input,'cached_input_tokens'=>$cached,'output_tokens'=>$output,'estimated_cost_usd'=>$cost,'input_rate'=>$priced?(float)$rate['input']:null,'cached_input_rate'=>$priced&&$valid($rate['cached_input']??null)?(float)$rate['cached_input']:null,'output_rate'=>$priced?(float)$rate['output']:null,'price_status'=>$input===null||$output===null?'usage_missing':($cost===null?'rate_missing':'estimated')];
}

function recipeImportRecordCall(PDO $db, string $id, string $operation, string $model, array $usage, int $http, string $requestId, ?int $durationMs = null): array {
    $price = recipeImportCallPrice($model, $usage);
    $requestId = preg_match('/^req_[A-Za-z0-9_-]{1,120}$/D', $requestId) ? $requestId : null;
    $db->prepare('INSERT INTO recipe_import_ai_calls (recipe_import_id,operation,model,input_tokens,cached_input_tokens,output_tokens,estimated_cost_usd,input_rate,cached_input_rate,output_rate,price_status,http_status,openai_request_id,internal_request_id,duration_ms) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$operation,$model,$price['input_tokens'],$price['cached_input_tokens'],$price['output_tokens'],$price['estimated_cost_usd'],$price['input_rate'],$price['cached_input_rate'],$price['output_rate'],$price['price_status'],$http,$requestId,diagnosticsRequestId(),$durationMs]);
    diagnosticsLog($db, ['severity'=>$http >= 400 ? 'error' : 'info','category'=>'openai','component'=>'recipe_import','event_code'=>$http >= 400 ? 'openai_request_failed' : 'openai_request_completed','http_status'=>$http,'recipe_import_id'=>$id,'message'=>$http >= 400 ? 'OpenAI recipe operation failed' : 'OpenAI recipe operation completed','details'=>['operation'=>$operation,'model'=>$model,'price_status'=>$price['price_status'],'estimated_cost_usd'=>$price['estimated_cost_usd'],'duration_ms'=>$durationMs,'openai_request_id'=>$requestId]]);
    return $price;
}

function ensureRecipeImportSchema(PDO $dbh): void {
    static $ready = false;
    if ($ready) return;

    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_imports (
        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        group_id INT UNSIGNED NULL,
        state ENUM('queued','processing','needs_input','ready','failed','cancelled','applied','expired') NOT NULL DEFAULT 'queued',
        source_type ENUM('url','text','image','video') NOT NULL,
        source_url VARCHAR(2048) NULL,
        source_text MEDIUMTEXT NULL,
        source_path VARCHAR(512) NULL,
        result_json MEDIUMTEXT NULL,
        reserved_cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0,
        estimated_cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0,
        input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        started_at DATETIME NULL,
        ready_at DATETIME NULL,
        expires_at DATETIME NULL,
        applied_at DATETIME NULL,
        failed_at DATETIME NULL,
        failure_code VARCHAR(64) NULL,
        PRIMARY KEY (id),
        KEY idx_recipe_import_user_created (user_id, created_at),
        KEY idx_recipe_import_user_state (user_id, state),
        KEY idx_recipe_import_state_created (state, created_at),
        KEY idx_recipe_import_cost_created (created_at, estimated_cost_usd)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_usage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        recipe_import_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        operation ENUM('extraction','transcription','vision') NOT NULL,
        model VARCHAR(100) NOT NULL,
        input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        media_seconds DECIMAL(8,2) NOT NULL DEFAULT 0,
        image_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        estimated_cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_recipe_usage_import (recipe_import_id, created_at),
        KEY idx_recipe_usage_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_ai_calls (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        recipe_import_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        operation VARCHAR(32) NOT NULL, model VARCHAR(100) NOT NULL,
        input_tokens INT UNSIGNED NULL, cached_input_tokens INT UNSIGNED NULL, output_tokens INT UNSIGNED NULL,
        estimated_cost_usd DECIMAL(16,8) NULL,
        input_rate DECIMAL(16,8) NULL, cached_input_rate DECIMAL(16,8) NULL, output_rate DECIMAL(16,8) NULL,
        price_status VARCHAR(32) NOT NULL, http_status SMALLINT UNSIGNED NULL, openai_request_id VARCHAR(128) NULL, internal_request_id VARCHAR(64) NULL, duration_ms INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ai_calls_import (recipe_import_id,created_at), KEY idx_ai_calls_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach ([
        'internal_request_id' => 'VARCHAR(64) NULL',
        'duration_ms' => 'INT UNSIGNED NULL',
    ] as $column => $definition) {
        try { $columns = $dbh->query('SHOW COLUMNS FROM recipe_import_ai_calls')->fetchAll(PDO::FETCH_COLUMN); if (!in_array($column, $columns, true)) $dbh->exec('ALTER TABLE recipe_import_ai_calls ADD COLUMN '.$column.' '.$definition); } catch (Throwable $ignored) {}
    }

    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_shares (
        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_type ENUM('url','text','image','video') NOT NULL DEFAULT 'text',
        source_url VARCHAR(2048) NULL,
        source_text MEDIUMTEXT NULL,
        source_path VARCHAR(512) NULL,
        source_mime VARCHAR(100) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        claimed_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_recipe_import_share_expiry (expires_at, claimed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_diagnostics (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        recipe_import_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
        event_name VARCHAR(64) NOT NULL,
        status_code SMALLINT UNSIGNED NULL,
        openai_request_id VARCHAR(128) NULL,
        details_json TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_recipe_import_diagnostic_import (recipe_import_id, created_at),
        KEY idx_recipe_import_diagnostic_event (event_name, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_translations (
        recipe_import_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        language CHAR(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_name VARCHAR(200) NOT NULL,
        translated_name VARCHAR(200) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (recipe_import_id, language, source_name),
        KEY idx_recipe_import_translation_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $dbh->exec("CREATE TABLE IF NOT EXISTS recipe_import_result_cache (
        evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        result_json TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_used_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (evidence_hash),
        KEY idx_recipe_import_result_cache_used (last_used_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $shareColumns = $dbh->query('SHOW COLUMNS FROM recipe_import_shares')->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'source_type' => "ALTER TABLE recipe_import_shares ADD COLUMN source_type ENUM('url','text','image','video') NOT NULL DEFAULT 'text' AFTER id",
        'source_path' => 'ALTER TABLE recipe_import_shares ADD COLUMN source_path VARCHAR(512) NULL AFTER source_text',
        'source_mime' => 'ALTER TABLE recipe_import_shares ADD COLUMN source_mime VARCHAR(100) NULL AFTER source_path',
    ] as $column => $statement) {
        if (!in_array($column, $shareColumns, true)) $dbh->exec($statement);
    }

    $ready = true;
}

function recipeImportCachedResult(PDO $dbh, string $evidence): ?array {
    $hash = hash('sha256', $evidence);
    $statement = $dbh->prepare('SELECT result_json FROM recipe_import_result_cache WHERE evidence_hash = :hash LIMIT 1');
    $statement->execute([':hash' => $hash]);
    $cached = $statement->fetchColumn();
    $result = is_string($cached) ? json_decode($cached, true) : null;
    if (!is_array($result) || !is_array($result['ingredients'] ?? null)) return null;
    $dbh->prepare('UPDATE recipe_import_result_cache SET last_used_at = UTC_TIMESTAMP() WHERE evidence_hash = :hash')->execute([':hash' => $hash]);
    return $result;
}

function recipeImportCacheResult(PDO $dbh, string $evidence, array $result): void {
    $encoded = json_encode($result, JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded) || strlen($encoded) > 50000) return;
    $statement = $dbh->prepare(
        'INSERT INTO recipe_import_result_cache (evidence_hash, result_json, last_used_at)
         VALUES (:hash, :result, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE result_json = VALUES(result_json), last_used_at = UTC_TIMESTAMP()'
    );
    $statement->execute([':hash' => hash('sha256', $evidence), ':result' => $encoded]);
}

function recipeImportPruneResultCache(PDO $dbh): void {
    $dbh->query('DELETE FROM recipe_import_result_cache WHERE last_used_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY)');
    $count = (int)$dbh->query('SELECT COUNT(*) FROM recipe_import_result_cache')->fetchColumn();
    if ($count <= 1000) return;
    $delete = $dbh->prepare('DELETE FROM recipe_import_result_cache ORDER BY last_used_at ASC LIMIT :excess');
    $delete->bindValue(':excess', $count - 1000, PDO::PARAM_INT);
    $delete->execute();
}

function recipeImportSafeDiagnosticText(string $value): string {
    $value = preg_replace('/Bearer\\s+[^\\s]+/i', 'Bearer [redacted]', $value) ?: '';
    $value = preg_replace('/sk-[A-Za-z0-9_-]+/', '[redacted]', $value) ?: '';
    return mb_substr(trim($value), 0, 400, 'UTF-8');
}

function recipeImportLogDiagnostic(PDO $dbh, ?string $importId, string $eventName, array $details = []): void {
    try {
        $safeDetails = [];
        foreach ($details as $key => $value) {
            if (is_string($value)) $safeDetails[$key] = recipeImportSafeDiagnosticText($value);
            elseif (is_int($value) || is_float($value) || is_bool($value) || null === $value) $safeDetails[$key] = $value;
        }
        $statement = $dbh->prepare(
            'INSERT INTO recipe_import_diagnostics (recipe_import_id, event_name, status_code, openai_request_id, details_json)
             VALUES (:import_id, :event_name, :status_code, :request_id, :details_json)'
        );
        $statement->execute([
            ':import_id' => $importId,
            ':event_name' => substr($eventName, 0, 64),
            ':status_code' => isset($safeDetails['status_code']) ? (int)$safeDetails['status_code'] : null,
            ':request_id' => isset($safeDetails['openai_request_id']) ? substr((string)$safeDetails['openai_request_id'], 0, 128) : null,
            ':details_json' => json_encode($safeDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Throwable $e) {
        error_log('Recipe import diagnostic logging failed: ' . $e->getMessage());
    }
}

function recipeImportTranslateNames(array $names, string $language, PDO $dbh, string $importId): array {
    $names = array_values(array_unique(array_filter(array_map(static fn($name): string => trim((string)$name), $names))));
    if (!$names || !recipeImportOpenAiKeyConfigured() || !function_exists('curl_init')) return [];
    $languageNames = ['en' => 'English', 'zh' => 'Simplified Chinese', 'hi' => 'Hindi', 'es' => 'Spanish', 'fr' => 'French', 'ar' => 'Arabic', 'bn' => 'Bengali', 'pt' => 'Portuguese', 'ru' => 'Russian', 'ur' => 'Urdu'];
    if (!isset($languageNames[$language])) return [];
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['translations'], 'properties' => ['translations' => ['type' => 'array', 'maxItems' => count($names), 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['source', 'translated'], 'properties' => ['source' => ['type' => 'string'], 'translated' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]]]]];
    $payload = [
        'model' => defined('OPENAI_RECIPE_MODEL') ? (string)OPENAI_RECIPE_MODEL : 'gpt-6-luna',
        'instructions' => 'Translate only the supplied grocery product names into ' . $languageNames[$language] . '. Return concise shopping-list names. Do not add, remove, explain, or infer products.',
        'input' => implode("\n", $names),
        'text' => ['format' => ['type' => 'json_schema', 'name' => 'ingredient_translations', 'strict' => true, 'schema' => $schema]],
        'max_output_tokens' => 600,
    ];
    recipeImportLogDiagnostic($dbh, $importId, 'translation_started', ['language' => $language, 'name_count' => count($names), 'model' => $payload['model']]);
    $headers = [];
    $startedAt = microtime(true);
    $curl = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($curl, [CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
        if (str_contains($line, ':')) { [$name, $value] = explode(':', $line, 2); $headers[strtolower(trim($name))] = trim($value); }
        return strlen($line);
    }, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_API_KEY]]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($curl);
    curl_close($curl);
    $body = is_string($response) ? json_decode($response, true) : null;
    $diagnostic = ['model' => $payload['model'], 'language' => $language, 'status_code' => $status, 'curl_errno' => $errno, 'openai_request_id' => (string)($headers['x-request-id'] ?? ''), 'duration_ms' => (int)round((microtime(true)-$startedAt)*1000), 'remaining_requests' => (string)($headers['x-ratelimit-remaining-requests'] ?? ''), 'remaining_tokens' => (string)($headers['x-ratelimit-remaining-tokens'] ?? ''), 'input_tokens' => (int)($body['usage']['input_tokens'] ?? 0), 'output_tokens' => (int)($body['usage']['output_tokens'] ?? 0), 'api_error_code' => (string)($body['error']['code'] ?? ''), 'api_error_type' => (string)($body['error']['type'] ?? '')];
    $price = recipeImportRecordCall($dbh, $importId, 'translation', (string)($body['model'] ?? $payload['model']), (array)($body['usage'] ?? []), $status, (string)($headers['x-request-id'] ?? ''), (int)$diagnostic['duration_ms']);
    $diagnostic += $price;
    $output = trim((string)($body['output_text'] ?? ''));
    if ('' === $output) foreach ((array)($body['output'] ?? []) as $message) foreach ((array)($message['content'] ?? []) as $content) if ('output_text' === ($content['type'] ?? '')) $output .= (string)($content['text'] ?? '');
    $result = json_decode($output, true);
    if ($status < 200 || $status >= 300 || !is_array($result['translations'] ?? null)) {
        recipeImportLogDiagnostic($dbh, $importId, 'translation_failed', $diagnostic);
        return [];
    }
    $allowed = array_flip($names);
    $translations = [];
    foreach ($result['translations'] as $translation) {
        $source = trim((string)($translation['source'] ?? ''));
        $translated = trim((string)($translation['translated'] ?? ''));
        if (isset($allowed[$source]) && '' !== $translated && mb_strlen($translated, 'UTF-8') <= 200) $translations[$source] = $translated;
    }
    recipeImportLogDiagnostic($dbh, $importId, 'translation_completed', $diagnostic + ['name_count' => count($translations)]);
    return $translations;
}

function recipeImportMonthlySpend(PDO $dbh): float {
    $statement = $dbh->query(
        "SELECT COALESCE(SUM(reserved_cost_usd), 0)
           FROM recipe_imports
          WHERE created_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01 00:00:00')
            AND state NOT IN ('cancelled', 'expired')"
    );
    return (float)$statement->fetchColumn();
}

function recipeImportBudgetStatus(PDO $dbh): array {
    $budget = recipeImportMonthlyBudgetUsd();
    $spent = recipeImportMonthlySpend($dbh);
    return [
        'monthly_budget_usd' => $budget,
        'reserved_usd' => round($spent, 4),
        'remaining_usd' => round(max(0, $budget - $spent), 4),
        'per_import_max_usd' => recipeImportMaximumCostUsd(),
        'accepting_imports' => $budget >= $spent + recipeImportMaximumCostUsd(),
    ];
}

function recipeImportUserCanAdd(PDO $dbh, int $userId, int $groupId): bool {
    $statement = $dbh->prepare(
        'SELECT 1
           FROM `groups` g
           LEFT JOIN group_members gm
             ON gm.group_id = g.id AND gm.user_id = :user_id
          WHERE g.id = :group_id
            AND g.deleted_at IS NULL
            AND (gm.user_id IS NOT NULL OR g.created_by = :creator_id)
          LIMIT 1'
    );
    $statement->execute([':group_id' => $groupId, ':user_id' => $userId, ':creator_id' => $userId]);
    return (bool)$statement->fetchColumn();
}

function recipeImportId(): string {
    $bytes = random_bytes(16);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function recipeImportDailyCount(PDO $dbh, int $userId): int {
    $statement = $dbh->prepare(
        'SELECT COUNT(*) FROM recipe_imports
          WHERE user_id = :user_id
            AND created_at >= UTC_DATE()
            AND created_at < DATE_ADD(UTC_DATE(), INTERVAL 1 DAY)'
    );
    $statement->execute([':user_id' => $userId]);
    return (int)$statement->fetchColumn();
}

function recipeImportActiveExists(PDO $dbh, int $userId): bool {
    $statement = $dbh->prepare(
        "SELECT 1 FROM recipe_imports
          WHERE user_id = :user_id
            AND state IN ('queued', 'processing', 'needs_input')
          LIMIT 1"
    );
    $statement->execute([':user_id' => $userId]);
    return (bool)$statement->fetchColumn();
}

function recipeImportReleaseStaleProcessing(PDO $dbh): int {
    $minutes = recipeImportProcessingTimeoutMinutes();
    $statement = $dbh->prepare(
        "UPDATE recipe_imports
            SET state = 'failed',
                failure_code = CASE WHEN state = 'queued' THEN 'queue_timeout' ELSE 'processing_timeout' END,
                failed_at = UTC_TIMESTAMP(),
                expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), reserved_cost_usd = 0
          WHERE (state = 'processing'
                 AND started_at IS NOT NULL
                 AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . $minutes . " MINUTE))
             OR (state = 'queued'
                 AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . $minutes . ' MINUTE))'
    );
    $statement->execute();
    return $statement->rowCount();
}
