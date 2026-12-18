<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/ics.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $cal = calGetCalendar((int)($_GET['calendar_id'] ?? 0));
    if ($cal === null || !calCanAccessCalendar($user, $cal, 'read')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    $opts = ['include_cancelled' => filter_var($_GET['include_cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    foreach (['start_utc', 'end_utc'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') {
            if (!is_string($_GET[$k]) || calNormalizeIsoUtc($_GET[$k]) === null) {
                calApiError('validation.invalid', "$k is not a valid ISO-8601 date/time.", 400);
            }
            $opts[$k] = $_GET[$k];
        }
    }
    $filename = $cal['slug'];
    if (isset($_GET['event_id']) && $_GET['event_id'] !== '') {
        $event = calGetEvent((int)$_GET['event_id'], false);
        if ($event === null || $event['calendar_id'] !== $cal['id']) {
            calApiError('event.not_found', 'Event not found.', 404);
        }
        $opts['event_id'] = $event['id'];
        $filename = 'event-' . $event['id'];
    }
    $ics = calIcsExportCalendar(calGetDb(), $cal, $opts);
    if (($_GET['format'] ?? '') === 'json') {
        calApiSuccess(['ics' => $ics]);
    }
    http_response_code(200);
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9-]+/i', '-', $filename) . '.ics"');
    echo $ics;
} catch (Throwable $e) {
    calApiHandleException($e);
}
