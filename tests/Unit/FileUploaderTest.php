<?php

namespace Photobooth\Tests\Unit;

use Photobooth\FileUploader;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class FileUploaderTest extends TestCase
{
    public function testSameNamedUploadsUseTheirOwnSizeAndContents(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-upload-' . bin2hex(random_bytes(6));
        $folder = $root . '/data/tmp';
        $input = $root . '/incoming';
        self::assertTrue(mkdir($folder, 0700, true));
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $contents = 'This file contains plain text.';
            self::assertSame(strlen($contents), file_put_contents($input, $contents));
            $uploader = new FileUploader('data/tmp', [
                'name' => ['photo.jpg', 'photo.jpg'],
                'error' => [UPLOAD_ERR_NO_FILE, UPLOAD_ERR_OK],
                'tmp_name' => ['', $input],
                'type' => ['', 'image/jpeg'],
                'size' => [0, strlen($contents)],
            ], new NamedLogger('file-uploader-test', 0));

            $result = $uploader->uploadFiles();

            self::assertFalse($result['success']);
            self::assertSame(['photo.jpg' => 'upload_wrong_content'], $result['failedFiles']);
        } finally {
            PathUtility::$rootPathCache = $previousRoot;
            if (is_file($input)) {
                unlink($input);
            }
            rmdir($folder);
            rmdir($root . '/data');
            rmdir($root);
        }
    }

    private const MP4 = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom\0\0\0\x08free";

    /**
     * Upload into an empty folder of a temporary installation.
     *
     * @param array<int, array{0: string, 1: string, 2?: int}> $files Name, content, and error of each file
     * @return array{array<string, mixed>, array<string, string>} The response, and the files in the folder
     */
    private function upload(string $folder, array $files): array
    {
        $previousRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-upload-' . bin2hex(random_bytes(6));
        mkdir($root . '/' . $folder, 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        $upload = ['name' => [], 'error' => [], 'tmp_name' => [], 'size' => []];
        foreach ($files as $index => $file) {
            $upload['name'][] = $file[0];
            $upload['error'][] = $file[2] ?? UPLOAD_ERR_OK;
            $upload['tmp_name'][] = $root . '/incoming-' . $index;
            $upload['size'][] = strlen($file[1]);
            file_put_contents($root . '/incoming-' . $index, $file[1]);
        }

        try {
            // PHP only moves files of a real request.
            $uploader = new class ($folder, $upload, new NamedLogger('file-uploader-test', 0)) extends FileUploader {
                protected function moveFile(string $fileTmpName, string $filePath): bool
                {
                    return rename($fileTmpName, $filePath);
                }
            };
            $result = $uploader->uploadFiles();
            $saved = [];
            foreach (array_diff(scandir($root . '/' . $folder) ?: [], ['.', '..']) as $name) {
                $saved[$name] = (string) file_get_contents($root . '/' . $folder . '/' . $name);
            }

            return [$result, $saved];
        } finally {
            PathUtility::$rootPathCache = $previousRoot;
            (new Filesystem())->remove($root);
        }
    }

    private static function png(int $color): string
    {
        $image = imagecreatetruecolor(2, 2);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function fileNames(): array
    {
        return [
            'spaces and brackets' => ['photo (1).png', 'photo_1.png'],
            'accent' => ['Pasko ñ.png', 'Pasko_n.png'],
            'accent as two characters' => ["Pasko n\u{0303}.png", 'Pasko_n.png'],
            'no letters to keep' => ['日本.png', 'file.png'],
            'capital extension' => ['IMG-0001.PNG', 'IMG-0001.png'],
            'second extension' => ['photo.php.png', 'photo_php.png'],
            'path' => ['..\\..\\config\\photo.png', 'photo.png'],
            'hidden file' => ['.png', 'file.png'],
            'name that Windows reserves' => ['con.png', 'file_con.png'],
            'long name' => [str_repeat('a', 300) . '.png', str_repeat('a', 100) . '.png'],
        ];
    }

    #[DataProvider('fileNames')]
    public function testFilesGetASafeName(string $name, string $expected): void
    {
        [$result, $saved] = $this->upload('private/screensavers', [[$name, self::png(1)]]);

        self::assertTrue($result['success'], (string) json_encode($result));
        self::assertSame([$expected], $result['uploadedFiles']);
        self::assertSame([$expected => self::png(1)], $saved);
    }

    public function testExistingFilesAreNeverReplaced(): void
    {
        [$result, $saved] = $this->upload('private/screensavers', [
            ['photo (1).png', self::png(1)],
            ['photo [1].png', self::png(2)],
            ['photo {1}.png', self::png(2)],
        ]);

        self::assertSame(['photo_1.png', 'photo_1-2.png'], $result['uploadedFiles']);
        self::assertSame(['photo {1}.png' => 'upload_file_already_exists'], $result['failedFiles']);
        self::assertSame(self::png(1), $saved['photo_1.png']);
        self::assertSame(self::png(2), $saved['photo_1-2.png']);
        self::assertCount(2, $saved);
    }

    public function testVideosAndFontsAreAcceptedWhereTheyAreChosen(): void
    {
        $font = (string) file_get_contents((glob(dirname(__DIR__, 2) . '/resources/fonts/*.ttf') ?: [''])[0]);

        self::assertSame(['my_clip.mp4'], $this->upload('private/screensavers', [['my clip.mp4', self::MP4]])[0]['uploadedFiles']);
        self::assertSame(['clip.mp4'], $this->upload('private/videos/background', [['clip.mp4', self::MP4]])[0]['uploadedFiles']);
        self::assertSame(['My_Font.ttf'], $this->upload('private/fonts', [['My Font.ttf', $font]])[0]['uploadedFiles']);
    }

    /**
     * @return array<string, array{string, string, string, string, 4?: int}>
     */
    public static function refusedFiles(): array
    {
        return [
            'program' => ['private/screensavers', 'photo.png.php', self::png(1), 'upload_wrong_type'],
            'no extension' => ['private/screensavers', 'photo', self::png(1), 'upload_wrong_type'],
            'video among pictures' => ['private/images/logo', 'clip.mp4', self::MP4, 'upload_wrong_type'],
            'program with the name of a picture' => ['private/screensavers', 'photo.png', '<?php echo 1;', 'upload_wrong_content'],
            'start of a picture' => ['private/screensavers', 'photo.png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 30), 'upload_wrong_content'],
            'picture with the name of a video' => ['private/screensavers', 'clip.mp4', self::png(1), 'upload_wrong_content'],
            'not a font' => ['private/fonts', 'font.ttf', str_repeat("\x01\x02\x03", 300), 'upload_wrong_content'],
            'empty' => ['private/screensavers', 'photo.png', '', 'upload_file_empty'],
            'above the limit of PHP' => ['private/screensavers', 'photo.png', '', 'upload_file_too_large', UPLOAD_ERR_INI_SIZE],
            'interrupted' => ['private/screensavers', 'photo.png', '', 'file_upload:error_partial', UPLOAD_ERR_PARTIAL],
        ];
    }

    #[DataProvider('refusedFiles')]
    public function testRefusedFilesSayWhy(string $folder, string $name, string $content, string $reason, int $error = UPLOAD_ERR_OK): void
    {
        [$result, $saved] = $this->upload($folder, [[$name, $content, $error]]);

        self::assertFalse($result['success']);
        self::assertSame([$name => $reason], $result['failedFiles']);
        self::assertSame([], $saved);
    }

    public function testUnknownFolderIsNamed(): void
    {
        [$result, $saved] = $this->upload('config', [['photo.png', self::png(1)]]);

        self::assertSame(['config' => 'upload_folder_invalid'], $result['failedFiles']);
        self::assertSame([], $saved);
    }
}
