<?php

declare(strict_types=1);

namespace KompanieApp\Core\Mail;

/**
 * Eine Mail an genau einen Empfänger: Betreff, HTML- und Text-Teil (multipart/alternative) und eingebettete Bilder
 * (multipart/related, im HTML als cid:<Kennung>), dazu Dateianhänge (multipart/mixed). Den Absender setzt der Mailer aus den Einstellungen.
 *
 * Zugestellt wird nur an $to. Ohne $headerTo steht $to auch in der Kopfzeile To. Mit $headerTo (auch leer) zeigen die
 * Kopfzeilen To und Cc stattdessen $headerTo und $headerCc (E-Mails aus der Verwaltung: jeder Empfänger bekommt die
 * Mail einzeln, sieht aber wie in einem Mailprogramm alle Empfänger in An und Cc, Bcc-Empfänger nie); sind beide leer,
 * steht als To „undisclosed-recipients:;“.
 */
final class Mail
{
    /**
     * @param list<array{cid: string, mime: string, bytes: string, name: string}> $images
     * @param list<array{email: string, name: string}>|null $headerTo
     * @param list<array{email: string, name: string}> $headerCc
     * @param list<array{name: string, mime: string, path: string}> $attachments Dateianhänge (multipart/mixed)
     * @param array{email: string, name: string}|null $replyTo Antworten gehen hierhin statt an den Absender (Kontaktformular der Webseite)
     */
    public function __construct(
        public readonly string $to,
        public readonly string $toName,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $images = [],
        public readonly ?array $headerTo = null,
        public readonly array $headerCc = [],
        public readonly array $attachments = [],
        public readonly ?array $replyTo = null,
    ) {
    }

    /**
     * Eine schlichte Mail aus Absätzen; Adressen (http, https) werden im HTML zu Links.
     *
     * @param list<string> $paragraphs
     * @param array{email: string, name: string}|null $replyTo
     */
    public static function fromParagraphs(string $to, string $toName, string $subject, array $paragraphs, ?array $replyTo = null): self
    {
        $html = implode('', array_map(static function (string $p): string {
            $escaped = nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'));
            return '<p>' . (string) preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $escaped) . '</p>';
        }, $paragraphs));
        return new self($to, $toName, $subject, $html, implode("\n\n", $paragraphs), replyTo: $replyTo);
    }

    /** Stehen in den Kopfzeilen eigene Listen statt des Empfängers, an den zugestellt wird? */
    public function hasHeaderRecipients(): bool
    {
        return $this->headerTo !== null;
    }
}
