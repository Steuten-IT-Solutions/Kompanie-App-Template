<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mail\Mail;

/**
 * Hinweis an die bisherige E-Mail-Adresse, wenn sich die Adresse eines Kontos ändert (gleich durch wen): Über die neue
 * Adresse lässt sich das Passwort zurücksetzen, die Person soll eine fremde Änderung also bemerken. Die neue Adresse steht
 * nicht darin. Nur in der eigenständigen Version; WordPress schickt diese Mail bei wp_update_user() selbst.
 */
final class EmailChangeNotice
{
    public function __construct(private readonly App $app)
    {
    }

    public function send(int $userId, string $oldEmail): void
    {
        $user = $this->app->users->find($userId);
        if ($user === null || $this->app->authenticator->mode() !== 'form' || !$this->app->mail()->configured()) {
            return;
        }
        $app = $this->app->config->name();
        $url = $this->app->env->appUrl();
        try {
            $mail = I18n::in($this->app->languages()->forRecipient($userId), static fn (): Mail => Mail::fromParagraphs($oldEmail, $user->name, I18n::t('E-Mail-Adresse geändert') . ': ' . $app, [
                I18n::t('Hallo {name},', ['name' => $user->firstName !== '' ? $user->firstName : $user->name]),
                I18n::t('für dein Konto „{login}“ in der App „{app}“ wurde eine andere E-Mail-Adresse eingetragen. An diese Adresse kommen keine Mails der App mehr.', ['login' => $user->login, 'app' => $app]),
                I18n::t('Weißt du nichts davon, wende dich bitte gleich an die Admins.'),
                $url,
            ]));
            $mailer = $this->app->mailer();
            $result = $mailer->send($mail);
            $mailer->close();
            $error = $result->ok ? null : (string) $result->error;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== null) {
            // Die Adresse ist schon gespeichert; der Hinweis darf das nicht rückgängig machen.
            error_log('Kompanie-App: Hinweis an die bisherige E-Mail-Adresse nicht gesendet: ' . $error);
        }
    }
}
