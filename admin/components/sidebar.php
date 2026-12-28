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
    foreach (['strips' => 'strips', 'screens' => 'screens', 'qr_download' => 'download', 'summary' => 'summary'] as $label => $folder) {
        $sidebarPages .= getNavLink($label . ':title', PathUtility::getPublicPath('admin/' . $folder));
    }
    $sidebarItems = '';
    foreach ($configsetup as $section => $fields) {
        $sidebarItems .= getNavItem($section, isElementHidden('adminnavlistelement', $fields));
    }
}
$backLabel = htmlspecialchars($backLabel, ENT_QUOTES);
?>

<header class="flex md:hidden shrink-0 items-center gap-3 px-3 py-2 bg-white border-b border-gray-200">
    <?=getAdminLogo()?>
    <span id="activeTabLabel" class="flex-1 min-w-0 font-bold text-brand-1"><?=$sidebarHeadline?></span>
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
    </div>
    <div class="flex-1 min-h-0 overflow-x-hidden overflow-y-auto">
        <?php if ($sidebarPages !== ''): ?>
            <ul class="adminMenu adminMenu--pages"><?=$sidebarPages?></ul>
        <?php endif; ?>
        <ul class="adminMenu"><?=$sidebarItems?></ul>
    </div>
</nav>
