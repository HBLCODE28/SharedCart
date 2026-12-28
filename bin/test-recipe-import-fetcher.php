#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../htdocs/api/recipe_import_fetcher.php';

function expectRecipeFetcher(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

expectRecipeFetcher(recipeImportIsPublicIp('8.8.8.8'), 'public IPv4 was rejected');
foreach (['127.0.0.1', '10.0.0.1', '100.64.0.1', '169.254.169.254', '192.168.1.1', '198.18.0.1', '203.0.113.2', '::1', 'fe80::1', 'fc00::1', '2001:db8::1'] as $ip) {
    expectRecipeFetcher(!recipeImportIsPublicIp($ip), 'unsafe IP was accepted: ' . $ip);
}
foreach (['https://example.com/recipe', 'http://8.8.8.8/recipe'] as $url) {
    recipeImportNormalizeFetchUrl($url);
}
foreach ([
    'file:///etc/passwd',
    'https://127.0.0.1/',
    'https://[::1]/',
    'https://169.254.169.254/latest/meta-data/',
    'https://example.com:8080/',
    'https://user:pass@example.com/',
    'https://localhost/recipe',
    'ftp://example.com/recipe',
    'https://' . str_repeat('a', 2050) . '.example/',
] as $url) {
    try {
        recipeImportNormalizeFetchUrl($url);
        throw new RuntimeException('unsafe URL was accepted: ' . $url);
    } catch (RuntimeException $e) {
        if (str_starts_with($e->getMessage(), 'unsafe URL was accepted')) throw $e;
    }
}
expectRecipeFetcher('https://example.com/path/next' === recipeImportResolveRedirectUrl('https://example.com/path/page', 'next'), 'relative redirect failed');
expectRecipeFetcher('https://other.example/recipe' === recipeImportResolveRedirectUrl('https://example.com/path/page', '//other.example/recipe'), 'scheme-relative redirect failed');
expectRecipeFetcher('https://example.com/absolute' === recipeImportResolveRedirectUrl('https://example.com/path/page', '/absolute'), 'absolute redirect failed');
expectRecipeFetcher('https://other.example/recipe' === recipeImportResolveRedirectUrl('https://example.com/path/page', 'https://other.example/recipe'), 'external redirect failed');
fwrite(STDOUT, "recipe import fetcher checks passed\n");
