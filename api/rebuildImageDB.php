<?php

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\DatabaseManagerService;

header('Content-Type: application/json');

checkCsrfOrFail($_GET);

// The list of the shop, and that of the event while one runs
$database = DatabaseManagerService::getInstance();
$shop = DatabaseManagerService::forShop();
$result = $shop->rebuildDB();
if ($result === 'success' && $database->databaseFile !== $shop->databaseFile) {
    $result = $database->rebuildDB();
}
echo json_encode($result);
exit();
