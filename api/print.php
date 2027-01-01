<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\Image;
use Photobooth\Processor\PrintProcessor;
use Photobooth\Service\CashService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\StaffAccessService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintSheetUtility;
use Photobooth\Utility\QrLinkUtility;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));
$session         = $_SESSION;
$csrfKey         = 'csrf';
$csrfToken       = $_SESSION[$csrfKey] ?? '';
$rateLimitWindow = 60;
$rateLimitMax    = 10;
$processor = null;
$data = [];
$printManager = PrintManagerService::getInstance();

// Tells the page why a print is refused, and how many copies are still possible.
$refuseOverLimit = static function (array $usage, int $copies) use ($config, &$data): void {
    if ($usage['remaining'] === null || $copies <= $usage['remaining']) {
        return;
    }
    $data = ['reason' => $usage['reason'], 'remaining' => $usage['remaining'], 'count' => $usage['count']];
    if ($usage['locked']) {
        $data['locked'] = true;
        throw new \Exception($config['print']['limit_msg']);
    }
    throw new \Exception('Unable to print ' . $copies . ' copies');
};

try {
    $incomingToken = $_GET[$csrfKey] ?? '';
    if (!hash_equals((string)$csrfToken, (string)$incomingToken)) {
        throw new \Exception('Invalid CSRF token');
    }

    // Simple per-session rate limit for print requests
    $now = time();
    if (!isset($_SESSION['print']) || !is_array($_SESSION['print'])) {
        $_SESSION['print'] = ['count' => 0, 'window' => $now];
    }
    if (($now - ($_SESSION['print']['window'] ?? 0)) > $rateLimitWindow) {
        $_SESSION['print'] = ['count' => 0, 'window' => $now];
    }
    if (($_SESSION['print']['count'] ?? 0) >= $rateLimitMax) {
        throw new \Exception('Rate limit exceeded, please wait a moment and retry');
    }

    if (empty($_GET['filename'])) {
        throw new \Exception('No file provided!');
    }

    $imageHandler = new Image();
    $imageHandler->debugLevel = $config['dev']['loglevel'];
    $vars['randomName'] = $imageHandler->createNewFilename('random');
    $vars['fileName'] = basename($_GET['filename']);
    if ($vars['fileName'] === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $vars['fileName'])) {
        throw new \Exception('Invalid filename provided.');
    }
    $vars['copies'] = max(1, (int) ($_GET['copies'] ?? 1));
    $vars['uniqueName'] = substr($vars['fileName'], 0, -4) . '-' . $vars['randomName'];
    $vars['sourceFile'] = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $vars['fileName'];
    $vars['printFile'] = FolderEnum::PRINT->absolute() . DIRECTORY_SEPARATOR . $vars['uniqueName'];

    // exit with error if file does not exist
    if (!file_exists($vars['sourceFile'])) {
        throw new \Exception('File ' . $vars['fileName'] . ' not found.');
    }

    // Guests get all prints that they paid with one tap. A print command may only know single prints.
    $maxCopies = CashService::isOn($config) && $config['print']['method'] === 'browser' ? max($config['print']['max_multi'], $config['cash']['max_prints']) : $config['print']['max_multi'];
    if ($vars['copies'] > $maxCopies) {
        $data['reason'] = 'copies';
        throw new \Exception('Unable to print ' . $vars['copies'] . ' copies, the maximum is ' . $maxCopies);
    }

    // The page says who prints, but only an open staff panel makes it a staff print.
    $isStaff = !empty($_GET['staff']) && (new StaffAccessService($config['login']))->isUnlocked();
    $printSession = PrintManagerService::getSessionKey();
    // Asked each time, because guests can put in more money at any moment.
    $getUsage = static fn (): array => $printManager->getUsage(
        $config['print'],
        $isStaff ? null : $printSession,
        CashService::isOn($config) ? (new CashService($config))->getPaidPrints($printSession) : null
    );
    $refuseOverLimit($getUsage(), $vars['copies']);

    // record successful validation for rate limiting
    $_SESSION['print']['count'] = ($_SESSION['print']['count'] ?? 0) + 1;

    // The session is not used below, so photos do not have to wait for the print.
    session_write_close();

    // One print at a time, from the check of the limits until it is counted.
    $printLock = FileLock::acquire(PrintManagerService::LOCK);
    $refuseOverLimit($getUsage(), $vars['copies']);
} catch (\Exception $e) {
    // Handle the exception
    $data += [
        'status' => 'error',
        'error' => $e->getMessage(),
    ];

    $logger->error($e->getMessage());
    echo json_encode($data);
    die();
}

