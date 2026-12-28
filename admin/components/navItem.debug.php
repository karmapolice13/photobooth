<?php

use Photobooth\Service\LanguageService;

function getNavItemDebug($label)
{
    return '<li>
                <button type="button" id="nav-' . $label . '" class="adminMenu__item debugNavItem">' . LanguageService::getInstance()->translate($label) . '</button>
            </li>';
}
