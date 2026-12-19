#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/htdocs/api/push_messages.php';

function expectPush(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$languages = ['he', 'en', 'ar', 'es', 'fr', 'pt', 'ru', 'zh', 'hi', 'bn', 'ur'];
$formatters = [
    fn($lang) => formatItemTakenPushPayload($lang, 'Test Actor', 'Test Item', 12, 34),
    fn($lang) => formatRecipeReadyPushPayload($lang, 'test-import'),
    fn($lang) => formatJoinRequestExpiredPushPayload($lang, 'Test Group', 56),
];
foreach ($formatters as $format) {
    $english = $format('en');
    $bodies = [];
    foreach ($languages as $language) {
        $payload = $format($language);
        expectPush($payload['body'] !== '' && $payload['title'] !== '', 'Missing copy: ' . $language);
        expectPush($payload['tag'] === $english['tag'] && $payload['url'] === $english['url'], 'Locale changed navigation');
        expectPush('en' === $language || $payload['body'] !== $english['body'], 'English fallback: ' . $language);
        expectPush($format(strtoupper($language) . '_XX') === $payload, 'Region normalization: ' . $language);
        $bodies[] = $payload['body'];
    }
    expectPush(count(array_unique($bodies)) === 11, 'All supported languages need distinct copy');
    expectPush($format('iw-IL') === $format('he'), 'Hebrew legacy alias');
    expectPush($format('unknown') === $english, 'Unknown language must fall back to English');
}
expectPush(str_contains(formatItemTakenPushPayload('he', 'Test Actor', 'Test Item', 12, 34)['body'], 'Test Item'), 'Keep user item text');
expectPush(formatRecipeReadyPushPayload('he', 'a b')['url'] === '/index.html?recipe_import=a%20b', 'Encode recipe URL');
fwrite(STDOUT, "PASS: item, recipe and join-expiry push messages in all 11 languages, locale aliases and navigation\n");
