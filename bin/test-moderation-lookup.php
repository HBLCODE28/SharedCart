#!/usr/bin/env php
<?php
declare(strict_types=1);

$helper = (string)file_get_contents(__DIR__ . '/../htdocs/api/admin_helper.php');
$start = strpos($helper, 'function findBlockedTerm(');
$end = strpos($helper, 'function clientIpAddress(', $start);
$lookup = false === $start || false === $end ? '' : substr($helper, $start, $end - $start);

if ('' === $lookup || str_contains($lookup, 'fetchAll()') || !str_contains($lookup, 'LOCATE(CONCAT') || !str_contains($lookup, 'LIMIT 1')) {
    fwrite(STDERR, "FAILED: blocked-term lookup may load the full term list into PHP memory\n");
    exit(1);
}

fwrite(STDOUT, "moderation lookup checks passed\n");
