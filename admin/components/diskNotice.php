<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\DiskSpace;
use Photobooth\Utility\PathUtility;

// The same warning as in the staff panel. Without a value, nothing is shown.
$diskSpace = DiskSpace::getStatus();
if ($diskSpace !== null && $diskSpace['state'] !== 'ok') {
    $languageService = LanguageService::getInstance();
    $diskText = $languageService->translate('disk_' . $diskSpace['state']) . ' '
        . str_replace('%s', DiskSpace::format($diskSpace['free']), $languageService->translate('disk_free'));
    echo '<div class="event-notice" role="note">
        <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
        <p>' . htmlspecialchars($diskText, ENT_QUOTES) . '</p>
        <a href="' . PathUtility::getPublicPath('admin/cleanup/') . '">' . htmlspecialchars($languageService->translate('cleanup:title'), ENT_QUOTES) . '</a>
    </div>';
}
