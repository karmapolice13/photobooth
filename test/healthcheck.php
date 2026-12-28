<?php

require_once '../lib/boot.php';

use Photobooth\HealthCheck;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$pageTitle = 'Health Check - ' . ApplicationService::getInstance()->getTitle();
$languageService = LanguageService::getInstance();
$remoteBuzzer = false;
$photoswipe = false;

include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

?>

<div class="qr-setup">
    <?=getAdminBar($languageService->translate('healthCheck'), PathUtility::getPublicPath('test'), $languageService->translate('testMenu'))?>
    <main class="qr-setup__main">
        <div class="qr-card max-w-3xl mx-auto">
            <?=(new HealthCheck())->renderReport()?>
        </div>
    </main>
</div>

<?php
    include PathUtility::getAbsolutePath('template/components/main.footer.php');
?>
</body>
</html>
