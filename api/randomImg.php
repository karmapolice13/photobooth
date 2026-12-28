<?php

use Photobooth\Service\LoggerService;
use Photobooth\Utility\ImageUtility;

require_once '../lib/boot.php';

// RANDOM FRAME/BACKGROUND/...
//
// This "script" allows to randomize images,
// backgrounds, canvas, frames, etc. so
// pictures taken are "funnier" and an element
// of "surprise".

$directory = $_GET['dir'] ?? '';

try {
    $filename = ImageUtility::getRandomImageFromPath(is_string($directory) ? $directory : '');
} catch (\Exception $exception) {
    LoggerService::getInstance()->getLogger('main')->error('No random image.', ['error' => $exception->getMessage()]);
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $exception->getMessage();
    exit();
}
$file_extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

switch ($file_extension) {
    case 'gif':
        $ctype = 'image/gif';
        break;
    case 'png':
        $ctype = 'image/png';
        break;
    case 'jpeg':
    case 'jpg':
        $ctype = 'image/jpeg';
        break;
    case 'svg':
        $ctype = 'image/svg+xml';
        break;
    default:
        throw new \Exception('Unsupported file extension: ' . $file_extension);
}

header('Content-type: ' . $ctype);
readfile($filename);
