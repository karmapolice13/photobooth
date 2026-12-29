<?php

require_once '../lib/boot.php';

use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;

$languageService = LanguageService::getInstance();
$languageService->setForWholePrints(StripDesignService::getInstance()->hasWholePrints());
header('Content-Type: application/json');
echo json_encode($languageService->all());

exit();
