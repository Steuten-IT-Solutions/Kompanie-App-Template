<?php

declare(strict_types=1);

namespace KompanieApp\Core\Mail;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\Mailer;

/** Mailer einer Testkopie (App::$testCopy): verschickt nichts und baut keine Verbindung auf. */
final class BlockedMailer implements Mailer
{
    public static function message(): string
    {
        return I18n::t('Diese App ist ein Testsystem und verschickt keine E-Mails.');
    }

    public function check(): array
    {
        return ['ok' => false, 'message' => self::message(), 'size' => null];
    }

    public function measure(Mail $mail): int
    {
        return 0;
    }

    public function send(Mail $mail): MailResult
    {
        return new MailResult(false, self::message(), true);
    }

    public function serverMaxSize(): ?int
    {
        return null;
    }

    public function close(): void
    {
    }
}
