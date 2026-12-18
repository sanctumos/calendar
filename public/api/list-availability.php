<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/availability.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $target = calAvailabilityTargetUserId($user, $_GET['user_id'] ?? null, 'read');
    $schedules = array_map('calAvailabilityToApi', calListAvailabilitySchedules($target));
    $default = calAvailabilityToApi(calGetDefaultAvailabilitySchedule($target));
    calApiSuccess(['schedules' => $schedules, 'default_schedule' => $default], ['count' => count($schedules)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
