<?php
declare(strict_types=1);

$sharedCartConfigPaths = [
    dirname(__DIR__) . '/secret/config.php',
    dirname(__DIR__, 2) . '/secret/config.php',
];

foreach ($sharedCartConfigPaths as $sharedCartConfigPath) {
    if (!is_readable($sharedCartConfigPath)) continue;
    require_once $sharedCartConfigPath;
    return;
}

throw new RuntimeException('SharedCart configuration file is unavailable');
