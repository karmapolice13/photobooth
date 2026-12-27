<?php

namespace Photobooth\Service;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\RecipientRejectedException;
use Photobooth\Utility\ProtectedJsonFile;

class MailService
{
    private const DEFAULT_NAME = 'mail-adresses';

    public string $databaseFile = '';

    public function __construct()
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $name = basename((string) $config['mail']['file']);
        if ($name === '') {
            $name = self::DEFAULT_NAME;
        }
        $databaseFile = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . $name . '.php';

        if (!$this->isValidDatabasePath($databaseFile)) {
            throw new \Exception('Database or path is not writable: ' . $databaseFile);
        }
        $this->databaseFile = $databaseFile;

        foreach (array_unique([(string) $config['mail']['file'], self::DEFAULT_NAME]) as $legacyName) {
            $this->migrateLegacyDatabase(FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . $legacyName . '.txt');
        }
    }

    private function isValidDatabasePath(string $path): bool
    {
        if (is_file($path)) {
            return is_writable($path);
        } else {
            return is_writable(dirname($path));
        }
    }

    /**
     * Move addresses from the publicly readable .txt list used by older versions.
     */
    private function migrateLegacyDatabase(string $legacyFile): void
    {
        if (!is_file($legacyFile)) {
            return;
        }

        try {
            $addresses = json_decode((string) file_get_contents($legacyFile), true);
            // The configured name could point to another list, such as the image database.
            if (!is_array($addresses) || array_filter($addresses, static fn ($address): bool => !is_string($address) || !str_contains($address, '@')) !== []) {
                throw new \Exception('Not a list of e-mail addresses.');
            }
            $this->addRecipients($addresses);
            if (!unlink($legacyFile)) {
                throw new \Exception('Failed to delete the old list.');
            }
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->error('Could not migrate the e-mail list ' . $legacyFile . ': ' . $e->getMessage());
        }
    }

    public function addRecipientToDatabase(string $recipient): void
    {
        $this->addRecipients([$recipient]);
    }

    private function addRecipients(array $recipients): void
    {
        (new ProtectedJsonFile($this->databaseFile))->update(
            static fn (array $addresses): array => array_values(array_unique(array_merge($addresses, $recipients)))
        );
    }

    /**
     * @throws RecipientRejectedException when the server works but does not accept the address
     * @throws MailerException when the e-mail could not be sent
     */
    public function sendPhoto(string $recipient, string $imageFile, string $messageId): void
    {
        $config = ConfigurationService::getInstance()->getConfiguration()['mail'];
        $subject = trim((string) $config['subject']);
        $text = trim((string) $config['text']);
        $text = $text !== '' ? $config['text'] : LanguageService::getInstance()->translate('mail:sendPicture:text');

        $mail = $this->createMailer();
        $mail->isSMTP();
        $mail->Timeout = 30;
        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->SMTPSecure = $config['secure']->value;
        $mail->Port = $config['port'];
        $mail->setFrom($config['fromAddress'], $config['fromName']);
        // The same ID on every try helps mail servers to recognise a repeated e-mail.
        $mail->MessageID = '<' . $messageId . strrchr($config['fromAddress'], '@') . '>';
        $mail->addAddress($recipient);
        $mail->Subject = $subject !== '' ? $config['subject'] : LanguageService::getInstance()->translate('mail:sendPicture:subject');
        $mail->isHTML($config['is_html']);
        if ($config['is_html'] && empty($config['alt_text'])) {
            $mail->msgHTML($text);
        } else {
            $mail->Body = $text;
            if ($config['is_html']) {
                $mail->AltBody = $config['alt_text'];
            }
        }
        $mail->addAttachment($imageFile);

        try {
            $mail->send();
        } catch (MailerException $e) {
            // PHPMailer uses this code only when the server refused the recipients.
            if ($e->getCode() === PHPMailer::STOP_CONTINUE) {
                throw new RecipientRejectedException($e->getMessage(), 0, $e);
            }

            throw $e;
        }
    }

    protected function createMailer(): PHPMailer
    {
        return new PHPMailer(true);
    }

    public function countRecipients(): int
    {
        try {
            return count((new ProtectedJsonFile($this->databaseFile))->read());
        } catch (\RuntimeException $e) {
            LoggerService::getInstance()->getLogger('main')->error($e->getMessage());

            return 0;
        }
    }

    public function resetDatabase(): void
    {
        if (is_file($this->databaseFile)) {
            if (!unlink($this->databaseFile)) {
                throw new \Exception('Failed to reset the database ' . $this->databaseFile);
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
