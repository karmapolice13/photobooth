<?php

use Photobooth\Service\AssetService;
use Photobooth\Service\StaffAccessService;

$assetService = AssetService::getInstance();

if (StaffAccessService::isEnabled($config['login'])) {
    echo '<script src="' . $assetService->getUrl('resources/js/staffpanel.js') . '"></script>';
}
if ($config['ui']['admin_shortcut'] ?? null) {
    echo '<!-- Admin Shortcut Enabled -->';
    echo '<button type="button" class="adminshortcut adminshortcut--' . ($config['ui']['admin_shortcut_position'] ?? 'bottom-right') . '" onclick="adminsettings()"></button>';
    echo '<script src="' . $assetService->getUrl('resources/js/adminshortcut.js') . '"></script>';
}
