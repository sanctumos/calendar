<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/ics.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $cal = calGetCalendar((int)($in['calendar_id'] ?? 0));
    if ($cal === null || !calCanAccessCalendar($user, $cal, 'write')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    $ics = $in['ics'] ?? null;
    if (isset($_FILES['file']) && is_array($_FILES['file'])) {
        $f = $_FILES['file'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            calApiError('validation.invalid', 'File upload failed.', 400);
        }
        if ((int)$f['size'] > CAL_ICS_MAX_BYTES) {
            calApiError('validation.invalid', 'ICS file is too large (max 5 MB).', 413);
        }
        $ics = file_get_contents((string)$f['tmp_name']);
    }
    if (!is_string($ics) || trim($ics) === '') {
        calApiError('validation.invalid', 'Provide ICS text in "ics" or a "file" upload.', 400);
    }
    calApiSuccess(calImportIcsIntoCalendar((int)$cal['id'], $ics, $user));
} catch (Throwable $e) {
    calApiHandleException($e);
}
