<?php

use Photobooth\Service\LanguageService;

const ADMIN_BUTTON_CLASSES = 'qr-button';
const ADMIN_SECONDARY_BUTTON_CLASSES = 'qr-button qr-button--plain';

function getMenuBtn($target, $label, $icon = '', $newTab = false)
{
    $languageService = LanguageService::getInstance();

    $btnClass = ADMIN_BUTTON_CLASSES . ' w-full';
    $iconElement = empty($icon) ? '' : '<i class="' . $icon . '" aria-hidden="true"></i>';

    if ($target == 'shutdown-btn' || $target == 'reboot-btn') {
        $iconClass = $target == 'reboot-btn' ? 'fa fa-rotate-right' : 'fa fa-power-off';
        $iconElement = '<i class="' . $iconClass . '" aria-hidden="true"></i>';
        return '
            <button type="button" class="' . $btnClass . '" id="' . $target . '">
                ' . $iconElement . '
                ' . $languageService->translate($label) . '
            </button>
        ';
    }
    return '
        <a href="' . $target . '" class="' . $btnClass . '" target="' . ($newTab ? '_blank' : '_self') . '">
            ' . $iconElement . '
            ' . $languageService->translate($label) . '
        </a>
    ';
}
