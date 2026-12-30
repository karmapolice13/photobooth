<?php

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\PathUtility;

require_once '../lib/boot.php';

// LOGIN
$username = $config['login']['username'];
$hashed_password = $config['login']['password'];
$error = false;
$now = time();

// Per-IP throttle persisted on disk to survive session clearing
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$throttleFile = PathUtility::getAbsolutePath('var/run/login_throttle.json');
$windowSeconds = 300; // 5 minutes
$maxAttempts = 10;

$ipAttempts = ['count' => 0, 'window' => $now];
if (is_readable($throttleFile)) {
    $raw = file_get_contents($throttleFile);
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded) && isset($decoded[$ip]) && is_array($decoded[$ip])) {
        $ipAttempts = $decoded[$ip];
    }
}
if (($now - ($ipAttempts['window'] ?? 0)) > $windowSeconds) {
    $ipAttempts = ['count' => 0, 'window' => $now];
}

if (isset($_POST['submit'])) {
    if ($_SESSION['login_attempts']['count'] >= $maxAttempts || $ipAttempts['count'] >= $maxAttempts) {
        $error = true;
    }

    $isBlocked = $error;
    if (!$error && isset($_POST['username']) && $_POST['username'] == $username && isset($_POST['password']) && password_verify($_POST['password'], $hashed_password)) {
        //IF USERNAME AND PASSWORD ARE CORRECT SET THE LOG-IN SESSION
        $_SESSION['auth'] = true;
        ActivityLogService::add(ActivityLogService::ADMIN_LOGIN);
        $_SESSION['login_attempts'] = ['count' => 0, 'window' => $now];
        $ipAttempts = ['count' => 0, 'window' => $now];
    } else {
        // DISPLAY FORM WITH ERROR
        if (!$isBlocked) {
            ActivityLogService::add(ActivityLogService::WRONG_LOGIN, ['count' => 1]);
        }
        $error = true;
        $_SESSION['login_attempts']['count']++;
        $ipAttempts['count']++;
        // small delay to slow brute force even if session is cleared
        usleep(300000); // 0.3s
    }

    // Persist IP attempts
    $allAttempts = [];
    if (is_readable($throttleFile)) {
        $raw = file_get_contents($throttleFile);
        $decoded = json_decode((string)$raw, true);
        if (is_array($decoded)) {
            $allAttempts = $decoded;
        }
    }
    $allAttempts[$ip] = $ipAttempts;
    @file_put_contents($throttleFile, json_encode($allAttempts), LOCK_EX);
}
// END LOGIN

$pageTitle = 'Login - ' . ApplicationService::getInstance()->getTitle();
$languageService = LanguageService::getInstance();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$labelClass = 'w-full flex flex-col mb-1';
$inputClass = 'adminField';
$btnClass = 'qr-button w-full';

echo '<body>';
echo '<div class="qr-setup">' . getAdminBar('');
echo '<main class="qr-setup__main flex flex-col items-center">';

if ($config['login']['enabled'] && !(isset($_SESSION['auth']) && $_SESSION['auth'] === true) && !(isset($_SESSION['rental']))) {
    if (isset($config['login']['keypad']) && $config['login']['keypad'] === true) {
        echo '
            <div class="qr-card w-full max-w-md p-8! relative overflow-hidden">
                <form method="post">
                    <h1 class="text-center mb-2">Login</h1>
                    <div class="w-full text-center text-gray-500 mb-8">' . $languageService->translate('login_pin_request') . '</div>
                    <div class="w-full text-center text-gray-500 mb-4">' . AdminKeypad::renderIndicator(AdminKeypad::pinLength($config['login']['pin'])) . '</div>
                    <div id="keypad_message" class="text-center text-(--bad) font-semibold mb-4 min-h-[1.5rem]"></div>
                    <div class="w-full text-center text-gray-500">' . AdminKeypad::render() . '</div>
                    <div id="keypad_pin" class="hidden"></div>
                    <div class="keypadLoader w-full h-full absolute top-0 left-0 flex-col items-center justify-center bg-white/90 hidden">' . getLoader('sm') . '</div>
                </form>
            </div>
        ';
    } else {
        include PathUtility::getAbsolutePath('login/loginMask.php');
    }
    if (!$config['login']['rental_keypad']) {
        include PathUtility::getAbsolutePath('login/menu.php');
    }
} else {
    include PathUtility::getAbsolutePath('login/menu.php');
}

echo '</main>';
echo '</div>';

if ((isset($_SESSION['auth']) && $_SESSION['auth'] === true) || isset($_SESSION['rental'])) {
    echo '
        <script>
            setTimeout(function() {
                window.location = "' . PathUtility::getPublicPath('login/logout.php') . '";
            }, 60000);
        </script>
    ';
} else {
    echo '
        <script>
            setTimeout(function() {
                window.location = "' . PathUtility::getPublicPath() . '";
            }, 30000);
        </script>
    ';
}

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
