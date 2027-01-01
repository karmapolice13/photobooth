<?php

use Photobooth\Service\LanguageService;

/** Vector icons from Font Awesome, which is on the booth, by section or page */
const NAV_ICONS = [
    'templates' => 'fa-pen-ruler',
    'strips' => 'fa-table-columns',
    'screens' => 'fa-palette',
    'events' => 'fa-calendar-days',
    'print-page' => 'fa-ruler-combined',
    'download' => 'fa-qrcode',
    'cash' => 'fa-coins',
    'summary' => 'fa-chart-column',
    'cleanup' => 'fa-broom',
    'backup' => 'fa-hard-drive',
    'activity' => 'fa-clipboard-list',
    'general' => 'fa-sliders',
    'frontpage' => 'fa-house',
    'screensaver' => 'fa-moon',
    'pictures' => 'fa-camera',
    'collage' => 'fa-film',
    'custom' => 'fa-wand-magic-sparkles',
    'video' => 'fa-video',
    'gallery' => 'fa-images',
    'preview' => 'fa-eye',
    'print' => 'fa-print',
    'sound' => 'fa-volume-high',
    'qr' => 'fa-link',
    'slideshow' => 'fa-circle-play',
    'remotebuzzer' => 'fa-gamepad',
    'synctodrive' => 'fa-hard-drive',
    'get_request' => 'fa-globe',
    'ftp' => 'fa-server',
    'authentication' => 'fa-lock',
    'userinterface' => 'fa-display',
    'fonts' => 'fa-font',
    'jpeg_quality' => 'fa-image',
    'commands' => 'fa-terminal',
    'reset' => 'fa-rotate-left',
    'version' => 'fa-circle-info',
    'power' => 'fa-power-off',
];

function getNavIcon(string $name): string
{
    return '<i class="fa ' . (NAV_ICONS[$name] ?? 'fa-gear') . '" aria-hidden="true"></i>';
}

function getNavItem($label, $hidden)
{
    $languageService = LanguageService::getInstance();

    $className = 'adminMenu__item navItem';
    $href = 'href="#' . $label . '"';
    if ($hidden === 'hidden') {
        $className .= ' hidden';
        $href = '';
    }

    return '<li>
                <a id="nav-' . $label . '" class="' . $className . '" ' . $href . ' onclick="toggleAdminNavi()">
                    ' . getNavIcon($label) . '
                    <span class="naviLabel">' . $languageService->translate($label) . '</span>
                </a>
            </li>';
}

/** A page of its own above the sections of the settings */
function getNavLink(string $label, string $url, string $page): string
{
    return '<li>
                <a class="adminMenu__item" href="' . $url . '" data-admin-page="' . $page . '">
                    ' . getNavIcon($page === 'print' ? 'print-page' : $page) . '
                    <span>' . LanguageService::getInstance()->translate($label) . '</span>
                </a>
            </li>';
}
