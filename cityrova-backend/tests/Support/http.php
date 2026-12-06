<?php

declare(strict_types=1);

// Shared by the HTTP tests: one curl request against the running site.

/** @return array{status:int, json:?array, body:string, headers:array} */
function http(string $method, string $url, ?array $json = null, array $headers = [], ?array $form = null, ?string $cookieJar = null): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json'];
    foreach ($headers as $k => $v) {
        $h[] = $k . ': ' . $v;
    }
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20];
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($json);
    } elseif ($form !== null) {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($form);
    }
    if ($cookieJar) {
        $opts[CURLOPT_COOKIEJAR] = $cookieJar;
        $opts[CURLOPT_COOKIEFILE] = $cookieJar;
    }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr($raw, $size);
    $headersOut = [];
    foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headersOut[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'json' => json_decode($body, true), 'body' => $body, 'headers' => $headersOut];
}
