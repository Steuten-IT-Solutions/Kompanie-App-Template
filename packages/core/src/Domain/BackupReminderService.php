<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;

/**
 * Hinweis an die Admins, wenn die Datensicherung Aufmerksamkeit braucht (Push-Art PushService::TYPE_BACKUP). Dieselben
 * Gründe wie im Zustand (StatusService::backupProblem), aber von selbst: Die Warnung dort sieht nur, wer nachschaut.
 *
 * Gemeldet wird ein Problem erst, wenn es mindestens einen Tag besteht (ein einzelner Fehlversuch behebt sich meist beim
 * nächsten Lauf), danach alle 30 Tage erneut, solange es bleibt. Ist es behoben, fängt es von vorn an.
 */
final class BackupReminderService
{
    public const TASK = 'backup_reminder';
    public const INTERVAL = 86400;
    /** Stand: {reason, since, notified} */
    public const STATE = 'backup_reminder';
    /** Die Aufgabe läuft täglich, aber nicht auf die Minute genau: etwas weniger als ein Tag. */
    private const AFTER = 20 * 3600;
    /** Noch gar keine Sicherung (neue Installation): erst nach einer Woche. */
    private const AFTER_NEW = 7 * 86400;
    private const REPEAT_DAYS = 30;

    public function __construct(private readonly App $app)
    {
    }

    /** Tägliche Aufgabe: Problem merken und, wenn es besteht, die Admins benachrichtigen. */
    public function runTask(): void
    {
        $problem = $this->app->status()->backupProblem();
        $settings = $this->app->settings;
        $state = $settings->get(self::STATE);
        if ($problem === null) {
            if ($state !== null) {
                $settings->delete(self::STATE);
            }
            return;
        }
        $now = $this->app->time()->timestamp();
        if (!is_array($state) || ($state['reason'] ?? null) !== $problem) {
            $state = ['reason' => $problem, 'since' => $now, 'notified' => 0];
            $settings->set(self::STATE, $state);
        }
        $wait = $problem === StatusService::BACKUP_NONE ? self::AFTER_NEW : ($problem === StatusService::BACKUP_OLD ? 0 : self::AFTER);
        if ($now - (int) $state['since'] < $wait || $now - (int) $state['notified'] < self::REPEAT_DAYS * 86400) {
            return;
        }
        $settings->set(self::STATE, ['notified' => $now] + $state);
        $this->app->pushTriggers()->backupProblem($problem);
    }
}
