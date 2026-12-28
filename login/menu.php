<?php

use Photobooth\Environment;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\LoginMenuUtility;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$menuSessionActive = LoginMenuUtility::isMenuSessionActive($_SESSION);

?>

<div class="qr-card w-full max-w-3xl relative">

    <div>
        <h1 class="min-h-11 mb-4 px-12 text-center first-letter:uppercase">
<?php
echo (isset($_SESSION['auth']) && $_SESSION['auth'] === true) ? 'Admin - ' : '';
echo $languageService->translate('menu');
?>
        </h1>
    </div>

    <?php if (!$config['protect']['index'] || (!$config['protect']['localhost_index'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)): ?>
        <a href="<?=PathUtility::getPublicPath('')?>" class="qr-button qr-button--plain qr-button--round absolute right-4 top-4" aria-label="<?=htmlspecialchars($languageService->translate('close'), ENT_QUOTES)?>">
            <i class="<?php echo $config['icons']['close']; ?>" aria-hidden="true"></i>
        </a>
    <?php endif; ?>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
<?php

if (!$config['protect']['admin'] || (!$config['protect']['localhost_admin'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)) {
    echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);
    echo getMenuBtn(PathUtility::getPublicPath('test'), 'testMenu', $config['icons']['admin']);
}

echo getMenuBtn(PathUtility::getPublicPath('gallery'), 'gallery', $config['icons']['gallery']);
echo getMenuBtn(PathUtility::getPublicPath('slideshow'), 'slideshow', $config['icons']['slideshow']);

if (!$config['protect']['manual'] || (!$config['protect']['localhost_manual'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)) {
    echo getMenuBtn(PathUtility::getPublicPath('faq'), 'show_faq', $config['icons']['faq']);
    echo getMenuBtn(PathUtility::getPublicPath('manual'), 'show_manual', $config['icons']['manual']);
    echo getMenuBtn('https://t.me/PhotoboothGroup', 'telegram', $config['icons']['telegram']);
}

// The commands run with sudo, which Windows does not have.
if ($menuSessionActive && !Environment::isWindows()) {
    echo getMenuBtn('reboot-btn', 'reboot_button');
    echo getMenuBtn('shutdown-btn', 'shutdown_button');
}

// logout
if ($menuSessionActive) {
    echo getMenuBtn(PathUtility::getPublicPath('login/logout.php'), 'logout', $config['icons']['logout']);
}

?>
    </div>
</div>
