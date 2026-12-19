#!/usr/bin/env php
<?php
declare(strict_types=1);

$root = dirname(__DIR__) . '/htdocs/api';
$helper = (string)file_get_contents($root . '/join_request_helper.php');
$groups = (string)file_get_contents($root . '/routes/groups.php');
$invite = (string)file_get_contents($root . '/routes/invite.php');
$profile = (string)file_get_contents($root . '/routes/profile.php');
$admin = (string)file_get_contents($root . '/routes/admin.php');
$diag = (string)file_get_contents($root . '/routes/admin_diagnostics.php');
$email = (string)file_get_contents($root . '/email_helper.php');
$push = (string)file_get_contents($root . '/push_helper.php') . (string)file_get_contents($root . '/push_messages.php');

$checks = [
    '7-day expiry constant' => str_contains($helper, 'const JOIN_REQUEST_EXPIRY_DAYS = 7;'),
    '168-hour expiry constant' => str_contains($helper, 'const JOIN_REQUEST_EXPIRY_HOURS = 168;'),
    'delete expired pending requests' => str_contains($helper, "DELETE FROM group_join_requests WHERE id = :id AND status = 'pending'"),
    'insert expiry notice' => str_contains($helper, 'INSERT INTO group_join_expiry_notices'),
    'send expiry email' => str_contains($helper, 'sendJoinRequestExpiredEmail(') && str_contains($email, 'function sendJoinRequestExpiredEmail('),
    'send expiry push' => str_contains($helper, 'formatJoinRequestExpiredPushPayload(') && str_contains($push, 'function formatJoinRequestExpiredPushPayload('),
    'groups route purges expired requests' => str_contains($groups, 'purgeExpiredGroupJoinRequests($dbh, $id)'),
    'groups route returns expired message' => str_contains($groups, "Join request not found or expired"),
    'invite route purges expired requests' => str_contains($invite, 'purgeExpiredGroupJoinRequests($dbh, $groupId, $uid)'),
    'profile route exposes join-expiry-notices GET/POST' => str_contains($profile, "'join-expiry-notices' === \$sub") && str_contains($profile, 'getUnacknowledgedJoinExpiryNotices(') && str_contains($profile, 'acknowledgeJoinExpiryNotice('),
    'admin overview purges expired requests' => str_contains($admin, 'purgeExpiredGroupJoinRequests($dbh);'),
    'diagnostics uses 7-day constants and healthy status' => str_contains($diag, "'key'=>'join_request_expiry','status'=>'healthy'") && str_contains($diag, 'JOIN_REQUEST_EXPIRY_HOURS'),
];

$failed = [];
foreach ($checks as $label => $ok) {
    if (!$ok) {
        $failed[] = $label;
    }
}

if ($failed) {
    fwrite(STDERR, "FAILED checks:\n - " . implode("\n - ", $failed) . "\n");
    exit(1);
}

fwrite(STDOUT, "PASS: join request 7-day expiry helper, notifications, and route wiring verified\n");
