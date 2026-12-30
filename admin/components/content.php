<?php

use Photobooth\Utility\AdminInput;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;

$languageService = LanguageService::getInstance();
?>
<form class="w-full h-full flex flex-col" autocomplete="off"
      data-loading="<?=htmlspecialchars($languageService->translate('configuration_loading'))?>"
      data-saving="<?=htmlspecialchars($languageService->translate('saving'))?>"
      data-save-error="<?=htmlspecialchars($languageService->translate('saveerror'))?>"
      data-changed-one="<?=htmlspecialchars($languageService->translate('admin_changed_one'))?>"
      data-changed-many="<?=htmlspecialchars($languageService->translate('admin_changed_many'))?>"
      data-revert="<?=htmlspecialchars($languageService->translate('admin_revert'))?>">
    <input type="hidden" name="configuration_revision" value="<?=htmlspecialchars(ConfigurationService::getInstance()->getConfigurationRevision())?>">
    <input type="hidden" name="theme_caption_settings" value="">
    <?php include PathUtility::getAbsolutePath('admin/components/eventNotice.php'); ?>
    <?php include PathUtility::getAbsolutePath('admin/components/diskNotice.php'); ?>
    <?php include PathUtility::getAbsolutePath('admin/components/backupNotice.php'); ?>
    <div class="adminContent w-full min-h-0 flex flex-1 flex-col pb-4 overflow-x-hidden overflow-y-auto">
        <div class="adminSettings">
            <button type="button" class="adminHelpSwitch qr-switch" id="admin-help-switch" role="switch" aria-checked="true">
                <span><?=htmlspecialchars($languageService->translate('admin_help_show'))?></span>
                <span class="qr-switch__track"></span>
            </button>
            <?php include PathUtility::getAbsolutePath('admin/components/_getSettings.php'); ?>
        </div>
    </div>

    <div class="adminMessage mb-3 mx-4 lg:mx-6" id="admin-message" role="alert" tabindex="-1" hidden>
        <p></p>
        <button type="button" aria-label="<?=htmlspecialchars($languageService->translate('close'))?>"><i class="fa fa-times" aria-hidden="true"></i></button>
    </div>

    <div class="shrink-0 px-4 lg:px-6 py-3 bg-white border-t border-gray-200 flex flex-wrap items-center justify-end gap-x-3 gap-y-2">
        <p class="adminChanges" id="admin-changes" role="status"></p>
        <button type="button" id="discard-admin-btn" class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?>">
            <?=htmlspecialchars($languageService->translate('configuration_discard_changes'))?>
        </button>
        <div class="w-36 sm:w-44">
            <?php echo AdminInput::renderCta('save', 'save-admin-btn'); ?>
        </div>
    </div>
</form>
