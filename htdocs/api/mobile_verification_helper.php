<?php
declare(strict_types=1);

/** Android-only request verification. Browser Turnstile remains in auth.php. */
function isAndroidClientRequest(array $body): bool {
    $client = strtolower(trim((string)($body['client'] ?? '')));
    $header = strtolower(trim((string)($_SERVER['HTTP_X_CLIENT_PLATFORM'] ?? '')));
    return 'android' === $client || 'android' === $header;
}

function mobileConfigString(string $name): string {
    return defined($name) ? trim((string)constant($name)) : '';
}

function mobileJsonError(string $message, int $status = 403): void {
    error_log('Android verification failed: ' . $message);
    jsonError('Mobile security verification failed', $status);
}

function googleServiceAccessToken(string $serviceAccountJson, string $scope): ?string {
    $credentials = json_decode($serviceAccountJson, true);
    if (!is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key']) || !function_exists('openssl_sign')) return null;

    $now = time();
    $header = base64UrlEncode((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim = base64UrlEncode((string)json_encode([
        'iss' => $credentials['client_email'], 'scope' => $scope,
        'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
    ]));
    $signed = $header . '.' . $claim;
    if (!openssl_sign($signed, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) return null;

    $request = curl_init('https://oauth2.googleapis.com/token');
    if (!$request) return null;
    curl_setopt_array($request, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $signed . '.' . base64UrlEncode($signature),
        ]), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
    ]);
    $raw = curl_exec($request); $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE); curl_close($request);
    $response = is_string($raw) ? json_decode($raw, true) : null;
    return 200 === $status && is_array($response) && is_string($response['access_token'] ?? null) ? $response['access_token'] : null;
}

function verifyPlayIntegrityToken(string $integrityToken, string $requestHash): bool {
    $serviceAccount = mobileConfigString('PLAY_INTEGRITY_SERVICE_ACCOUNT_JSON');
    if ('' === $serviceAccount || '' === $integrityToken || '' === $requestHash || !function_exists('curl_init')) return false;
    $accessToken = googleServiceAccessToken($serviceAccount, 'https://www.googleapis.com/auth/playintegrity');
    if (null === $accessToken) return false;

    $request = curl_init('https://playintegrity.googleapis.com/v1/com.h1la.sharedcart:decodeIntegrityToken');
    if (!$request) return false;
    curl_setopt_array($request, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['integrity_token' => $integrityToken]),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($request); $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE); curl_close($request);
    $response = is_string($raw) ? json_decode($raw, true) : null;
    $payload = is_array($response) ? ($response['tokenPayloadExternal'] ?? null) : null;
    if (200 !== $status || !is_array($payload)) return false;

    $requestDetails = is_array($payload['requestDetails'] ?? null) ? $payload['requestDetails'] : [];
    $appIntegrity = is_array($payload['appIntegrity'] ?? null) ? $payload['appIntegrity'] : [];
    $accountDetails = is_array($payload['accountDetails'] ?? null) ? $payload['accountDetails'] : [];
    $deviceIntegrity = is_array($payload['deviceIntegrity'] ?? null) ? $payload['deviceIntegrity'] : [];
    $timestamp = (int)($requestDetails['timestampMillis'] ?? 0);
    $recognition = (array)($appIntegrity['appRecognitionVerdict'] ?? []);
    $deviceVerdicts = (array)($deviceIntegrity['deviceRecognitionVerdict'] ?? []);
    return 'com.h1la.sharedcart' === ($appIntegrity['packageName'] ?? '')
        && hash_equals($requestHash, (string)($requestDetails['requestHash'] ?? ''))
        && $timestamp >= (int)((microtime(true) - 300) * 1000)
        && in_array('PLAY_RECOGNIZED', $recognition, true)
        && 'LICENSED' === ($accountDetails['appLicensingVerdict'] ?? '')
        && [] !== $deviceVerdicts;
}

function requireAndroidOrTurnstileVerification(PDO $dbh, array $body, string $action): void {
    if (!isAndroidClientRequest($body)) {
        requireTurnstile($body, $action);
        return;
    }
    enforceAuthActionLimit($dbh, 'android_' . $action, clientIpAddress() ?: 'unknown', 10, 60);
    $requestHash = trim((string)($body['request_hash'] ?? ''));
    $integrityToken = trim((string)($body['integrity_token'] ?? ''));
    if ('' !== $integrityToken && verifyPlayIntegrityToken($integrityToken, $requestHash)) return;

    // PHP turns the hyphens in X-SharedCart-Internal-Verification into underscores,
    // but "SharedCart" itself is one header segment (no underscore).
    $provided = trim((string)($_SERVER['HTTP_X_SHAREDCART_INTERNAL_VERIFICATION'] ?? ''));
    $expected = mobileConfigString('SHAREDCART_INTERNAL_VERIFICATION_SECRET');
    $build = trim((string)($_SERVER['HTTP_X_SHARED_CART_BUILD'] ?? ''));
    $allowedBuilds = array_filter(array_map('trim', explode(',', mobileConfigString('SHAREDCART_INTERNAL_ALLOWED_BUILDS'))));
    if ('' !== $expected && '' !== $provided && $allowedBuilds && in_array($build, $allowedBuilds, true) && hash_equals($expected, $provided)) return;
    mobileJsonError('invalid verification for ' . $action);
}
