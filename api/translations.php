<?php

require_once '../lib/boot.php';

use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;

// Only the session has to be ready. The page asks for its sounds at the same time and would wait for the lock.
session_write_close();

$languageService = LanguageService::getInstance();
$languageService->setForWholePrints(StripDesignService::getInstance()->hasWholePrints());
header('Content-Type: application/json');
echo json_encode(($_GET['for'] ?? '') === 'guests' ? $languageService->forGuests() : $languageService->all());

exit();