$privatePrintApi = PathUtility::getAbsolutePath('private/api/print.php');
if (is_file($privatePrintApi)) {
    $logger->debug('Using private/api/print.php.');

    try {
        include $privatePrintApi;
    } catch (\Exception $e) {
        $logger->error('Error (private print API): ' . $e->getMessage());
        $data = [
            'status' => 'error',
            'error' => $e->getMessage(),
        ];
        echo json_encode($data);
        die();
    }
}

$printInBrowser = $config['print']['method'] === 'browser';
$isStrip = false;

if (!file_exists($vars['printFile'])) {
    try {
        $source = $imageHandler->createFromImage($vars['sourceFile']);
        if (!$source) {
            throw new \Exception('Invalid image resource');
        }
        if (class_exists('Photobooth\Processor\PrintProcessor')) {
            $processor = new PrintProcessor($imageHandler, $logger, $printManager, $vars, $config);
        }
        $resolveProcessorHook = static function (?object $processor, string $hook): ?\Closure {
            if ($processor === null || !method_exists($processor, $hook) || !is_callable([$processor, $hook])) {
                return null;
            }

            return \Closure::fromCallable([$processor, $hook]);
        };
        $preProcessing = $resolveProcessorHook($processor, 'preProcessing');
        if ($preProcessing !== null) {
            [$imageHandler, $vars, $config, $source] = $preProcessing($imageHandler, $vars, $config, $source);
        }

        // A sheet with two different strips is printed as it is, but it needs the cut as well.
        $isStrip = PrintSheetUtility::isStrip($source) || StripDesignService::getInstance()->isTwoUpSheet($vars['fileName']);

        // rotate image if needed
        if (imagesx($source) > imagesy($source) || $config['print']['no_rotate'] === true) {
            $imageHandler->qrRotate = false;
        } else {
            $source = imagerotate($source, 90, 0);
            $imageHandler->qrRotate = true;
            if (!$source) {
                throw new \Exception('Cannot rotate image resource.');
            }
        }

        if ($config['print']['print_frame']) {
            $imageHandler->framePath = $config['print']['frame'];
            $imageHandler->frameExtend = false;
            $source = $imageHandler->applyFrame($source);
            if (!$source instanceof \GdImage) {
                throw new \Exception('Failed to apply frame to image resource.');
            }
        }

        if ($config['print']['qrcode']) {
            $imageHandler->qrUrl = QrLinkUtility::forPhoto($config, $vars['fileName']);
            if (QrLinkUtility::isLocalOnly($imageHandler->qrUrl)) {
                $logger->warning('Phones cannot open the printed QR code. Set the network address of the booth.', ['url' => $imageHandler->qrUrl]);
            }
            $imageHandler->qrSize = $config['print']['qrSize'];
            $imageHandler->qrMargin = $config['print']['qrMargin'];
            $imageHandler->qrColor = $config['print']['qrBgColor'];
            $imageHandler->qrOffset = $config['print']['qrOffset'];
            $imageHandler->qrPosition = $config['print']['qrPosition'];

            $qrCode = $imageHandler->createQr();
            if (!$qrCode instanceof \GdImage) {
                throw new \Exception('Cannot create QR Code resource.');
            }
            $source = $imageHandler->applyQr($qrCode, $source);
            if (!$source instanceof \GdImage) {
                throw new \Exception('Cannot apply QR Code to image resource.');
            }
            unset($qrCode);
        }

        if ($config['textonprint']['enabled']) {
            $imageHandler->fontSize = $config['textonprint']['font_size'];
            $imageHandler->fontRotation = $config['textonprint']['rotation'];
            $imageHandler->fontLocationX = $config['textonprint']['locationx'];
            $imageHandler->fontLocationY = $config['textonprint']['locationy'];
            $imageHandler->fontColor = $config['textonprint']['font_color'];
            $imageHandler->fontPath = $config['textonprint']['font'];
            $imageHandler->textLine1 = $config['textonprint']['line1'];
            $imageHandler->textLine2 = $config['textonprint']['line2'];
            $imageHandler->textLine3 = $config['textonprint']['line3'];
            $imageHandler->textLineSpacing = $config['textonprint']['linespace'];

            $source = $imageHandler->applyText($source);
            if (!$source instanceof \GdImage) {
                throw new \Exception('Failed to apply text to image resource.');
            }
        }

        // Frame, QR code and text are already on the picture, so both strips get them.
        if ($printInBrowser || $config['print']['format'] === '4x6') {
            $source = PrintSheetUtility::create($source, PrintSheetUtility::getCorrection(
                $config['print'],
                StripDesignService::getInstance()->getPrintCalibration($vars['fileName'])
            ));
        } elseif ($config['print']['crop']) {
            $source = $imageHandler->resizeCropImage($source, $config['print']['crop_width'], $config['print']['crop_height']);
            if (!$source instanceof \GdImage) {
                throw new \Exception('Failed to crop image resource.');
            }
        }

        $postProcessing = $resolveProcessorHook($processor, 'postProcessing');
        if ($postProcessing !== null) {
            [$imageHandler, $vars, $config, $source] = $postProcessing($imageHandler, $vars, $config, $source);
        }
        $imageHandler->jpegQuality = 100;
        if (!$imageHandler->saveJpeg($source, $vars['printFile'])) {
            throw new \Exception('Cannot save print image.');
        }

        // clear cache
        unset($source);
    } catch (\Exception $e) {
        // Try to clear cache
        unset($source);

        $logger->error($e->getMessage());

        $data = [
            'status' => 'error',
            'error' => $e->getMessage(),
        ];
        echo json_encode($data);
        die();
    }
}

