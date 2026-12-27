<?php

use Photobooth\Service\LanguageService;
use Photobooth\Service\StaffAccessService;

if (StaffAccessService::isEnabled($config['login'])) {
    // The first corner that nothing else uses
    $usedCorners = [
        $config['ui']['admin_shortcut'] ? $config['ui']['admin_shortcut_position'] : '',
        $config['logo']['enabled'] ? str_replace('_', '-', $config['logo']['position']) : '',
        $config['start_screen']['qr_visible'] ? str_replace('_', '-', $config['start_screen']['qr_position']) : '',
    ];
    $corner = array_values(array_diff(['bottom-left', 'bottom-right', 'top-left', 'top-right'], $usedCorners))[0];
    $label = htmlspecialchars(LanguageService::getInstance()->translate('staff_panel'), ENT_QUOTES);
    echo '<button type="button" class="staff-lock staff-lock--' . $corner . ' rotaryfocus" aria-label="' . $label . '">'
        . '<i class="fa fa-lock" aria-hidden="true"></i></button>';
}
