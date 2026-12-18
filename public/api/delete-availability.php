<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/availability.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $existing = $id > 0 ? calGetAvailabilitySchedule($id) : null;
    if ($existing === null) {
        calApiError('availability.not_found', 'Availability schedule not found.', 404);
    }
    $target = calAvailabilityTargetUserId($user, $existing['owner_user_id'], 'write');
    if (!calDeleteAvailabilitySchedule($id, $target)) {
        calApiError('availability.not_found', 'Availability schedule not found.', 404);
    }
    calApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
