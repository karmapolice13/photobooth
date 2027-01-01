<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\CashService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\StaffAccessService;

header('Content-Type: application/json');

$action = $_POST['action'] ?? $_GET['action'] ?? null;

// Validate action
$validActions = ['getPrintCount', 'unlockPrint', 'endSession', 'printFailed'];
if (!in_array($action, $validActions, true)) {
    $LogData = [
        'error' => 'Invalid action.',
    ];
    http_response_code(400);
    die(json_encode($LogData));
}

if ($action !== 'getPrintCount') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        die(json_encode(['error' => 'Method not allowed.']));
    }

    checkCsrfOrFail($_POST);

    if ($action !== 'unlockPrint') {
        $printSession = PrintManagerService::getSessionKey();
        // Waits for a running print, so photos must not wait for this.
        session_write_close();
        try {
            $success = true;
            if ($action === 'endSession') {
                PrintManagerService::getInstance()->endSession($printSession);
                if (CashService::isOn($config)) {
                    (new CashService($config))->endVisit($printSession);
                }
            } else {
                $id = $_POST['id'] ?? '';
                $success = PrintManagerService::getInstance()->undoPrint(is_string($id) ? $id : '', $printSession);
            }
            echo json_encode(['success' => $success, 'action' => $action]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Internal server error.']);
        }
        exit();
    }

    $userPin = $_POST['pin'] ?? '';
    try {
        $pins = StaffAccessService::getPrintPins($config['login']);
        $success = PrintManagerService::getInstance()->unlockPrintWithPin(is_string($userPin) ? $userPin : '', $pins);
        if ($success) {
            ActivityLogService::add(ActivityLogService::PRINT_UNLOCKED, [], $pins === [] ? null : ActivityLogService::STAFF);
        }
        echo json_encode(['success' => $success, 'action' => $action]);
    } catch (\DomainException $e) {
        if ($e->getMessage() === 'print_unlock_pin_invalid') {
            ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        }
        http_response_code($e->getCode());
        echo json_encode(['error' => $e->getMessage()]);
    } catch (\Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Internal server error.']);
    }
    exit();
}

$csrfKey = 'csrf';
$csrfToken = $_SESSION[$csrfKey] ?? '';
$rateLimitWindow = 60;
$rateLimitMax = 30;

// CSRF protection
$incomingToken = $_GET[$csrfKey] ?? ($_POST[$csrfKey] ?? '');
if (!hash_equals((string)$csrfToken, (string)$incomingToken)) {
    http_response_code(403);
    die(json_encode(['error' => 'Invalid CSRF token']));
}

// Simple per-session rate limit
$now = time();
if (!isset($_SESSION['printdb']) || !is_array($_SESSION['printdb'])) {
    $_SESSION['printdb'] = ['count' => 0, 'window' => $now];
}
if (($now - ($_SESSION['printdb']['window'] ?? 0)) > $rateLimitWindow) {
    $_SESSION['printdb'] = ['count' => 0, 'window' => $now];
}
if (($_SESSION['printdb']['count'] ?? 0) >= $rateLimitMax) {
    http_response_code(429);
    die(json_encode(['error' => 'Rate limit exceeded, please wait']));
}

$printManager = PrintManagerService::getInstance();

try {
    $isStaff = !empty($_GET['staff']) && (new StaffAccessService($config['login']))->isUnlocked();
    $printSession = PrintManagerService::getSessionKey();
    $LogData = $printManager->getUsage(
        $config['print'],
        $isStaff ? null : $printSession,
        CashService::isOn($config) ? (new CashService($config))->getPaidPrints($printSession) : null
    );
    $_SESSION['printdb']['count'] = ($_SESSION['printdb']['count'] ?? 0) + 1;
} catch (\Exception $e) {
    $LogData = [
        'error' => 'Internal server error.',
    ];
    http_response_code(500);
    die(json_encode($LogData));
}

// Add action to log data
$LogData['action'] = $action;

// Output response
echo json_encode($LogData);
exit();
