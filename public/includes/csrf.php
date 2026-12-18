<?php
// Sanctum Calendar - session CSRF protection.

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';

/** Current session CSRF token (created on first use). */
function calCsrfToken(): string
{
    calStartSession();
    if (!isset($_SESSION['cal_csrf']) || !is_string($_SESSION['cal_csrf']) || $_SESSION['cal_csrf'] === '') {
        $_SESSION['cal_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['cal_csrf'];
}

function calResetCsrfToken(): string
{
    calStartSession();
    unset($_SESSION['cal_csrf']);
    return calCsrfToken();
}

function calVerifyCsrfToken(?string $token): bool
{
    if ($token === null || $token === '') {
        return false;
    }
    return hash_equals(calCsrfToken(), $token);
}

/** Checks X-CSRF-Token header or POST csrf_token; responds 403 auth.csrf_invalid on failure. */
function calRequireCsrf(): void
{
    $token = null;
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $token = trim($_SERVER['HTTP_X_CSRF_TOKEN']);
    } elseif (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $token = $_POST['csrf_token'];
    }
    if (!calVerifyCsrfToken($token)) {
        calApiError('auth.csrf_invalid', 'Missing or invalid CSRF token.', 403);
    }
}
