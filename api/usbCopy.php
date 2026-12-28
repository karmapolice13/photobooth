<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\UsbCopyException;
use Photobooth\Service\LoggerService;
use Photobooth\Service\UsbCopyService;

/*
 * Copies the photos of an event to a USB stick, for the Events page. UsbCopyService does the work and checks everything.
 *
 * POST with csrf and action:
 *      drives  {"drives": [{letter, label, free, total, fileSystem, readOnly}], "reason": null, "platform" (no Windows),
 *              "none" (no USB drive), or "drives_failed"}
 *      start   event, drive (its letter), strips and photos ("1" or "0"): {"copy"}
 *      step    copies for about a second: {"copy"}. The page repeats it until "state" is "done" or "stopped".
 *      status  {"copy"}, without copying
 *      cancel  {"copy"}. Files that are already copied stay.
 *
 * "copy" is UsbCopyService::getStatus(): {"state": "none"}, or with all fields. "state" is "copying", "waiting" (then
 * "waiting" is "visit", "print", or "busy"), "stopped" (then "reason" is "gone", "changed", "full", "read_only",
 * "write_failed", "verify_failed", "folder", or "drives_failed"), or "done".
 *
 * Errors have "error" for the log and "reason" for the page: a constant of UsbCopyException, or login_off, login, csrf,
 * method, action, or server. "full" also has "needed" and "free" in bytes.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message, array $details = []): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason] + $details, JSON_THROW_ON_ERROR);
    exit();
};

// Without a login, everyone in the Wi-Fi could take the photos of all guests.
if (!$config['login']['enabled']) {
    $fail(403, 'login_off', 'Turn on the admin login first.');
}
if (($_SESSION['auth'] ?? false) !== true) {
    $fail(401, 'login', 'Login required');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    $fail(405, 'method', 'Method not allowed.');
}
$token = $_POST['csrf'] ?? null;
if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
    $fail(403, 'csrf', 'Invalid CSRF token');
}
// Other requests must not wait for the stick.
session_write_close();
// On Windows, the time that a slow stick needs counts, too.
set_time_limit(120);

$text = static fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
$action = $text('action');
if (!in_array($action, ['drives', 'start', 'step', 'status', 'cancel'], true)) {
    $fail(400, 'action', 'Invalid action.');
}

try {
    $service = UsbCopyService::getInstance();
    $answer = match ($action) {
        'drives' => $service->getDrives(),
        'start' => ['copy' => $service->start($text('event'), $text('drive'), $text('strips') === '1', $text('photos') === '1')],
        'step' => ['copy' => $service->step()],
        'status' => ['copy' => $service->getStatus()],
        'cancel' => ['copy' => $service->cancel()],
    };
    echo json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (UsbCopyException $e) {
    $status = match ($e->reason) {
        UsbCopyException::CHOICE => 400,
        UsbCopyException::EVENT => 404,
        default => 409,
    };
    $fail($status, $e->reason, $e->getMessage(), $e->needed === null ? [] : ['needed' => $e->needed, 'free' => $e->free]);
} catch (\Throwable $e) {
    // Without the message, which can hold a path
    LoggerService::getInstance()->getLogger('main')->error('USB copy request failed.', ['action' => $action, 'error' => $e::class, 'line' => $e->getLine()]);
    $fail(500, 'server', 'Internal server error.');
}
