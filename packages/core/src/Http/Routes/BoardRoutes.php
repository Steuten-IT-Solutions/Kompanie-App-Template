<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\AttachmentService;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\SignatureService;
use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Schwarzes Brett, E-Mails, Anhänge und Umfragen), Teil von Http\Api. */
trait BoardRoutes
{
    /** @return list<Route> */
    private function boardRoutes(): array
    {
        $a = $this->app;
        $P = Route::PUBLIC;
        $L = Route::LOGIN;
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyPolls = static fn (): string => I18n::t('An Umfragen darfst du nicht teilnehmen.');

        return [
            // Schwarzes Brett (Issue #5): öffentliche Nachrichten lesen alle (auch ohne Anmeldung), interne view_board,
            // die für Kompanien oder Personen nur diese (BoardService::canRead), alle und den Verlauf view_board_history; post_board
            // schreibt, ändert und löscht; nur beim Schreiben
            // eine Benachrichtigung
            new Route('GET', '/board', $P, fn () => $a->board()->list($a->viewer()), 'board'),
            new Route('POST', '/board', Cap::PostBoard, function (Request $r) use ($a) {
                // push: ob Mitglieder und Anwärter (bei öffentlichen Nachrichten auch Gäste) benachrichtigt werden; mail: ob
                // Mitglieder und Anwärter eine Mail bekommen (Issue #172).
                // Beides Standard ja (Haken beim Schreiben); ohne eingerichteten Mailversand ist mail Standard nein.
                $push = $r->input('push') ?? true;
                $mail = $r->input('mail') ?? $a->boardMail()->available();
                if (!is_bool($push)) {
                    throw ApiError::invalid(I18n::t('push muss true oder false sein.'));
                }
                if (!is_bool($mail)) {
                    throw ApiError::invalid(I18n::t('mail muss true oder false sein.'));
                }
                if ($mail && !$a->boardMail()->available()) {
                    throw ApiError::invalid($a->boardMail()->info()['reason'] ?? I18n::t('Der Mailversand ist nicht eingerichtet.'));
                }
                // Vor dem Veröffentlichen: Passt die Mail zur Höchstgröße des Mailservers?
                $mailHtml = $mail && is_string($r->input('title')) ? $a->board()->inputMailHtml($r->body, $this->user()) : null;
                if ($mailHtml !== null) {
                    $files = $a->attachments()->resolve($this->user(), $r->input('attachments'), AttachmentService::OWNER_BOARD);
                    $a->boardMail()->checkSize(Text::line($r->input('title')), $mailHtml, $this->user(), $files);
                }
                $item = $a->board()->create($this->user(), $r->body);
                $author = $this->user()->id;
                if ($push) {
                    $this->notify(static fn () => $a->pushTriggers()->boardPosted($item, $author));
                }
                if ($mail) {
                    $user = $this->user();
                    $this->notify(static fn () => $a->boardMail()->queue((int) $item['id'], $user));
                    $item = $a->board()->one((int) $item['id'], $user);
                }
                return Response::created($item);
            }, 'board', $denyRights),
            // Auswahl „Kompanie“ und „Einzeln“ beim Schreiben: Kompanien und Personen, die das Brett lesen
            new Route('GET', '/board/audiences', Cap::PostBoard, fn () => $a->board()->audiences(), 'board', $denyRights),
            // Haken „E-Mail senden“: eingerichtet? Wie viele Empfänger?
            // Mit ?audience=company|person&audience_ids=1,2 die Empfänger einer Nachricht nur für diese.
            new Route('GET', '/board/mail', Cap::PostBoard, function (Request $r) use ($a) {
                $audience = is_string($r->query['audience'] ?? null) ? $r->query['audience'] : BoardService::AUDIENCE_MEMBERS;
                $ids = array_values(array_map('intval', array_filter(explode(',', is_string($r->query['audience_ids'] ?? null) ? $r->query['audience_ids'] : ''), 'ctype_digit')));
                return $a->boardMail()->info($a->board()->readerIds(['audience' => $audience, 'audience_ids' => $ids]), $this->user()->id);
            }, 'board', $denyRights),
            // Verlauf (Issue #172): abgelaufene und gelöschte Nachrichten der letzten 30 Tage, Verlauf einer Nachricht
            // Lesebestätigung (Issue #576): gelesen melden alle, die mitzählen; wer gelesen hat, sehen Verfasser und post_board
            // (BoardService::canSeeReads, sonst 404).
            new Route('POST', '/board/read', $L, fn (Request $r) => $a->board()->markRead($this->user(), $r->input('ids')), 'board'),
            new Route('GET', '/board/{id}/reads', $L, fn (Request $r) => $a->board()->readers($this->user(), $r->id()), 'board'),
            new Route('GET', '/board/history', Cap::ViewBoardHistory, fn () => $a->board()->ended($this->user()), 'board', $denyRights),
            new Route('GET', '/board/{id}/history', Cap::ViewBoardHistory, fn (Request $r) => $a->board()->history($r->id(), $this->user()), 'board', $denyRights),
            new Route('PATCH', '/board/{id}', Cap::PostBoard, fn (Request $r) => $a->board()->update($this->user(), $r->id(), $r->body), 'board', $denyRights),
            new Route('DELETE', '/board/{id}', Cap::PostBoard, function (Request $r) use ($a) {
                $a->board()->delete($this->user(), $r->id());
                return ['deleted' => true];
            }, 'board', $denyRights),

            // E-Mails aus der Verwaltung (Bereich mail, Recht send_mail): Empfänger wählen (Mailgruppen, Rollen, Mitglieder,
            // freie Adressen je An, Cc und Bcc), Vorschau der Empfänger, senden (Versand im Hintergrund), Verlauf mit Protokoll
            new Route('GET', '/mails/options', Cap::SendMail, fn () => $a->mailings()->options(), 'mail', $denyRights),
            new Route('POST', '/mails/preview', Cap::SendMail, fn (Request $r) => $a->mailings()->preview($r->body), 'mail', $denyRights),
            new Route('GET', '/mails', Cap::ViewMail, fn () => $a->mailings()->list(), 'mail', $denyRights),
            new Route('POST', '/mails', Cap::SendMail, fn (Request $r) => Response::created($a->mailings()->send($this->user(), $r->body)), 'mail', $denyRights),
            new Route('GET', '/mails/{id}', Cap::ViewMail, fn (Request $r) => $a->mailings()->detail($r->id()), 'mail', $denyRights),
            // Mailgruppen (Standardgruppen nur umbenennen, eigene aus Rollen, Konten und Adressen): Antwort ist die neue Liste
            new Route('GET', '/mails/groups', Cap::SendMail, fn () => $a->mailings()->groups(), 'mail', $denyRights),
            new Route('POST', '/mails/groups', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->create($r->body);
                return Response::created($a->mailings()->groups());
            }, 'mail', $denyRights),
            new Route('PATCH', '/mails/groups/{key}', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->update((string) $r->params['key'], $r->body);
                return $a->mailings()->groups();
            }, 'mail', $denyRights),
            new Route('DELETE', '/mails/groups/{key}', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->delete((string) $r->params['key']);
                return $a->mailings()->groups();
            }, 'mail', $denyRights),

            // Dateianhänge (Schwarzes Brett, E-Mails, Termine der App): hochladen als Entwurf des Kontos, Höchstgröße je Datei
            new Route('GET', '/attachments/limits', [Cap::PostBoard, Cap::SendMail, Cap::ManageEvents, Cap::ManageCalendar], fn () => ['max_bytes' => AttachmentService::maxBytes()]),
            new Route('POST', '/attachments', [Cap::PostBoard, Cap::SendMail, Cap::ManageEvents, Cap::ManageCalendar], fn (Request $r) => Response::created($a->attachments()->upload($this->user(), $r->input('file')))),

            // Formatierte Inhalte (Issue #172): Bilder hochladen (Entwurf des Kontos), Grenzen des Servers
            new Route('GET', '/rich-images/limits', $L, fn () => $a->richImages()->limits()),
            new Route('POST', '/rich-images', $L, function (Request $r) use ($a) {
                if (!SignatureService::allowed($this->user())) {
                    throw ApiError::forbidden(I18n::t('Bilder in formatierten Texten können nur Mitglieder und Anwärter hochladen.'));
                }
                return Response::created($a->richImages()->upload($this->user(), $r->input('file')));
            }),
            // Signatur (Issue #172): Mitglieder und Anwärter
            new Route('GET', '/me/signature', $L, fn () => ['signature' => $this->signatureUser() ? $a->signatures()->get($this->user()) : null]),
            new Route('PUT', '/me/signature', $L, fn (Request $r) => ['signature' => $a->signatures()->save($this->signatureUser(true), $r->input('content'))]),
            new Route('DELETE', '/me/signature', $L, function () use ($a) {
                $a->signatures()->delete($this->signatureUser(true));
                return ['signature' => null];
            }),
            // Mails vom Brett empfangen (Issue #172): Standard an, abschaltbar
            new Route('GET', '/me/mail', $L, fn () => $this->mailSettings()),
            new Route('PUT', '/me/mail', $L, function (Request $r) use ($a) {
                if (!BoardService::isRecipient($this->user())) {
                    throw ApiError::forbidden(I18n::t('Mails vom Brett bekommen nur Mitglieder und Anwärter.'));
                }
                $a->boardMail()->setWants($this->user()->id, $r->input('board'));
                return $this->mailSettings();
            }),
            // Benachrichtigungen per E-Mail: Arten wie bei Push, je Konto; Standard alle an
            new Route('PUT', '/me/mail/notifications', $L, function (Request $r) use ($a) {
                $a->notificationMails()->choose($this->user(), $r->input('types'));
                return $this->mailSettings();
            }),

            // Umfragen (Issue #4): Mitglieder lesen und antworten (nur solange die Umfrage läuft), manage_polls verwaltet;
            // nur beim Anlegen eine Benachrichtigung. Antworten anonymer Umfragen nie mit Namen oder IDs (PollService).
            new Route('GET', '/polls', [Cap::VotePolls, Cap::ViewPollResults], fn () => $a->polls()->list($this->user()), 'polls', $denyPolls),
            new Route('POST', '/polls', Cap::ManagePolls, function (Request $r) use ($a) {
                $poll = $a->polls()->create($this->user(), $r->body);
                $creator = $this->user()->id;
                $this->notify(static fn () => $a->pushTriggers()->pollCreated(['id' => (int) $poll['id'], 'title' => (string) $poll['title'], 'ends_at' => is_string($poll['ends_at']) ? $poll['ends_at'] : null], $creator));
                return Response::created($poll);
            }, 'polls', $denyRights),
            new Route('GET', '/polls/{id}', [Cap::VotePolls, Cap::ViewPollResults], fn (Request $r) => $a->polls()->get($this->user(), $r->id()), 'polls', $denyPolls),
            new Route('PATCH', '/polls/{id}', Cap::ManagePolls, fn (Request $r) => $a->polls()->update($this->user(), $r->id(), $r->body), 'polls', $denyRights),
            new Route('POST', '/polls/{id}/close', Cap::ManagePolls, fn (Request $r) => $a->polls()->close($this->user(), $r->id()), 'polls', $denyRights),
            new Route('DELETE', '/polls/{id}', Cap::ManagePolls, function (Request $r) use ($a) {
                $a->polls()->delete($r->id());
                return ['deleted' => true];
            }, 'polls', $denyRights),
            new Route('PUT', '/polls/{id}/vote', Cap::VotePolls, fn (Request $r) => $a->polls()->vote($this->user(), $r->id(), $r->body), 'polls', $denyPolls),
            new Route('DELETE', '/polls/{id}/vote', Cap::VotePolls, fn (Request $r) => $a->polls()->withdraw($this->user(), $r->id()), 'polls', $denyPolls),
        ];
    }
}
