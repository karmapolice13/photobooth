<?php

/**
 * Menu at the side of the admin panel, the manual, and the debug panel.
 *
 * @var string $sidebarHeadline
 * @var string|null $sidebarItems Entries of the debug panel instead of the sections of the settings
 */

use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$openMenu = htmlspecialchars($languageService->translate('admin_menu_open'), ENT_QUOTES);
$closeMenu = htmlspecialchars($languageService->translate('close'), ENT_QUOTES);
$sidebarPages = '';

if (isset($sidebarItems)) {
    $backUrl = PathUtility::getPublicPath('admin');
    $backLabel = $languageService->translate('admin_panel');
    $backIcon = 'fa-arrow-left';
} else {
    $backUrl = PathUtility::getPublicPath('login');
    $backLabel = $languageService->translate('menu');
    $backIcon = 'fa-home';

    include PathUtility::getAbsolutePath('admin/components/navItem.php');
    foreach (['template:title' => 'templates', 'strips:title' => 'strips', 'screens:title' => 'screens', 'events_title' => 'events', 'print_alignment:title' => 'print', 'qr_download:title' => 'download', 'cash:title' => 'cash', 'summary:title' => 'summary', 'cleanup:title' => 'cleanup', 'backup:title' => 'backup', 'activity:title' => 'activity'] as $label => $folder) {
        $sidebarPages .= getNavLink($label, PathUtility::getPublicPath('admin/' . $folder), $folder);
    }
    $sidebarItems = '';
    foreach ($configsetup as $section => $fields) {
        $sidebarItems .= getNavItem($section, isElementHidden('adminnavlistelement', $fields));
    }
}
$backLabel = htmlspecialchars($backLabel, ENT_QUOTES);
$t = static fn (string $id): string => htmlspecialchars($languageService->translate($id), ENT_QUOTES);
// A heading that folds the list below it. navi.js remembers it on this computer.
$getHeading = static fn (string $id, string $label): string => '<h2 class="adminMenu-title"><button type="button" class="adminMenu-toggle" aria-expanded="true" aria-controls="' . $id . '"><span>' . $t($label) . '</span><i class="fa fa-chevron-down" aria-hidden="true"></i></button></h2>';
?>

<header class="flex md:hidden shrink-0 items-center gap-3 px-3 py-2 bg-white border-b border-gray-200">
    <?=getAdminLogo()?>
    <span id="activeTabLabel" class="flex-1 min-w-0 font-bold text-brand-1"><?=$sidebarHeadline?></span>
    <?php if ($sidebarPages !== ''): ?>
        <button type="button" id="admin-search-open" class="qr-button qr-button--plain qr-button--round" aria-label="<?=$t('admin_search')?>" title="<?=$t('admin_search')?>"><i class="fa fa-search" aria-hidden="true"></i></button>
    <?php endif; ?>
    <button type="button" class="qr-button qr-button--plain qr-button--round" onclick="toggleAdminNavi()" aria-label="<?=$openMenu?>" title="<?=$openMenu?>"><i class="fa fa-bars" aria-hidden="true"></i></button>
</header>

<div class="adminNavi hidden md:!hidden w-full h-full z-40 fixed top-0 left-0 bg-black/55 cursor-pointer [&.isActive]:flex" onclick="toggleAdminNavi();"></div>
<nav class="adminNavi adminSide hidden [&.isActive]:flex z-50 flex-col shrink-0 bg-white h-full w-72 max-w-3/4 fixed top-0 right-0 md:flex md:static md:border-r border-gray-200" aria-label="<?=$sidebarHeadline?>">
    <div class="shrink-0 px-4 pt-4 pb-3 border-b border-gray-200">
        <div class="flex items-center gap-2">
            <?=getAdminLogo()?>
            <a href="<?=$backUrl?>" class="qr-button qr-button--plain qr-button--round ml-auto" aria-label="<?=$backLabel?>" title="<?=$backLabel?>"><i class="fa <?=$backIcon?>" aria-hidden="true"></i></a>
            <button type="button" class="qr-button qr-button--plain qr-button--round md:hidden" onclick="toggleAdminNavi()" aria-label="<?=$closeMenu?>" title="<?=$closeMenu?>"><i class="fa fa-close" aria-hidden="true"></i></button>
        </div>
        <h1 class="mt-3 text-brand-1 font-bold"><?=$sidebarHeadline?></h1>
        <?=getVersionInfo()?>
        <?php if ($sidebarPages !== ''): ?>
            <div class="adminSearch" id="admin-search" role="search"
                 data-page="<?=$t('admin_search_page')?>"
                 data-section="<?=$t('admin_search_section')?>"
                 data-one="<?=$t('admin_search_one')?>"
                 data-many="<?=$t('admin_search_many')?>"
                 data-view="<?=$t('admin_search_view')?>"
                 data-experimental="<?=$t('admin_search_experimental')?>">
                <i class="fa fa-search" aria-hidden="true"></i>
                <input type="text" class="adminField" inputmode="search" enterkeyhint="go" autocomplete="off" autocapitalize="off" spellcheck="false"
                       role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="admin-search-results"
                       aria-keyshortcuts="Control+K /" title="Ctrl+K" aria-label="<?=$t('admin_search')?>" placeholder="<?=$t('admin_search')?>">
                <button type="button" aria-label="<?=$t('admin_search_clear')?>" title="<?=$t('admin_search_clear')?>" hidden><i class="fa fa-close" aria-hidden="true"></i></button>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($sidebarPages !== ''): ?>
        <p class="qr-hidden" id="admin-search-status" role="status"></p>
        <ul class="adminSearch-results" id="admin-search-results" role="listbox" aria-label="<?=$t('admin_search')?>" hidden></ul>
        <p class="adminSearch-empty" id="admin-search-empty" hidden><?=$t('admin_search_empty')?></p>
    <?php endif; ?>
    <div class="adminSide-menu" id="admin-menu">
        <?php if ($sidebarPages !== ''): ?>
            <div class="adminSide-pages">
                <?=$getHeading('admin-menu-tools', 'admin_menu_tools')?>
                <ul class="adminMenu adminMenu--pages" id="admin-menu-tools"><?=$sidebarPages?></ul>
            </div>
            <?=$getHeading('admin-menu-settings', 'admin_menu_settings')?>
        <?php endif; ?>
        <ul class="adminMenu" id="admin-menu-settings"><?=$sidebarItems?></ul>
    </div>
</nav>
