<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\ProtectedJsonFile;
use PHPUnit\Framework\TestCase;

final class ProtectedJsonFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/photobooth-protected-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testDataSurvivesButRequestingTheFileShowsNothing(): void
    {
        $file = new ProtectedJsonFile($this->path);
        $data = ['a long first entry <?php echo "leak"; ?>', 'Grüße@example.com'];
        $file->update(static fn (): array => $data);
        self::assertSame($data, $file->read());

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->path), $output, $status);
        self::assertSame(0, $status);
        self::assertSame([], $output);

        $file->update(static fn (): array => ['short']);
        self::assertSame(['short'], $file->read());
    }

    public function testFailedUpdateKeepsTheData(): void
    {
        $file = new ProtectedJsonFile($this->path);
        $file->update(static fn (): array => ['kept']);
        try {
            $file->update(static fn (): array => throw new \Exception('failed'));
            self::fail('The exception should reach the caller.');
        } catch (\Exception $e) {
            self::assertSame('failed', $e->getMessage());
        }
        self::assertSame(['kept'], $file->read());
    }

    public function testReadableExtensionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ProtectedJsonFile('/tmp/list.txt');
    }
}
