<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\SeasonLookService;

/*
 * The look of the guest screens and their animations, for the Booth Screens page (admin/screens).
 *
 * GET
 * POST with csrf, name (one of SeasonLookService::SETTINGS), and value: saves one setting
 *
 * Animations have the values "on" and "off".
 *
 * {"season": "auto", "looks": {"christmas": "christmas-b", ...}, "today": "christmas-b" | "off",
 *  "dates": {"christmas": [{"from": "11-16", "to": "01-06"}], ...}, "isCameraBehind": false,
 *  "animations": true}
 *
 * Errors have "error" for the log and "reason" for the page: login, csrf, method, value, changed, or server.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit();
};

// The same rule as in admin/admin_boot.php, but the page needs an answer instead of the login page.
if ($config['login']['enabled'] && ($_SESSION['auth'] ?? false) !== true) {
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
session_write_close();

try {
    if ($method === 'POST') {
        $name = $_POST['name'] ?? null;
        $value = $_POST['value'] ?? null;
        if (!is_string($name) || !is_string($value) || !in_array($value, SeasonLookService::getValues($name), true)) {
            $fail(400, 'value', 'Unknown look.');
        }
        $value = $name === 'animations' ? $value === 'on' : $value;
        $configuration = ConfigurationService::getInstance();
        $data = $configuration->getProcessedConfiguration();
        $data['ui'][$name] = $value;
        if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
            $fail(409, 'changed', 'The settings changed at the same time.');
        }
        $config['ui'][$name] = $value;
    }
    echo json_encode(SeasonLookService::getInstance()->getOverview($config), JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Booth screens request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
