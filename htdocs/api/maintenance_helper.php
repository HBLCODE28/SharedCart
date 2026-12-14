<?php
declare(strict_types=1);

const DEFAULT_MAINTENANCE_MESSAGE = 'האתר נמצא כרגע בשיפוצים ותחזוקה. לא ניתן להשתמש באתר כרגע, נחזור לפעילות בהקדם.';

function maintenanceStatePath(): string
{
    $candidates = [
        dirname(__DIR__, 2) . '/secret',
        dirname(__DIR__) . '/uploads',
        rtrim(sys_get_temp_dir(), '/\\'),
    ];
    foreach ($candidates as $dir) {
        if ($dir !== '' && @is_dir($dir) && @is_writable($dir)) {
            $name = str_ends_with($dir, 'secret') ? 'maintenance.json' : '.sharedcart_maintenance.json';
            return $dir . '/' . $name;
        }
    }
    return rtrim(sys_get_temp_dir(), '/\\') . '/sharedcart_maintenance.json';
}

function getMaintenanceState(): array
{
    $path = maintenanceStatePath();
    $default = [
        'enabled' => false,
        'message' => DEFAULT_MAINTENANCE_MESSAGE,
        'updated_at' => '',
    ];
    if (!is_file($path) || !is_readable($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || '' === trim($raw)) {
        return $default;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $default;
    }
    $msg = trim((string)($decoded['message'] ?? ''));
    return [
        'enabled' => !empty($decoded['enabled']),
        'message' => '' !== $msg ? $msg : DEFAULT_MAINTENANCE_MESSAGE,
        'updated_at' => (string)($decoded['updated_at'] ?? ''),
    ];
}

function setMaintenanceState(bool $enabled, string $message = ''): array
{
    $cleanMessage = trim($message);
    if ('' === $cleanMessage) {
        $cleanMessage = DEFAULT_MAINTENANCE_MESSAGE;
    }
    $state = [
        'enabled' => $enabled,
        'message' => function_exists('mb_substr') ? mb_substr($cleanMessage, 0, 500) : substr($cleanMessage, 0, 500),
        'updated_at' => gmdate('c'),
    ];
    $path = maintenanceStatePath();
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (false === $json || false === @file_put_contents($path, $json, LOCK_EX)) {
        throw new RuntimeException('Failed to save maintenance state');
    }
    return $state;
}
