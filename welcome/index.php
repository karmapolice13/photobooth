<?php

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\HealthCheck;
use Photobooth\Service\ApplicationService;
use Photobooth\Utility\PathUtility;

$pageTitle = 'Welcome to ' . ApplicationService::getInstance()->getTitle();
$remoteBuzzer = false;
$photoswipe = false;

include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

?>

<div class="qr-setup">
    <?= getAdminBar('Welcome to your booth') ?>
    <main class="qr-setup__main">
        <div class="max-w-4xl mx-auto grid gap-4">
            <div class="qr-card">
                    <div>
                        <p>This is the <strong>Sulyap Talâ</strong> booth. It runs on this computer and works without the internet.</p>
                        <p class="mt-2">
                            The <a class="underline hover:text-brand-1" href="<?=PathUtility::getPublicPath('faq');?>" target="_blank" rel="noopener noreferrer">guide</a>
                            explains how to use the booth every day, and what to do when something is wrong.
                        </p>
                        <p class="mt-2">
                            It is based on the open source software Photobooth by Andre Rinas, Andreas Blaesius, and the community (MIT license).
                        </p>
                        <h3 class="mb-2 mt-4">Here are some basic information for you:</h3>
                        <p class="mb-2">
                            <b class="flex mb-1">Location of your Photobooth installation:</b>
                            <code class="break-all"><?=PathUtility::getRootPath()?></code><br>
                            <i class="text-xs text-gray-500">All files and folders inside this path belong to the web server.</i>
                        </p>
                        <p class="mb-3">
                            <b class="flex mb-1">Images can be found at:</b>
                            <code class="break-all"><?=FolderEnum::IMAGES->absolute()?></code>
                        </p>
                        <p class="mb-3">
                            <b class="flex mb-1">Databases are placed at:</b>
                            <code class="break-all"><?=FolderEnum::DATA->absolute()?></code>
                        </p>
                        <p>
                            <b class="flex mb-1">Add your own files (e.g. background images, frames, overrides.css) inside:</b>
                            <code class="break-all"><?=PathUtility::getAbsolutePath('private')?></code><br>
                            <i class="text-xs text-gray-500">All files and folders inside this path will be ignored on git and won't cause trouble while updating Photobooth.</i>
                        </p>
                        <p class="mt-4">
                            You can change the settings and look of Photobooth using the Admin panel at
                            <code class="break-all"><a class="hover:text-brand-1" href="<?=PathUtility::getPublicPath('admin');?>" target="_blank" rel="noopener noreferrer"><?=PathUtility::getPublicPath('admin');?></a></code>.
                        </p>
                        <p class="mt-1">
                            A standalone gallery can be found at
                            <code class="break-all"><a class="hover:text-brand-1" href="<?=PathUtility::getPublicPath('gallery');?>" target="_blank" rel="noopener noreferrer"><?=PathUtility::getPublicPath('gallery');?></a></code>.
                        </p>
                        <p class="mt-1">
                            A standalone slideshow can be found at
                            <code class="break-all"><a class="hover:text-brand-1" href="<?=PathUtility::getPublicPath('slideshow');?>" target="_blank" rel="noopener noreferrer"><?=PathUtility::getPublicPath('slideshow');?></a></code>.
                        </p>
                    </div>
            </div>

            <div class="qr-card qr-card--warning text-sm">
                    <h2>Security advice</h2>
                    <p>
                    Photobooth is not hardened against any kind of <i>targeted</i> attacks.<br>
                    It uses user defined commands for tasks like taking photos and is allowed to replace its own files for easy updating.<br>
                    Because of this it's not advised to operate Photobooth in an untrusted network and<br>
                    <b>you should absolutely not make Photobooth accessible through the internet without heavy modifications!</b></p>
            </div>

            <div class="qr-card">
                    <p class="text-center">Thanks for the reading!</p>
<?php
$healthCheck = new HealthCheck();
if ($healthCheck->healthStatus) {
    echo '<div class="w-full max-w-md p-5 mx-auto mt-2">';
    echo getMenuBtn(PathUtility::getPublicPath(''), 'enjoyPhotobooth', '');
    echo '</div>';
}
echo $healthCheck->renderReport();
?>
            </div>
        </div>
    </main>
</div>

    <?php
    if ($healthCheck->healthStatus) {
        if (!is_file('.skip_welcome')) {
            touch('.skip_welcome');
        }

    }
include PathUtility::getAbsolutePath('template/components/main.footer.php');
?>

</body>
</html>
