<?php

use Photobooth\Service\BackupService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

// The same warning as in the staff panel, only with the automatic backup
if (BackupService::getInstance()->isOld()) {
    $languageService = LanguageService::getInstance();
    echo '<div class="event-notice" role="note">
        <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
        <p>' . htmlspecialchars($languageService->translate('backup:notice'), ENT_QUOTES) . '</p>
        <a href="' . PathUtility::getPublicPath('admin/backup/') . '">' . htmlspecialchars($languageService->translate('backup:title'), ENT_QUOTES) . '</a>
    </div>';
}
