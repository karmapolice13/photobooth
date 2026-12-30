<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\BackupException;
use Photobooth\Service\BackupService;
use Photobooth\Service\LoggerService;

/*
 * The automatic backup, for the page Automatic Backup (admin/backup). The start page does the daily work with
 * api/outbox.php. BackupService checks everything.
 *
 * GET                   {"status": BackupService::getStatus()}
 * POST with csrf and action:
 *      drives  BackupService::getDrives()
 *      on      time ("19:00"), and drive (its letter, or empty to keep the drive): {"status"}
 *      off     {"status"}
 *      run     works for some seconds: {"run": {"more", "waiting"}, "status"}. The page repeats it while "more" is true.
 *
 * Errors have "error" for the log and "reason" for the page: a constant of BackupException, or login_off, login, csrf,
 * method, action, or server.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit();
};

// Without a login, everyone in the Wi-Fi could turn it off.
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
// Other requests must not wait for the drive.
session_write_close();
ignore_user_abort(true);
set_time_limit(0);

$text = static fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
$action = $method === 'POST' ? $text('action') : 'status';
if ($method === 'POST' && !in_array($action, ['drives', 'on', 'off', 'run'], true)) {
    $fail(400, 'action', 'Invalid action.');
}

try {
    $backup = BackupService::getInstance();
    $answer = [];
    if ($action === 'drives') {
        $answer = $backup->getDrives();
    } else {
        if ($action === 'on') {
            $backup->turnOn($text('time'), $text('drive'));
        } elseif ($action === 'off') {
            $backup->turnOff();
        } elseif ($action === 'run') {
            if ($backup->getStatus()['state'] === BackupService::OFF) {
                throw new BackupException(BackupException::OFF);
            }
            $answer['run'] = $backup->step(true);
        }
        $answer['status'] = $backup->getStatus();
    }
    echo json_encode($answer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (BackupException $e) {
    $fail($e->reason === BackupException::TIME ? 400 : 409, $e->reason, $e->getMessage());
} catch (\Throwable $e) {
    // Without the message, which can hold a path
    LoggerService::getInstance()->getLogger('main')->error('Backup request failed.', ['action' => $action, 'error' => $e::class, 'line' => $e->getLine()]);
    $fail(500, 'server', 'Internal server error.');
}
