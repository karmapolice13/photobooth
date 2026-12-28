<?php

use Photobooth\Service\LanguageService;

function getToast()
{
    $languageService = LanguageService::getInstance();
    $transition = 'slideInRight';
    $scheme = '
        bg-white
        [&.isSuccess]:bg-green-700 [&.isSuccess]:font-bold [&.isSuccess]:text-white
        [&.isError]:bg-red-700 [&.isError]:font-bold [&.isError]:text-white
        [&.isWarning]:bg-amber-700 [&.isWarning]:font-bold [&.isWarning]:text-white
    ';

    return '
        <div role="status" class="adminToast hidden [&.isActive]:flex w-80 max-w-[calc(100vw-20px)] p-4 rounded-md shadow-md top-2 right-2 z-50 fixed whitespace-pre-line ' . $scheme . ' ' . $transition . '">
            <div class="flex items-start min-w-0">
                <div class="adminToast-icon fa fa-check mr-3 mt-1 text-white"></div>
                <div class="headline min-w-0 break-words">' . $languageService->translate('success') . '</div>
            </div>
        </div>
    ';
}
