<?php
// Sanctum Calendar - security headers.

/** @return list<string> */
function calSecurityHeaderList(bool $isApi = false): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: SAMEORIGIN',
        'Referrer-Policy: same-origin',
    ];
    if ($isApi) {
        $headers[] = 'Cache-Control: no-store';
    }
    return $headers;
}

function calSendSecurityHeaders(bool $isApi = false): void
{
    if (headers_sent()) {
        return;
    }
    foreach (calSecurityHeaderList($isApi) as $h) {
        header($h);
    }
}
