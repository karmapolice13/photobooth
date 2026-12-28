<?php

use Photobooth\Service\LanguageService;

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
                    <span class="naviLabel">' . $languageService->translate($label) . '</span>
                </a>
            </li>';
}

/** A page of its own above the sections of the settings */
function getNavLink(string $label, string $url, string $page): string
{
    return '<li>
                <a class="adminMenu__item" href="' . $url . '" data-admin-page="' . $page . '">
                    <span>' . LanguageService::getInstance()->translate($label) . '</span>
                    <span class="fa fa-arrow-right" aria-hidden="true"></span>
                </a>
            </li>';
}
