<?php

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\Helper;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$pageTitle = 'Diskusage - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

?>
<div class="qr-setup">
    <?= getAdminBar($languageService->translate('disk_usage'), PathUtility::getPublicPath('admin'), $languageService->translate('admin_panel')) ?>
    <main class="qr-setup__main">
        <div class="grid gap-4 md:grid-cols-2">
<?php

$folders = [
    FolderEnum::IMAGES->absolute(),
    FolderEnum::PRINT->absolute(),
    FolderEnum::QR->absolute(),
    FolderEnum::THUMBS->absolute(),
    FolderEnum::TEMP->absolute(),
];

foreach ($folders as $key => $folder) {
    echo '<section class="qr-card">';
    echo '<h2 class="text-base! break-all">' . $languageService->translate('path') . ' ' . $folder . '</h2>';
    try {
        $folderSize = Helper::getFolderSize($folder);
        $formattedSize = Helper::formatSize($folderSize);
        echo '<div><span class="flex text-sm mt-2 text-gray-500">' . $languageService->translate('foldersize') . '</span></div><span class="font-bold break-all">' . $formattedSize . '</span>';
    } catch (\Exception $e) {
        echo '<div><span class="flex text-sm mt-2 text-gray-500">' . $languageService->translate('filecount') . '</span></div><span class="font-bold break-all">' . $e->getMessage() . '</span>';
    }
    try {
        $fileCount = Helper::getFileCount($folder);
        echo '<div><span class="flex text-sm mt-2 text-gray-500">' . $languageService->translate('filecount') . '</span></div><span class="font-bold break-all">' . $fileCount . '</span>';
    } catch (\Exception $e) {
        echo '<div><span class="flex text-sm mt-2 text-gray-500">' . $languageService->translate('filecount') . '</span></div><span class="font-bold break-all">' . $e->getMessage() . '</span>';
    }
    echo '</section>';
}

?>
        </div>
    </main>
</div>

<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
