<?php

/**
 * JSON endpoint to record that the signed-in student completed or dismissed
 * the "How to use FindIT" onboarding guide.
 *
 *   POST action=complete   csrf_token=<token>
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';
require_once dirname(__DIR__) . '/app/helpers/csrf.php';
require_once dirname(__DIR__) . '/app/models/User.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function fiOnboardingJson(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isLoggedIn()) {
    fiOnboardingJson(401, ['ok' => false, 'error' => 'signed_out']);
}

$user = currentUser();
$userId = (int) ($user['id'] ?? 0);

if (($user['role'] ?? '') !== 'student' || $userId < 1) {
    fiOnboardingJson(403, ['ok' => false, 'error' => 'forbidden']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    fiOnboardingJson(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!verifyCsrfToken($csrf)) {
    fiOnboardingJson(419, ['ok' => false, 'error' => 'csrf']);
}

try {
    $userModel = new User($pdo);
    $userModel->markOnboardingCompleted($userId);
    $_SESSION['user']['onboarding_completed'] = true;

    fiOnboardingJson(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('[FindIT] Onboarding API error: ' . $e->getMessage());
    fiOnboardingJson(500, ['ok' => false, 'error' => 'server_error']);
}