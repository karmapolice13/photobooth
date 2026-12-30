<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\DownloadStorageException;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\DownloadSettingsService;
use Photobooth\Service\LoggerService;

/*
 * The setup page of the online storage for the QR download.
 *
 * GET
 * POST action=save (account, bucket, key_id, secret, days), test, enable (enabled=1|0), gif (enabled=1|0), forget
 *
 * Empty keys in "save" keep the stored ones. Every answer has "storage", see DownloadService::getSummary() and getOnline(),
 * with "gif" for the setting download.gif, and "test" adds "test", see DownloadService::test(). Keys are never sent back. Errors have "error" for the log and
 * "reason" for the page: a constant of DownloadStorageException, or login_off, login, csrf, method, request, changed, or server.
 */

header('Cache-Control: no-store');

$respond = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit();
};
$fail = static fn (int $status, string $reason, string $message): never => $respond(['error' => $message, 'reason' => $reason], $status);

// Without a login, everyone in the Wi-Fi could send the strips of all guests to another account.
if (!$config['login']['enabled']) {
    $fail(403, 'login_off', 'Turn on the admin login first.');
}
if (($_SESSION['auth'] ?? false) !== true) {
    $fail(401, 'login', 'Login required');
}

$downloads = DownloadService::getInstance();
$hasGif = (bool) $config['download']['gif'];
$getStorage = static function () use ($downloads, &$hasGif): array {
    return $downloads->getSummary() + ['online' => $downloads->getOnline(), 'gif' => $hasGif];
};
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    session_write_close();
    $respond(['storage' => $getStorage()]);
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    $fail(405, 'method', 'Method not allowed.');
}
$token = $_POST['csrf'] ?? null;
if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
    $fail(403, 'csrf', 'Invalid CSRF token');
}
// The test takes a while, and other requests must not wait for it.
session_write_close();

$text = static fn (string $field): string => is_string($_POST[$field] ?? null) ? $_POST[$field] : '';

try {
    $settings = DownloadSettingsService::getInstance();
    $result = [];
    switch ($text('action')) {
        case 'save':
            $settings->save($text('account'), $text('bucket'), $text('key_id'), $text('secret'), $text('days'));
            ActivityLogService::add(ActivityLogService::DOWNLOAD_SAVED);
            break;
        case 'test':
            set_time_limit(0);
            $result['test'] = $downloads->test();
            break;
        case 'enable':
            if (!in_array($text('enabled'), ['0', '1'], true)) {
                $fail(400, 'request', 'enabled is not valid.');
            }
            $settings->setEnabled($text('enabled') === '1');
            ActivityLogService::add($text('enabled') === '1' ? ActivityLogService::DOWNLOAD_ON : ActivityLogService::DOWNLOAD_OFF);
            break;
        case 'gif':
            if (!in_array($text('enabled'), ['0', '1'], true)) {
                $fail(400, 'request', 'enabled is not valid.');
            }
            $configuration = ConfigurationService::getInstance();
            $data = $configuration->getProcessedConfiguration();
            $data['download']['gif'] = $text('enabled') === '1';
            if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
                $fail(409, 'changed', 'The settings changed at the same time.');
            }
            $hasGif = $data['download']['gif'];
            break;
        case 'forget':
            $downloads->forget();
            ActivityLogService::add(ActivityLogService::DOWNLOAD_FORGOTTEN);
            break;
        default:
            $fail(400, 'request', 'Unknown action.');
    }
    $respond($result + ['storage' => $getStorage()]);
} catch (DownloadStorageException $e) {
    $fail($e->reason === DownloadStorageException::FOLDER ? 500 : 422, $e->reason, $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Online storage request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
