#!/usr/bin/env php
<?php
declare(strict_types=1);

$route = (string)file_get_contents(__DIR__ . '/../htdocs/api/routes/groups.php');
if (!str_contains($route, 'function groupNameMaximumLength(): int') || str_contains($route, 'MAX_GROUP_NAME_LEN) jsonError')) {
    fwrite(STDERR, "FAILED: group creation still requires a configuration-only name limit\n");
    exit(1);
}

fwrite(STDOUT, "group route checks passed\n");
