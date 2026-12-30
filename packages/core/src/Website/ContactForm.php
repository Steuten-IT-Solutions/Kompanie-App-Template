<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\FormTrap;
use KompanieApp\Core\Domain\MemberService;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mail\Mail;
use KompanieApp\Core\Mail\MailResult;
use KompanieApp\Core\Push\PushService;

/**
 * Contact form of the website (SiteAreas::CONTACT): name, email address and message go by email to the address from the
 * administration (WebsiteService::contactEmail()), with the visitor as reply address. The App stores nothing of it.
 *
 * Works without scripts and cookies. Against spam: honeypot and signed time (FormTrap), at most MAX_LINKS links, a limit per
 * sender (only a hash of the address, for an hour) and per day. There is nothing to protect with a CSRF token: the form
 * needs no login, and everyone may send it.
 */
final class ContactForm
{
    public const MESSAGE_MAX = 5000;
    private const MAX_LINKS = 2;
    private const MIN_SECONDS = 3;
    private const MAX_FORM_AGE = 86400;
    /** Messages per sender and hour */
    private const CLIENT_RATE = 5;
    /** Messages per day in total */
    private const DAILY_RATE = 100;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Sends the message. An ApiError has the text for the visitor; the form then keeps what was entered (html()).
     *
     * @param array<mixed> $in name, email, message, token, website (honeypot)
     */
    public function submit(array $in, string $client): void
    {
        // Like success, so that programs learn nothing.
        if (FormTrap::honeypot($in)) {
            return;
        }
        $this->trap()->check($in['token'] ?? null, $this->app->time()->timestamp());
        $name = Text::line($in['name'] ?? null, PersonName::MAX);
        if ($name === '') {
            throw ApiError::invalid(I18n::t('Bitte gib deinen Namen an.'));
        }
        $email = trim(is_string($in['email'] ?? null) ? $in['email'] : '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > MemberService::EMAIL_MAX) {
            throw ApiError::invalid(I18n::t('Bitte eine gültige E-Mail-Adresse angeben.'));
        }
        $message = Text::multiline($in['message'] ?? null);
        if ($message === '') {
            throw ApiError::invalid(I18n::t('Bitte schreib eine Nachricht.'));
        }
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            throw ApiError::invalid(I18n::t('Die Nachricht darf höchstens {max} Zeichen lang sein.', ['max' => self::MESSAGE_MAX]));
        }
        if (preg_match_all('~https?://|www\.~i', $name . ' ' . $message) > self::MAX_LINKS) {
            throw ApiError::invalid(I18n::t('Die Nachricht darf höchstens {max} Links enthalten.', ['max' => self::MAX_LINKS]));
        }
        $this->limit($client);
        $this->send($name, $email, $message);
    }

    private function limit(string $client): void
    {
        $cache = $this->app->cache;
        if ($cache->increment('website_contact_c_' . hash('sha256', PushService::clientKey($client)), 3600) > self::CLIENT_RATE
            || $cache->increment('website_contact_day', 86400) > self::DAILY_RATE) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Nachrichten in kurzer Zeit. Bitte versuche es später erneut.'));
        }
    }

    private function send(string $name, string $email, string $message): void
    {
        // The mail is for the association: in its language, whatever the visitor reads.
        $mail = I18n::in(I18n::base(), fn (): Mail => Mail::fromParagraphs(
            $this->app->website()->contactEmail(),
            '',
            I18n::t('Nachricht über die Webseite von {name}', ['name' => $name]),
            [
                I18n::t('{name} ({email}) hat über das Kontaktformular der Webseite geschrieben:', ['name' => $name, 'email' => $email]),
                $message,
                I18n::t('Wenn du auf diese E-Mail antwortest, geht die Antwort an {email}. Die Adresse ist nicht geprüft.', ['email' => $email]),
            ],
            ['email' => $email, 'name' => $name],
        ));
        $mailer = $this->app->mailer();
        $result = $mailer->send($mail);
        $mailer->close();
        if (!$result->ok) {
            error_log('Kompanie-App: Kontaktformular: ' . MailResult::redactAddresses($result->error));
            throw new ApiError(503, 'mail_failed', I18n::t('Die Nachricht konnte gerade nicht gesendet werden. Bitte versuche es später erneut.'));
        }
    }

    private function trap(): FormTrap
    {
        return new FormTrap($this->app->statusReporter()->secret(), 'website-contact-form', self::MIN_SECONDS, self::MAX_FORM_AGE);
    }

    /**
     * The form, after an error with its text and what was entered.
     *
     * @param string|null $privacyUrl privacy policy of the website
     * @param array<mixed> $values as sent
     */
    public function html(?string $privacyUrl, array $values = [], ?ApiError $error = null): string
    {
        $e = WebsiteRenderer::e(...);
        $value = static fn (string $key): string => $e(is_string($values[$key] ?? null) ? $values[$key] : '');
        // Sent too fast: the same time counts again, otherwise the wait would start over.
        $token = $error?->errorCode === 'too_fast' && is_string($values['token'] ?? null) ? $values['token'] : $this->trap()->token($this->app->time()->timestamp());
        $text = $error?->errorCode === 'form_expired' ? I18n::t('Das Formular war zu lange offen. Bitte sende es noch einmal.') : $error?->getMessage();
        $privacy = $e(I18n::t('Deine Angaben gehen per E-Mail an {name}.', ['name' => $this->app->config->name()]));
        if ($privacyUrl !== null) {
            $privacy .= ' <a href="' . $e($privacyUrl) . '">' . $e(I18n::t('Datenschutzerklärung')) . '</a>';
        }
        // Without action: back to the address the visitor used (form-action 'self').
        return ($text !== null ? '<aside class="block-notice block-notice-warning" role="alert"><p>' . $e($text) . '</p></aside>' : '')
            . '<form class="site-form" method="post">'
            . '<label>' . $e(I18n::t('Name')) . '<input type="text" name="name" required maxlength="' . PersonName::MAX . '" autocomplete="name" value="' . $value('name') . '"></label>'
            . '<label>' . $e(I18n::t('E-Mail-Adresse')) . '<input type="email" name="email" required maxlength="' . MemberService::EMAIL_MAX . '" autocomplete="email" value="' . $value('email') . '"></label>'
            // The line break after the tag: browsers drop the first one, so a message starting with one keeps it.
            . '<label>' . $e(I18n::t('Nachricht')) . '<textarea name="message" required rows="8" maxlength="' . self::MESSAGE_MAX . "\">\n" . $value('message') . '</textarea></label>'
            . '<div class="site-form-trap" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
            . '<input type="hidden" name="token" value="' . $e($token) . '">'
            . '<p class="muted">' . $privacy . '</p>'
            . '<p><button class="site-btn" type="submit">' . $e(I18n::t('Nachricht senden')) . '</button></p></form>';
    }

    public function thanks(): string
    {
        return '<aside class="block-notice block-notice-success" role="status"><p>' . WebsiteRenderer::e(I18n::t('Danke, deine Nachricht ist unterwegs. Wir melden uns per E-Mail.')) . '</p></aside>';
    }
}
