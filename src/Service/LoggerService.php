<?php

namespace Photobooth\Service;

use Photobooth\Logger\NamedLogger;
use Photobooth\Logger\ProtectedStreamHandler;
use Photobooth\Utility\PathUtility;

class LoggerService
{
    /**
     * @var array<string, NamedLogger> $channels
     */
    protected array $channels = [];
    protected int $level;

    public function __construct()
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $this->level = $config['dev']['loglevel'] ?? 0;
        $this->migrateLegacyLogs();
        $this->channels['default'] = new NamedLogger('default', $this->level);
    }

    /**
     * Older versions wrote logs that anyone could open in a browser.
     */
    private function migrateLegacyLogs(): void
    {
        foreach (glob(PathUtility::getAbsolutePath('var/log') . DIRECTORY_SEPARATOR . '*.log') ?: [] as $legacyFile) {
            // Rename first, so parallel requests cannot copy the same log twice.
            $source = $legacyFile . '.' . bin2hex(random_bytes(4)) . '.php';
            if (!@rename($legacyFile, $source)) {
                continue;
            }
            ProtectedStreamHandler::protect($legacyFile . '.php');
            $input = fopen($source, 'rb');
            $output = fopen($legacyFile . '.php', 'ab');
            if ($input !== false && $output !== false && stream_copy_to_stream($input, $output) !== false) {
                unlink($source);
            }
        }
    }

    public function addLogger(string $name = 'default'): self
    {
        if (!array_key_exists($name, $this->channels)) {
            $this->channels[$name] = new NamedLogger($name, $this->level);
        }

        return $this;
    }

    public function getLogger(string $name = 'default'): NamedLogger
    {
        if (!array_key_exists($name, $this->channels)) {
            $this->channels[$name] = new NamedLogger($name, $this->level);
        }

        return $this->channels[$name];
    }

    public function reset(): void
    {
        foreach ($this->channels as $logger) {
            $logger->close();
            $fileName = $logger->getFile();
            if (file_exists($fileName)) {
                unlink($logger->getFile());
            }
        }
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
