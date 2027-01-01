<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\CashException;
use Photobooth\Image;
use Photobooth\PhotoboothCapture;
use Photobooth\Service\CaptureResultService;
use Photobooth\Service\CashService;
use Photobooth\Service\DailySummaryService;
use Photobooth\Service\EventCountService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\UnfinishedStripService;
use Photobooth\Utility\DiskSpace;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;

header('Content-Type: application/json');

checkCsrfOrFail($_POST);
$printSession = PrintManagerService::getSessionKey();
// Other requests of the booth must not wait for the camera.
session_write_close();

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

try {
    if (!isset($_POST['style'])) {
        throw new \Exception('No style provided');
    }

    $unfinishedStrip = UnfinishedStripService::forBooth($config, $_SERVER);

    if (isset($_POST['collageLimit'])) {
        $config['collage']['limit'] = $_POST['collageLimit'];
    }

    $capture = static function () use ($config, $logger, $unfinishedStrip, $printSession): array {
        $isNew = false;
        if (!empty($_POST['file']) && preg_match('/^(?:event-[0-9a-f]{8}_)?[a-z0-9_]+\.(?:jpg|mp4)$/D', $_POST['file'])) {
            $file = $_POST['file'];
        } else {
            $isNew = true;
            $file = Image::createUniqueFilename(
                $config['picture']['naming'],
                $_POST['style'] === 'video' ? '.mp4' : '.jpg',
                $config['database']['file'] != 'db' ? $config['database']['file'] . '_' : ''
            );
        }

        if ($isNew) {
            if (CashService::isOn($config)) {
                CashService::checkBooth($_SERVER);
                $prints = PrintManagerService::getInstance();
                if ((new CashService($config))->startVisit($printSession, $prints->getSessionCount($printSession))) {
                    $prints->endSession($printSession);
                }
            }
            // The next guests have begun, so nobody continues the last strip.
            $unfinishedStrip?->discard();
        }

        // A late photo must not change a collage while it is made or taken again.
        $photoLock = FileLock::acquireForPhoto($file);

        $filename_tmp = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $file;
        if (file_exists($filename_tmp)) {
            $random = $_POST['style'] === 'video' ? Image::createNewFilename('random', '.mp4') : Image::createNewFilename('random');
            // Also this photo belongs to the event.
            $event = EventList::getIdOfFile($file);
            $filename_random = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . ($event === null ? '' : EventList::getPrefix($event)) . $random;
            rename($filename_tmp, $filename_random);
        }

        $captureHandler = new PhotoboothCapture();
        $captureHandler->debugLevel = $config['dev']['loglevel'];
        $captureHandler->fileName = $file;
        $captureHandler->tmpFile = $filename_tmp;

        switch ($_POST['style']) {
            case 'photo':
                $captureHandler->style = 'image';
                break;
            case 'collage':
                if (!is_numeric($_POST['collageNumber'])) {
                    throw new \Exception('No or invalid collage number provided.');
                }

                // The first photo decides on the design. The page only names it, and the number of photos comes from here.
                $design = StripDesignService::getInstance()->forStrip($file, $_POST['stripDesign'] ?? null, $isNew);
                if ($design !== null) {
                    $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
                    $captureHandler->stripDesign = $design['id'];
                } elseif (($_POST['stripDesign'] ?? '') !== '') {
                    // The page expected a design that is gone, so its number of photos does not count either.
                    $config['collage']['limit'] = Collage::calculateLimit($config['collage'], $logger)['limit'];
                }

                $number = $_POST['collageNumber'] + 0;

                if ($number < 0 || $number >= $config['collage']['limit']) {
                    throw new \Exception('Collage consists only of ' . $config['collage']['limit'] . ' pictures');
                }

                $captureHandler->collageSubFile = substr($file, 0, -4) . '-' . $number . '.jpg';
                $captureHandler->tmpFile = substr($filename_tmp, 0, -4) . '-' . $number . '.jpg';
                $captureHandler->style = 'collage';
                $captureHandler->collageNumber = intval($number);
                $captureHandler->collageLimit = $config['collage']['limit'];
                break;
            case 'custom':
                $captureHandler->style = 'image';
                break;
            case 'video':
                $captureHandler->style = 'video';
                break;
            default:
                throw new \Exception('Invalid style provided.');
        }

        if ($_POST['style'] === 'video') {
            $captureHandler->captureCmd = $config['commands']['take_video'];
            $captureHandler->captureWithCmd();
        } elseif ($config['dev']['demo_images']) {
            $captureHandler->captureDemo();
        } elseif ($config['preview']['mode'] === 'device_cam' && $config['preview']['camTakesPic']) {
            if (!isset($_POST['canvasimg'])) {
                throw new \Exception('No canvas data provided!');
            }
            $captureHandler->flipImage = $config['preview']['flip'];
            $captureHandler->captureCanvas($_POST['canvasimg']);
        } else {
            if ($_POST['style'] === 'custom') {
                $captureHandler->captureCmd = $config['commands']['take_custom'];
            } elseif ($_POST['style'] === 'collage' && !empty($config['commands']['take_collage'])) {
                $captureHandler->captureCmd = $config['commands']['take_collage'];
            } else {
                $captureHandler->captureCmd = $config['commands']['take_picture'];
            }
            if ($_POST['style'] === 'collage' && is_file($captureHandler->tmpFile)) {
                // Retake: camera tools may refuse to replace a photo.
                unlink($captureHandler->tmpFile);
            }
            $captureHandler->captureWithCmd();
        }

        if ($_POST['style'] === 'collage') {
            // The page may delete the old photo before a retake, so its file does not tell. A repeated capture ID never gets here.
            $captures = new CaptureResultService();
            if ($captures->isDone('shot', $captureHandler->collageSubFile)) {
                (new DailySummaryService())->addRetake();
                $event = EventList::getIdOfFile($file);
                if ($event !== null) {
                    (new EventCountService())->addRetake($event);
                }
            } else {
                $captures->markDone('shot', $captureHandler->collageSubFile);
            }
            $unfinishedStrip?->addPhoto($file, $captureHandler->collageNumber, $captureHandler->tmpFile, $isNew, [
                'design' => $design ?? null,
                'layout' => $_POST['collageLayout'] ?? null,
                'shots' => (int) $captureHandler->collageLimit,
                'session' => $printSession,
            ]);
        }

        SeasonLookService::getInstance()->rememberVisit($config, $_SERVER);

        return $captureHandler->returnData();
    };

    // A repeated capture ID returns the first result instead of taking another photo
    $captureId = $_POST['captureId'] ?? '';
    if (!is_string($captureId)) {
        throw new \Exception('Invalid capture ID.');
    }
    $result = $captureId === '' ? $capture() : (new CaptureResultService())->run($captureId, $capture);

    // send image to frontend
    echo json_encode($result);
    exit();
} catch (\Exception $e) {
    $data = $e instanceof CashException ? ['error' => $e->getMessage(), 'reason' => $e->reason] : DiskSpace::describeError($e->getMessage(), DiskSpace::getStatus());
    $logger->error($e->getMessage(), $data);
    echo json_encode($data);
    exit();
}
