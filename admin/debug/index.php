<?php

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Environment;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$assetService = AssetService::getInstance();
$pageTitle = 'Debugpanel - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
include PathUtility::getAbsolutePath('admin/components/navItem.debug.php');

?>
    <div class="fixed inset-0 flex flex-col md:flex-row bg-brand-2">
        <?php
$sidebarHeadline = 'Debugpanel';
$sidebarItems = '';
foreach (['myconfig', 'remotebuzzerlog', 'synctodrivelog', 'outbox', 'outboxlog', 'remotestoragelog', 'devlog', 'serverprocesses', 'bootconfig', 'printdb', 'installlog', 'githead'] as $item) {
    if ($item !== 'serverprocesses' || Environment::isLinux()) {
        $sidebarItems .= getNavItemDebug($item);
    }
}
include PathUtility::getAbsolutePath('admin/components/sidebar.php');
?>
        <main class="flex flex-1 flex-col min-w-0 min-h-0">
            <div class="adminContent flex-1 min-h-0 p-4 lg:p-6 overflow-auto" tabindex="0">
                <div class="debugcontent qr-card"></div>
            </div>
            <div class="shrink-0 flex justify-end items-center gap-3 px-4 lg:px-6 py-3 bg-white border-t border-gray-200 font-bold">
                <label class="settinglabel" for="autorefreshInput"><?=$languageService->translate('debugpanel:autorefresh')?></label>
                <label for="autorefreshInput" class="adminCheckbox">
                    <input class="sr-only" type="checkbox" id="autorefreshInput" value="true"/>
                    <div class="adminSwitch"></div>
                    <span class="hidden">
                        <label class="adminCheckbox-true hidden"><?=$languageService->translate('adminpanel_toggletextON')?></label>
                        <label class="adminCheckbox-false"><?=$languageService->translate('adminpanel_toggletextOFF')?></label>
                    </span>
                </label>
            </div>
        </main>
    </div>

<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . $assetService->getUrl('resources/js/tools.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/debugpanel.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
