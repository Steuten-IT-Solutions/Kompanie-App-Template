<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Domain\ActivityService;
use KompanieApp\Core\Domain\PollService;
use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Alle eigenen Daten einer Person löschen (Issue #24, Löschung nach DSGVO): Punkte, Strafen, Anwesenheit, Dienstgrad mit
 * Verlauf, Titel, Zusatzrollen (Issue #66), Zu- und Absagen bei Terminen, Push-Abos samt Warteschlange, Teilnahme und Antworten bei Umfragen
 * (namentliche über user_id, anonyme über das Pseudonym, wenn das Geheimnis der Umfragen mitkommt), Geburtstag,
 * Eintrittsjahr, Foto, Handynummer, Eintrag als ehemaliges Mitglied, wartende Fehlermeldungen mit ihrem Namen (Issue #64), Einträge der
 * Nutzungsauswertung (Issue #175), Protokollzeilen der E-Mails aus der Verwaltung an sie. Was sie für andere eingetragen
 * hat (created_by, updated_by), bleibt; ebenso Inventar und Inventar-Verlauf (Issue #6: user_id dort ist nur „geändert von“) und ausgegebene Ausrüstung (Issue #575, mit dem gespeicherten Namen, ohne Verknüpfung). Amtszeiten (Issue #112) bleiben als Chronik
 * mit dem gespeicherten Namen stehen; nur die Verknüpfung mit dem Konto wird gelöst. Zeilen in Listen (Issue #121) bleiben
 * ohne Verknüpfung und ohne Namen stehen, bis die Liste aktualisiert wird. Ohne App: WordPress-Multisite löscht
 * damit auch in den Tabellen anderer Seiten des Netzwerks.
 */
final class UserData
{
    /** Tabelle => Spalte mit der Person, in einer Reihenfolge, die beim Löschen passt. */
    private const TABLES = [
        'points' => 'user_id',
        'penalties' => 'user_id',
        'rank_history' => 'user_id',
        'member_ranks' => 'user_id',
        'member_titles' => 'user_id',
        // Kompanien, denen die Person zugeordnet ist (Issue #280)
        'member_companies' => 'user_id',
        // Eingereichte Bilder der Galerie (Issue #286); freigegebene Bilder bleiben ohne Verknüpfung in der Galerie.
        'gallery_submissions' => 'user_id',
        'member_roles' => 'user_id',
        'attendance_entries' => 'user_id',
        // Zu- und Absagen bei Terminen des internen Kalenders
        'event_responses' => 'user_id',
        'jubilee_honors' => 'user_id',
        // Arbeitsdienste: wer auf einem Dienst steht (mit Absage und Stand)
        'work_duty_people' => 'user_id',
        // „Anwärter seit“ je Anwärter-Rolle (Aufnahmen)
        'candidate_since' => 'user_id',
        'poll_votes' => 'user_id',
        'poll_answers' => 'user_id',
        'birthdays' => 'user_id',
        'join_years' => 'user_id',
        'member_photos' => 'user_id',
        // „Für Gäste ausblenden“ (GuestHiddenService)
        'guest_hidden' => 'user_id',
        // Eintrag als ehemaliges Mitglied (Grund, Eintritt, Ausscheiden)
        'former_members' => 'user_id',
        'member_contacts' => 'user_id',
        // Fehlermeldungen (Issue #64) mit Namen, die noch nicht versandt sind; ohne Namen steht dort 0.
        'bug_reports' => 'user_id',
        // Fehlermeldungen im Eingang der Admins, die die Person angemeldet geschickt hat
        'report_inbox' => 'user_id',
        // Schwarzes Brett (Issue #172): Signatur, Einstellungen des Kontos, Mails an sie (mit Adresse)
        'user_signatures' => 'user_id',
        'user_settings' => 'user_id',
        'board_mails' => 'user_id',
        // Wer eine Nachricht am Brett wann gelesen hat (Issue #576)
        'board_reads' => 'user_id',
        // Benachrichtigungen per E-Mail: Warteschlange und Protokoll (mit Adresse)
        'notification_mails' => 'user_id',
        // E-Mails aus der Verwaltung: Protokoll der Mails an sie (mit Adresse); die Mails selbst bleiben.
        'mailing_recipients' => 'user_id',
        // Nutzungsauswertung (Issue #175): Einträge je Person und „zuletzt aktiv“ (das Pseudonym löscht ActivityService).
        'activity' => 'user_id',
        'activity_last' => 'user_id',
    ];

    /**
     * Was bei der Aufbewahrungsfrist für Ehemalige bleibt (Chronik, purge mit $keepChronicle): Punkte, Dienstgrad mit
     * Verlauf, Titel, Foto, Eintrittsjahr und der Eintrag als ehemaliges Mitglied; dazu Ämter und Zeilen in Listen mit
     * ihrer Verknüpfung. Auch „Für Gäste ausblenden“ bleibt, sonst würde die Person durch die Frist wieder öffentlich.
     */
    public const CHRONICLE = ['points', 'rank_history', 'member_ranks', 'member_titles', 'member_photos', 'join_years', 'former_members', 'guest_hidden'];

    /**
     * Was bei der Aufbewahrungsfrist außerdem bleibt: das Konto, das die Person als Gast weiter nutzt. Einstellungen und
     * Benachrichtigungen per E-Mail; dazu Push-Abos, zweiter Faktor und die Anmeldung selbst (purge, Port\UserDirectory).
     */
    public const ACCOUNT = ['user_settings', 'notification_mails'];

    /**
     * Was beim Benutzen des Kontos als Gast neu entstehen kann. Die Frist löscht es einmal; danach nicht jeden Tag wieder,
     * sonst verlöre die Person z. B. eine gerade eingereichte Aufnahme.
     */
    private const USAGE = ['gallery_submissions', 'event_responses', 'poll_votes', 'poll_answers', 'bug_reports', 'report_inbox', 'user_signatures', 'board_mails', 'board_reads', 'mailing_recipients', 'activity', 'activity_last'];

    /**
     * Tabelle => Spalte mit der Person; auch für die Auskunft (Domain\PersonalDataExport), damit Löschen und Auskunft
     * dieselben Tabellen kennen.
     *
     * @return array<string, string>
     */
    public static function tables(): array
    {
        return self::TABLES;
    }

    /** @return array<string, string> Angaben zur Mitgliedschaft, die nach der Frist nicht wieder auftauchen sollen */
    private static function membershipTables(): array
    {
        return array_diff_key(self::TABLES, array_flip([...self::CHRONICLE, ...self::ACCOUNT, ...self::USAGE]));
    }

    /**
     * Bei wem von $userIds stehen (wieder) Angaben zur Mitgliedschaft, z. B. neu eingetragene Kontaktdaten? Für die
     * Aufbewahrungsfrist: nur bei ihnen erneut löschen (purgeMembership). Eine Abfrage je Tabelle, nicht je Person.
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public static function withMembershipData(Connection $db, array $userIds): array
    {
        $queries = [];
        foreach (self::membershipTables() as $table => $column) {
            $queries[] = 'SELECT DISTINCT ' . $column . ' AS id FROM {' . $table . '} WHERE ' . $column . ' IN (%s)';
        }
        // Änderungsprotokoll: Werte persönlicher Angaben über die Person (ChangeLogService::forgetSubject entfernt sie)
        $queries[] = 'SELECT DISTINCT subject_user_id AS id FROM {change_log} WHERE personal = 1 AND subject_user_id IN (%s)';
        $found = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($queries as $sql) {
                try {
                    foreach ($db->select(sprintf($sql, $in), $chunk) as $r) {
                        $found[(int) $r['id']] = true;
                    }
                } catch (\RuntimeException $e) {
                    // Tabelle fehlt oder kurz nicht erreichbar: der nächste Lauf prüft wieder
                    error_log('Kompanie-App: Prüfung auf persönliche Angaben unvollständig: ' . $e->getMessage());
                }
            }
        }
        return array_keys($found);
    }

    /** Angaben zur Mitgliedschaft erneut löschen (nach purge mit $keepChronicle); true, wenn alles geklappt hat. */
    public static function purgeMembership(Connection $db, int $userId): bool
    {
        $ok = true;
        foreach (self::membershipTables() as $table => $column) {
            try {
                $db->execute('DELETE FROM {' . $table . '} WHERE ' . $column . ' = ?', [$userId]);
            } catch (\RuntimeException $e) {
                $ok = false;
                error_log('Kompanie-App: Persönliche Angaben nicht gelöscht: ' . $e->getMessage());
            }
        }
        return $ok;
    }

    /**
     * @param string|null $pollSecret Geheimnis der Umfragen (PollService::SECRET_SETTING) dieser Seite, falls vorhanden
     * @param bool $keepChronicle nur die persönlichen Angaben: CHRONICLE bleibt
     * @param bool $keepAccount auch das Konto bleibt (Aufbewahrungsfrist für Ehemalige): ACCOUNT, Push-Abos, zweiter Faktor
     * @return bool ob alles geklappt hat (sonst steht es im Fehlerprotokoll)
     */
    public static function purge(Connection $db, int $userId, ?string $pollSecret = null, bool $keepChronicle = false, bool $keepAccount = false): bool
    {
        $ok = true;
        if ($pollSecret !== null) {
            try {
                $db->execute('DELETE FROM {poll_answers} WHERE vote_ref = ?', [PollService::pseudonym($pollSecret, $userId)]);
            } catch (\RuntimeException) {
                $ok = false;
            }
        }
        if (!$keepAccount) {
            $ok = self::purgeLogin($db, $userId) && $ok;
        }
        try {
            // Zugänge für KI-Assistenten (AccessTokenService): nur Hashes, nicht in der Auskunft, aber mit dem Konto weg;
            // bei Ehemaligen gelten sie ohnehin nicht mehr (mayUse)
            $db->execute('DELETE FROM {access_tokens} WHERE user_id = ?', [$userId]);
            $db->execute('DELETE FROM {oauth_grants} WHERE user_id = ?', [$userId]);
        } catch (\RuntimeException) {
            // Tabelle fehlt (ältere Version auf einer anderen Seite des Netzwerks): dort gibt es auch keine Zugänge
        }
        try {
            if (!$keepChronicle) {
                $db->execute('UPDATE {office_holders} SET user_id = NULL WHERE user_id = ?', [$userId]);
                $db->execute('UPDATE {office_terms} SET ended_for = NULL WHERE ended_for = ?', [$userId]);
            }
        } catch (\RuntimeException) {
            $ok = false;
        }
        try {
            // Ausrüstung (Issue #575): Die Ausgabe bleibt mit dem gespeicherten Namen stehen, damit kein Material aus dem
            // Bestand verschwindet; nur die Verknüpfung mit dem Konto wird gelöst.
            if (!$keepChronicle) {
                $db->execute('UPDATE {inventory_issues} SET user_id = NULL WHERE user_id = ?', [$userId]);
                // Vormerkungen ebenso (mit Namen; ausgeben geht dann nicht mehr)
                $db->execute('UPDATE {inventory_reservations} SET user_id = NULL WHERE user_id = ?', [$userId]);
            }
            // Betreuer von Passiven: Die Passiven bleiben, nur ohne Betreuer.
            $db->execute('UPDATE {passive_members} SET caretaker_id = NULL WHERE caretaker_id = ?', [$userId]);
        } catch (\RuntimeException) {
            $ok = false;
        }
        try {
            // Bilder der Signatur und nie gespeicherte Entwürfe; Bilder in Nachrichten gehören der Nachricht.
            $db->execute("DELETE FROM {rich_images} WHERE owner_type IN ('signature', 'draft') AND owner_id = ?", [$userId]);
        } catch (\RuntimeException) {
            $ok = false;
        }
        try {
            if (!$keepChronicle) {
                // Listen zum Ausfüllen (Issue #572): ihre Einträge in der eigenen und in übernommenen Zeilen gehören zur Person
                $db->execute('DELETE FROM {list_values} WHERE EXISTS (SELECT 1 FROM {list_rows} r WHERE r.list_id = {list_values}.list_id AND r.uid = {list_values}.row_uid AND (r.user_id = ? OR r.owner_id = ?))', [$userId, $userId]);
                $db->execute('UPDATE {list_rows} SET owner_id = NULL WHERE owner_id = ?', [$userId]);
                $db->execute('UPDATE {list_rows} SET user_id = NULL WHERE user_id = ?', [$userId]);
            }
        } catch (\RuntimeException) {
            $ok = false;
        }
        foreach (self::TABLES as $table => $column) {
            if (($keepChronicle && in_array($table, self::CHRONICLE, true)) || ($keepAccount && in_array($table, self::ACCOUNT, true))) {
                continue;
            }
            try {
                $db->execute('DELETE FROM {' . $table . '} WHERE ' . $column . ' = ?', [$userId]);
            } catch (\RuntimeException) {
                $ok = false;
            }
        }
        if (!$ok) {
            error_log('Kompanie-App: Nicht alle Tabellen gefunden beim Löschen der Daten von Benutzer ' . $userId . '.');
        }
        return $ok;
    }

    /** Push-Abos, zweiter Faktor und Links zu „Passwort vergessen“: gehören zum Konto und bleiben, solange es besteht. */
    private static function purgeLogin(Connection $db, int $userId): bool
    {
        $ok = true;
        try {
            $db->execute('DELETE FROM {push_queue} WHERE subscription_id IN (SELECT id FROM {push_subscriptions} WHERE user_id = ?)', [$userId]);
            $db->execute('DELETE FROM {push_subscriptions} WHERE user_id = ?', [$userId]);
        } catch (\RuntimeException) {
            $ok = false; // Tabelle fehlt (ältere Version oder Seite ohne die App)
        }
        try {
            // Zweiter Faktor (SecondFactorService): Schlüssel und Ersatzcodes, deshalb nicht in der Auskunft
            $db->execute('DELETE FROM {second_factors} WHERE user_id = ?', [$userId]);
        } catch (\RuntimeException) {
            // Tabelle fehlt (ältere Version auf einer anderen Seite des Netzwerks)
        }
        try {
            // Links zu „Passwort vergessen“: nur Hashes, gelten höchstens eine Stunde, nicht in der Auskunft
            $db->execute('DELETE FROM {password_resets} WHERE user_id = ?', [$userId]);
        } catch (\RuntimeException) {
            // Tabelle fehlt (ältere Version auf einer anderen Seite des Netzwerks)
        }
        return $ok;
    }
}
