<?php

require_once '../lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

ob_start();
phpinfo();
$info = (string) ob_get_clean();
// PHP sends a whole page with its own colors. Only its tables are shown here.
if (preg_match('~<body>(.*)</body>~s', $info, $matches) === 1) {
    $info = $matches[1];
}

$languageService = LanguageService::getInstance();
$pageTitle = $languageService->translate('phpinfo') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup">
    <?= getAdminBar($languageService->translate('phpinfo'), PathUtility::getPublicPath('test'), $languageService->translate('testMenu')) ?>
    <main class="qr-setup__main">
        <div class="qr-card phpInfo"><?= $info ?></div>
    </main>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
