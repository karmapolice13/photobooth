<?php

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;

/**
 * Short name of a version. A test build is called "1.3.0-HEAD-SNAPSHOT.20261228031839855" (scripts/pack-build.js),
 * and a Git checkout "3f2a1bc-dev 2026-12-28".
 */
function getVersionLabel(string $version): string
{
    $languageService = LanguageService::getInstance();
    if (preg_match('/^\d+\.\d+\.\d+$/', $version) === 1) {
        return sprintf($languageService->translate('admin_version'), $version);
    }
    if (preg_match('/^(\d+\.\d+\.\d+)\D/', $version, $matches) === 1) {
        return sprintf($languageService->translate('admin_test_build_of'), $matches[1]);
    }

    return $languageService->translate('admin_test_build');
}

/** The version, with the full text in a small window when the short one leaves something out */
function getVersionInfo(): string
{
    $version = ApplicationService::getInstance()->getVersion();
    $label = htmlspecialchars(getVersionLabel($version), ENT_QUOTES);
    if (preg_match('/^\d+\.\d+\.\d+$/', $version) === 1) {
        return '<p class="adminVersion">' . $label . '</p>';
    }

    // The narrow and the wide header of the admin panel show it both.
    static $count = 0;
    $id = 'admin-version-' . ++$count;
    $version = htmlspecialchars($version, ENT_QUOTES);

    return '<button type="button" class="adminVersion" popovertarget="' . $id . '" title="' . $version . '">' . $label . '</button>
        <div id="' . $id . '" class="adminVersion-full" popover><strong>' . $label . '</strong>' . $version . '</div>';
}

/** The logo in its own colors. It needs a white background. */
function getAdminLogo(): string
{
    return '<img class="adminLogo" src="' . AssetService::getInstance()->getUrl('resources/img/brand/logo.png') . '" width="858" height="534" alt="' . htmlspecialchars(ApplicationService::getInstance()->getTitle(), ENT_QUOTES) . '">';
}

/**
 * Header of the pages without a menu at the side.
 *
 * @param string $more Buttons for the right side as HTML
 */
function getAdminBar(string $title, string $backUrl = '', string $backLabel = '', string $more = ''): string
{
    $back = $backUrl === '' ? '' : '<a class="qr-button qr-button--plain" href="' . htmlspecialchars($backUrl, ENT_QUOTES) . '"><i class="fa fa-arrow-left" aria-hidden="true"></i> ' . htmlspecialchars(ucfirst($backLabel), ENT_QUOTES) . '</a>';
    $heading = $title === '' ? '' : '<h1>' . htmlspecialchars($title, ENT_QUOTES) . '</h1>';

    return '<header class="qr-setup__bar">
        <div class="qr-setup__start">' . getAdminLogo() . $back . '</div>
        ' . $heading . '
        <div class="qr-setup__end">' . getVersionInfo() . $more . '</div>
    </header>';
}
