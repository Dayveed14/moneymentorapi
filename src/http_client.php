<?php
declare(strict_types=1);

/** Outgoing HTTP request with curl. Returns [status, body]; throws if the connection fails. */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    // Windows/XAMPP PHP often has no CA bundle configured; point curl at one we can find
    if (!ini_get('curl.cainfo') && ($ca = ca_bundle())) {
        curl_setopt($ch, CURLOPT_CAINFO, $ca);
    }
    $res = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) {
        throw new RuntimeException("Request to " . parse_url($url, PHP_URL_HOST) . " failed: $err");
    }
    return [$status, (string) $res];
}
