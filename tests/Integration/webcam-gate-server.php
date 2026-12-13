<?php
/**
 * Router for the webcam gate integration test's php -S server.
 *
 * Maps the two internal endpoint paths to their real files and answers
 * everything else with a 404. Used only by
 * tests/Integration/WebcamGateTest.php to exercise enforce-mode config
 * without touching the shared test container.
 */

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$root = dirname(__DIR__, 2);

if ($uri === '/webcam.php') {
    require $root . '/api/webcam.php';
    return;
}

if ($uri === '/api/webcam-history.php') {
    require $root . '/api/webcam-history.php';
    return;
}

http_response_code(404);
echo 'not found';
