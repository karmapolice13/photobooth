<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\CashException;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\CashService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;

/*
 * Prices, report, and test money for the page Cash Payment (admin/cash).
 *
 * GET
 * POST with csrf and action:
 *      save    enabled ("1" or "0"), price, extra_price, max_prints
 *      empty   amount (the one that the page showed)
 *      test    amount, id (a new random one for each tap)
 *      clear   takes away credit that nobody uses
 *
 * All answer with {"settings": {"enabled", "price", "extra_price", "max_prints"}, "report": CashService::getReport(),
 * "cash": CashService::getStatus()}.
 *
 * Errors have "error" for the log, "reason" for the page (a constant of CashException, or login_off, login, csrf, method,
 * action, or server), and "detail" if the booth refuses money.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message, string $detail = ''): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason, 'detail' => $detail], JSON_THROW_ON_ERROR);
    exit();
};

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
session_write_close();

$number = static function (string $name): ?int {
    $value = $_POST[$name] ?? null;

    return is_string($value) && preg_match('/^\d{1,9}$/D', $value) === 1 ? (int) $value : null;
};

try {
    // The prices of the shop, and whether guests pay now. An event can be free.
    $cash = new CashService($config);
    if ($method === 'POST') {
        switch ($_POST['action'] ?? null) {
            case 'save':
                CashService::saveSettings(($_POST['enabled'] ?? '') === '1', $number('price'), $number('extra_price'), $number('max_prints'));
                break;
            case 'empty':
                $amount = $number('amount') ?? 0;
                $cash->emptyBox($amount);
                ActivityLogService::add(ActivityLogService::CASH_EMPTIED, ['count' => $amount]);
                break;
            case 'test':
                $id = $_POST['id'] ?? '';
                $cash->insertTest($number('amount') ?? 0, is_string($id) ? 'test:' . $id : '');
                break;
            case 'clear':
                $amount = $cash->clearCredit();
                if ($amount > 0) {
                    ActivityLogService::add(ActivityLogService::CASH_CLEARED, ['count' => $amount]);
                }
                break;
            default:
                $fail(400, 'action', 'Invalid action.');
        }
    }
    $configuration = new ConfigurationService();
    echo json_encode([
        'settings' => $configuration->getShopConfiguration()['cash'],
        'report' => $cash->getReport(),
        'cash' => (new CashService($configuration->getConfiguration()))->getStatus(),
    ], JSON_THROW_ON_ERROR);
} catch (CashException $e) {
    $fail(in_array($e->reason, [CashException::CHANGED, CashException::REFUSED], true) ? 409 : 400, $e->reason, $e->getMessage(), $e->detail);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Cash box request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
