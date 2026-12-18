<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/availability.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $target = calAvailabilityTargetUserId($user, $in['user_id'] ?? null, 'write');
    $isNew = empty($in['id']);
    $schedule = calSaveAvailabilitySchedule($target, $in);
    calApiSuccess(['schedule' => calAvailabilityToApi($schedule)], [], $isNew ? 201 : 200);
} catch (Throwable $e) {
    calApiHandleException($e);
}
