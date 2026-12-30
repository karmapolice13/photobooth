<?php

use Photobooth\Service\LanguageService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Utility\StartPageUtility;

// Without the lock, the hidden corner opens the panel, see start.adminshortcut.php.
if (StartPageUtility::hasLock($config)) {
    // The page loads again after every guest, so it needs no request of its own. Guests only see a dot.
    $needsStaff = (new PaperCounterService())->needsStaff();
    $label = htmlspecialchars(LanguageService::getInstance()->translate($needsStaff ? 'staff_panel_notice' : 'staff_panel'), ENT_QUOTES);
    echo '<button type="button" class="staff-lock staff-lock--' . StartPageUtility::getLockCorner($config) . ($needsStaff ? ' staff-lock--notice' : '') . ' rotaryfocus" aria-label="' . $label . '">'
        . '<i class="fa fa-lock" aria-hidden="true"></i></button>';
}