// print image
$status = 'ok';

if ($printInBrowser) {
    // The page that asked for the print sends it to the printer
    $vars['copies'] = min($vars['copies'], $maxCopies);
    $data['sheet'] = [
        'url' => FolderEnum::PRINT->public() . '/' . $vars['uniqueName'],
        'copies' => $vars['copies'],
        'id' => $vars['uniqueName'],
    ];
    $cmd = 'browser';
    $output = [];
    $returnValue = 0;
} else {
    try {
        $printCommand = PrintManagerService::getPrintCommand(
            $isStrip && $config['print']['printer_strips'] !== '' ? $config['print']['printer_strips'] : $config['print']['printer'],
            $config['commands']['print']
        );
    } catch (\InvalidArgumentException $e) {
        $logger->error($e->getMessage());
        echo json_encode(['status' => 'error', 'error' => $e->getMessage()]);
        die();
    }

    if ($config['print']['max_multi'] > 1) {
        $cmd = sprintf(
            $printCommand,
            (int) $vars['copies'],
            escapeshellarg($vars['printFile'])
        );
    } else {
        $cmd = sprintf(
            $printCommand,
            escapeshellarg($vars['printFile'])
        );
    }
    $logger->info($cmd);
    $cmd .= ' 2>&1'; //Redirect stderr to stdout, otherwise error messages get lost.

    exec($cmd, $output, $returnValue);
}

if ($returnValue !== 0) {
    $status = 'error';

    switch ($returnValue) {
        case 1:
            $error = 'General error. Check printer status or file path.';
            break;
        case 2:
            $error = 'Misuse of command. Possibly wrong syntax or options.';
            break;
        case 126:
            $error = 'Command invoked cannot execute. Check permissions.';
            break;
        case 127:
            $error = "Command not found. Check if 'lp' is installed and in PATH.";
            break;
        case 238:
            $status = 'queued';
            $error = 'Image added to print queue.';
            break;
        default:
            $error = "Unknown error (exit code $returnValue).";
    }

    $logger->error($error);
    $data['error'] = $error;
}

$outputMessage = implode("\n", (array) ($output));
if (trim($outputMessage) === '') {
    $outputMessage = '(no output)';
}

$logger->debug('Print command: ' . $cmd);
$logger->debug('Print command output: ' . $outputMessage);
$logger->debug('Return value: ' . $returnValue);

if ($status === 'ok') {
    if (!$printManager->recordPrint($vars['fileName'], $vars['uniqueName'], $vars['copies'], (int) $config['print']['limit'], $printSession, !$isStaff)) {
        $logger->error('Error counting the print ' . $vars['uniqueName']);
    }
    if ($config['print']['limit'] > 0 && $printManager->isPrintLocked()) {
        $status = 'locking';
    }
}

$usage = $getUsage();
$data['status'] = $status;
$data['count'] = $usage['count'];
$data['remaining'] = $usage['remaining'];
$data['reason'] = $usage['reason'];

$logger->debug('data', $data);
echo json_encode($data);
exit();
