<?php

use Photobooth\Service\ConfigurationService;
use Photobooth\Service\EventService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

// On pages that save settings of the shop. $config is the shop there, so it does not know the event.
if (isset(ConfigurationService::getInstance()->getConfiguration()[EventService::SECTION])) {
    $languageService = LanguageService::getInstance();
    echo '<div class="event-notice" role="note">
        <i class="fa fa-calendar-day" aria-hidden="true"></i>
        <p>' . htmlspecialchars($languageService->translate('event_notice_text'), ENT_QUOTES) . '</p>
        <a href="' . PathUtility::getPublicPath('admin/events/') . '">' . htmlspecialchars($languageService->translate('event_notice_link'), ENT_QUOTES) . '</a>
    </div>';
}
