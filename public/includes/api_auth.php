<?php
// Sanctum Calendar - standard Sanctum API envelope + request authentication.

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit.php';

/** Thrown instead of exit() when calTestMode() is on. */
class CalApiResponse extends RuntimeException
{
    public function __construct(public int $status, public mixed $body, public array $extraHeaders = [])
    {
        parent::__construct('API response ' . $status);
    }
}

function calJsonResponse($data, int $status = 200, array $headers = []): void
{
    if (calTestMode()) {
        throw new CalApiResponse($status, $data, $headers);
    }
    calEmitJson($data, $status, $headers);
    exit();
}

function calEmitJson($data, int $status, array $headers = []): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    echo json_encode($data);
}

function calApiSuccess(array $payload = [], array $meta = [], int $status = 200): void
{
    $response = array_merge($payload, ['success' => true]);
    $response['data'] = $payload;
    if (!empty($meta)) {
        $response['meta'] = $meta;
    }
    calJsonResponse($response, $status);
}

function calApiError(string $code, string $message, int $status = 400, array $details = [], array $extra = []): void
{
    calJsonResponse(array_merge([
        'success' => false,
        'error' => $message,
        'error_object' => ['code' => $code, 'message' => $message, 'details' => $details],
    ], $extra), $status);
}

/** Decoded JSON object body; [] when empty; null when malformed. */
function calReadJsonBody(): ?array
{
    $raw = $GLOBALS['__cal_raw_body'] ?? file_get_contents('php://input');
    if ($raw === false || trim((string)$raw) === '') {
        return [];
    }
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    // Form-encoded bodies are exposed via $_POST instead.
    return !empty($_POST) ? [] : null;
}

/** JSON body (or form fields when there is no JSON body). Responds 400 on malformed JSON. */
function calRequestInput(): array
{
    $body = calReadJsonBody();
    if ($body === null) {
        calApiError('request.invalid_json', 'Request body must be a JSON object.', 400);
    }
    return $body === [] ? $_POST : $body;
}

function calRequireMethod(string ...$methods): void
{
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($m, $methods, true)) {
        calApiError('request.method_not_allowed', 'Method not allowed.', 405);
    }
}

/** API key from X-API-Key or Authorization: Bearer only. Query-string keys are rejected. */
function calGetApiKeyFromRequest(): ?string
{
    if (isset($_GET['api_key']) || isset($_GET['apikey'])) {
        calApiError('auth.query_key_rejected', 'API keys in the query string are not accepted. Use the X-API-Key or Authorization: Bearer header.', 400);
        return null;
    }
    if (isset($_SERVER['HTTP_X_API_KEY']) && trim((string)$_SERVER['HTTP_X_API_KEY']) !== '') {
        return trim((string)$_SERVER['HTTP_X_API_KEY']);
    }
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Authenticate via API key or session. Session writes require CSRF.
 * Result includes auth_method ('api_key'|'session') and api_key_scopes.
 */
function calRequireApiUser(bool $requireCsrfForSessionWrite = true): array
{
    $key = calGetApiKeyFromRequest();
    if ($key !== null) {
        $user = calAuthenticateApiKey($key);
        if ($user === null) {
            calApiError('auth.invalid_api_key', 'Invalid, expired, or revoked API key.', 401);
        }
        $user['auth_method'] = 'api_key';
        return $user;
    }
    $user = calCurrentSessionUser();
    if ($user === null) {
        calApiError('auth.required', 'Authentication required.', 401);
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requireCsrfForSessionWrite && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        calRequireCsrf();
    }
    $user['auth_method'] = 'session';
    $user['api_key_scopes'] = [];
    return $user;
}

function calRequireAdminUser(array $user): void
{
    if (($user['role'] ?? '') !== 'admin' || ($user['account_type'] ?? '') !== 'human') {
        calApiError('auth.forbidden', 'Administrator access required.', 403);
    }
}

function calRequireHumanUser(array $user): void
{
    if (($user['account_type'] ?? '') !== 'human') {
        calApiError('auth.human_required', 'This action requires a human account.', 403);
    }
}
