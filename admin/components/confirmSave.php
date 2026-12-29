<?php

/**
 * Asks before a page changes the settings. A link on another website can open such a page, so only the button here may save.
 * Include it before anything is saved: it ends the request until the button was pressed.
 */

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrfOrFail($_POST);

    return;
}

$languageService = LanguageService::getInstance();
$pageTitle = ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>
<div class="qr-setup">
    <?= getAdminBar('', PathUtility::getPublicPath('admin'), $languageService->translate('admin_panel')) ?>
    <main class="qr-setup__main">
        <form class="qr-card max-w-xl mx-auto text-center" method="post">
            <h1><?= htmlspecialchars($languageService->translate('capture_config_title')) ?></h1>
            <p class="mt-2 mb-4"><?= htmlspecialchars($languageService->translate('capture_config_text')) ?></p>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <button class="qr-button" type="submit"><?= htmlspecialchars($languageService->translate('capture_config_save')) ?></button>
        </form>
    </main>
</div>
</body>
</html>
<?php
exit();
