<?php
// Sanctum Calendar - entry point: send people to the calendar or the login page.
require_once __DIR__ . '/includes/layout.php';

calSendPageHeaders();
calRedirect(calCurrentSessionUser() !== null ? '/admin/index.php' : '/admin/login.php');
