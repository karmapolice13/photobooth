<?php

require_once '../lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$pageTitle = 'Tests - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

?>

<div class="qr-setup">
    <?= getAdminBar($languageService->translate('testMenu'), PathUtility::getPublicPath('login'), $languageService->translate('menu')) ?>
    <main class="qr-setup__main flex flex-col items-center">
        <div class="qr-card w-full max-w-3xl">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
<?php

echo getMenuBtn(PathUtility::getPublicPath('test/healthcheck.php'), 'healthCheck', '');
echo getMenuBtn(PathUtility::getPublicPath('test/phpinfo.php'), 'phpinfo', '');
echo getMenuBtn(PathUtility::getPublicPath('test/photo.php'), 'pictureTest', '');
echo getMenuBtn(PathUtility::getPublicPath('test/collage.php'), 'collageTest', '');
echo getMenuBtn(PathUtility::getPublicPath('test/text-positions.php'), 'testTextPositions', '');
echo getMenuBtn(PathUtility::getPublicPath('test/preview.php'), 'previewTest', '');
echo getMenuBtn(PathUtility::getPublicPath('test/trigger.php'), 'remotebuzzerGetTrigger', '');
echo getMenuBtn(PathUtility::getPublicPath('test/remote-storage-template.php'), 'remoteStorageTemplate', '');

?>
            </div>
        </div>
    </main>
</div>

<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
