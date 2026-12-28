<?php

use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Service\StaffAccessService;
use Photobooth\Utility\StartPageUtility;

$assetService = AssetService::getInstance();
$hiddenCorner = StartPageUtility::getHiddenCorner($config);

if (StaffAccessService::isEnabled($config['login'])) {
    echo '<script src="' . $assetService->getUrl('resources/js/staffpanel.js') . '"></script>';
}
if ($hiddenCorner !== null) {
    $cornerClass = 'adminshortcut adminshortcut--' . $hiddenCorner;
    $cornerLabel = '';
    if (StaffAccessService::isEnabled($config['login']) && !StartPageUtility::isOn($config, 'lock')) {
        // It takes the place of the lock, also for its small dot. staffpanel.js changes both.
        $needsStaff = (new PaperCounterService())->needsStaff();
        $cornerClass .= ' adminshortcut--staff' . ($needsStaff ? ' adminshortcut--notice' : '');
        $cornerLabel = ' aria-label="' . htmlspecialchars(LanguageService::getInstance()->translate($needsStaff ? 'staff_panel_notice' : 'staff_panel'), ENT_QUOTES) . '"';
    }
    echo '<!-- Admin Shortcut Enabled -->';
    echo '<button type="button" class="' . $cornerClass . '"' . $cornerLabel . ' onclick="adminsettings()"></button>';
    echo '<script src="' . $assetService->getUrl('resources/js/adminshortcut.js') . '"></script>';
}
