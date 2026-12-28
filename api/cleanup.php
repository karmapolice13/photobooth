<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\PhotoCleanupException;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PhotoCleanupService;

/*
 * The photo cleanup, for the Photo Cleanup page (admin/cleanup).
 *
 * GET                   {"status": PhotoCleanupService::getStatus()}
 * GET  action=preview   days: {"preview": PhotoCleanupService::preview()}, for the question before "on"
 * POST with csrf and action:
 *      on      days, and asked (the count of the preview that the owner agreed to): {"status"}
 *      off     {"status"}
 *      run     first ("1" for the first request): {"run": PhotoCleanupService::runNow()}, repeated until "done"
 *
 * Errors have "error" for the log and "reason" for the page: a constant of PhotoCleanupException, or login_off,
 * login, csrf, method, action, or server. Only "server" may come after something was changed.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit();
};

// Without a login, everyone in the Wi-Fi could delete the photos of all guests.
if (!$config['login']['enabled']) {
    $fail(403, 'login_off', 'Turn on the admin login first.');
}
if (($_SESSION['auth'] ?? false) !== true) {
    $fail(401, 'login', 'Login required');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    $fail(405, 'method', 'Method not allowed.');
}
if ($method === 'POST') {
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
        $fail(403, 'csrf', 'Invalid CSRF token');
    }
}
// Guests must not wait while many photos are listed.
session_write_close();

$input = $method === 'POST' ? $_POST : $_GET;
$number = static function (string $name) use ($input): ?int {
    $value = $input[$name] ?? null;

    return is_string($value) && preg_match('/^\d{1,9}$/D', $value) === 1 ? (int) $value : null;
};

try {
    $cleanup = new PhotoCleanupService();
    $action = $method . ' ' . (is_string($input['action'] ?? null) ? $input['action'] : '');
    $answer = match ($action) {
        'GET ' => ['status' => $cleanup->getStatus()],
        'GET preview' => ['preview' => $cleanup->preview($number('days') ?? 0)],
        'POST on' => (static function () use ($cleanup, $number): array {
            $cleanup->turnOn($number('days') ?? 0, $number('asked'));

            return ['status' => $cleanup->getStatus()];
        })(),
        'POST off' => (static function () use ($cleanup): array {
            $cleanup->turnOff();

            return ['status' => $cleanup->getStatus()];
        })(),
        'POST run' => ['run' => $cleanup->runNow($number('first') === 1)],
        default => $fail(400, 'action', 'Invalid action.'),
    };
    echo json_encode($answer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (PhotoCleanupException $e) {
    $fail($e->reason === PhotoCleanupException::DAYS ? 400 : 409, $e->reason, $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Photo cleanup request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
