<?php
declare(strict_types=1);

const RECIPE_IMPORT_FETCH_MAX_REDIRECTS = 4;
const RECIPE_IMPORT_FETCH_MAX_BYTES = 1500000;
const RECIPE_IMPORT_FETCH_CONNECT_TIMEOUT = 10;
const RECIPE_IMPORT_FETCH_TIMEOUT = 25;

function recipeImportIsPublicIp(string $ip): bool {
    if (false === filter_var($ip, FILTER_VALIDATE_IP)) return false;
    $packed = inet_pton($ip);
    if (false === $packed) return false;

    if (4 === strlen($packed)) {
        $number = unpack('N', $packed)[1];
        $inRange = static function (int $start, int $bits) use ($number): bool {
            $mask = 0 === $bits ? 0 : ((0xffffffff << (32 - $bits)) & 0xffffffff);
            return ($number & $mask) === ($start & $mask);
        };
        foreach ([[0x00000000, 8], [0x0a000000, 8], [0x64400000, 10], [0x7f000000, 8],
                  [0xa9fe0000, 16], [0xac100000, 12], [0xc0000000, 24], [0xc0000200, 24],
                  [0xc0a80000, 16], [0xc6120000, 15], [0xc6336400, 24], [0xcb007100, 24],
                  [0xe0000000, 4]] as [$start, $bits]) {
            if ($inRange($start, $bits)) return false;
        }
        return true;
    }

    $lower = strtolower($ip);
    if ('::' === $lower || '::1' === $lower || str_starts_with($lower, 'fe80:') ||
        preg_match('/^(fc|fd)[0-9a-f]{2}:/', $lower) || str_starts_with($lower, 'ff') ||
        str_starts_with($lower, '2001:db8:') || str_starts_with($lower, '2001:10:')) return false;
    if (str_starts_with($lower, '::ffff:')) return recipeImportIsPublicIp(substr($lower, 7));
    return true;
}

function recipeImportNormalizeFetchUrl(string $url): array {
    if (strlen($url) > 2048 || false === filter_var($url, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('invalid_recipe_url');
    }
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    $port = isset($parts['port']) ? (int)$parts['port'] : ('https' === $scheme ? 443 : 80);
    if (!in_array($scheme, ['http', 'https'], true) || '' === $host || isset($parts['user'], $parts['pass']) ||
        !preg_match('/^[a-z0-9.-]+$/', $host) || !in_array($port, [80, 443], true)) {
        throw new RuntimeException('invalid_recipe_url');
    }
    if ('localhost' === $host || str_ends_with($host, '.localhost') ||
        (false !== filter_var($host, FILTER_VALIDATE_IP) && !recipeImportIsPublicIp($host))) {
        throw new RuntimeException('unsafe_recipe_url');
    }
    return [$url, $scheme, rtrim($host, '.'), $port];
}

function recipeImportResolvePublicHost(string $host): array {
    if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
        if (!recipeImportIsPublicIp($host)) throw new RuntimeException('unsafe_recipe_url');
        return [$host];
    }
    $records = dns_get_record($host, DNS_A | DNS_AAAA);
    $addresses = [];
    foreach (is_array($records) ? $records : [] as $record) {
        $address = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ('' === $address || !recipeImportIsPublicIp($address)) throw new RuntimeException('unsafe_recipe_url');
        $addresses[$address] = true;
    }
    if (!$addresses) throw new RuntimeException('recipe_url_dns_failed');
    return array_keys($addresses);
}

function recipeImportResolveRedirectUrl(string $baseUrl, string $location): string {
    $location = trim($location);
    if ('' === $location || strlen($location) > 2048) throw new RuntimeException('invalid_recipe_redirect');
    if (str_starts_with($location, '//')) {
        $scheme = (string)parse_url($baseUrl, PHP_URL_SCHEME);
        return $scheme . ':' . $location;
    }
    $locationScheme = parse_url($location, PHP_URL_SCHEME);
    if (is_string($locationScheme) && '' !== $locationScheme) return $location;
    $base = parse_url($baseUrl);
    if (!is_array($base)) throw new RuntimeException('invalid_recipe_redirect');
    $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    if (str_starts_with($location, '/')) return $origin . $location;
    $path = (string)($base['path'] ?? '/');
    return $origin . substr($path, 0, strrpos($path, '/') + 1) . $location;
}

function recipeImportFetchUrl(string $url): array {
    for ($redirects = 0; ; $redirects++) {
        [$url, $scheme, $host, $port] = recipeImportNormalizeFetchUrl($url);
        $addresses = recipeImportResolvePublicHost($host);
        $headers = [];
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => RECIPE_IMPORT_FETCH_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => RECIPE_IMPORT_FETCH_TIMEOUT,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,text/plain;q=0.8,*/*;q=0.7',
                'Accept-Language: he-IL,he;q=0.9,en-US;q=0.8,en;q=0.7',
                'User-Agent: Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            ],
            CURLOPT_RESOLVE => array_map(static fn(string $ip): string => $host . ':' . $port . ':' . $ip, $addresses),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $length = strlen($line);
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > RECIPE_IMPORT_FETCH_MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $success = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $contentType = strtolower((string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
        $error = curl_error($curl);
        curl_close($curl);
        if (false === $success) throw new RuntimeException('recipe_url_fetch_failed' . ('' === $error ? '' : ': ' . $error));

        if ($status >= 300 && $status < 400 && isset($headers['location'])) {
            if ($redirects >= RECIPE_IMPORT_FETCH_MAX_REDIRECTS) throw new RuntimeException('recipe_url_too_many_redirects');
            $url = recipeImportResolveRedirectUrl($url, $headers['location']);
            continue;
        }
        if ($status < 200 || $status >= 300) throw new RuntimeException('recipe_url_http_' . $status);
        if ('' !== $contentType && !str_starts_with($contentType, 'text/html') && !str_starts_with($contentType, 'text/plain')) {
            throw new RuntimeException('recipe_url_unsupported_content');
        }
        if ('' === trim($body)) throw new RuntimeException('recipe_url_empty');
        return ['url' => $url, 'content_type' => $contentType, 'body' => $body];
    }
}
