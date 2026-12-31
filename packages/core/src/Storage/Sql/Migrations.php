<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage\Sql;

/**
 * Datenbank-Migrationen der App für MySQL/MariaDB und SQLite.
 *
 * Regel: Innerhalb einer Hauptversion nur hinzufügen (Tabellen, Spalten, Indizes),
 * nie umbenennen oder löschen. So laufen ältere Versionen derselben Hauptversion
 * auch mit einem neueren Datenbestand, und Zurückrollen tauscht nur den Programmcode.
 *
 * Version 1 entspricht für MySQL genau dem Schema der ersten Umsetzung
 * (Datenbankversion 3); vorhandene Tabellen bleiben dank IF NOT EXISTS unberührt.
 */
final class Migrations
{
    /** @return array<int, array{mysql: string[], sqlite: string[]}> Version => Anweisungen */
    public static function all(): array
    {
        return [
            1 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {point_catalog} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  points int(11) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {points} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  points int(11) NOT NULL,
  reason varchar(255) NOT NULL DEFAULT \'\',
  catalog_id bigint(20) unsigned DEFAULT NULL,
  entry_date date NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  deleted_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {penalties} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  amount_cents int(11) NOT NULL,
  reason varchar(255) NOT NULL DEFAULT \'\',
  entry_date date NOT NULL,
  status varchar(10) NOT NULL DEFAULT \'open\',
  paid_at datetime DEFAULT NULL,
  paid_marked_by bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  deleted_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  start_date date NOT NULL,
  start_time time DEFAULT NULL,
  end_date date DEFAULT NULL,
  end_time time DEFAULT NULL,
  location varchar(191) NOT NULL DEFAULT \'\',
  description text NOT NULL,
  url varchar(255) NOT NULL DEFAULT \'\',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY start_date (start_date)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {albums} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  drive_id varchar(64) NOT NULL,
  year varchar(20) NOT NULL DEFAULT \'\',
  title varchar(191) NOT NULL DEFAULT \'\',
  sort_date datetime NOT NULL,
  synced_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY drive_id (drive_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {photos} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  album_id bigint(20) unsigned NOT NULL,
  drive_file_id varchar(64) NOT NULL,
  name varchar(255) NOT NULL DEFAULT \'\',
  is_intern tinyint(1) NOT NULL DEFAULT 0,
  width int(11) NOT NULL DEFAULT 0,
  height int(11) NOT NULL DEFAULT 0,
  taken_at datetime DEFAULT NULL,
  md5 varchar(64) NOT NULL DEFAULT \'\',
  file_key char(32) NOT NULL,
  status varchar(10) NOT NULL DEFAULT \'pending\',
  error varchar(255) NOT NULL DEFAULT \'\',
  PRIMARY KEY (id),
  UNIQUE KEY drive_file_id (drive_file_id),
  KEY album_id (album_id),
  KEY status (status)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {point_catalog} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  points INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  sort INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE TABLE IF NOT EXISTS {points} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  points INTEGER NOT NULL,
  reason TEXT NOT NULL DEFAULT \'\',
  catalog_id INTEGER DEFAULT NULL,
  entry_date TEXT NOT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  deleted_at TEXT DEFAULT NULL,
  deleted_by INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {points}_user_id ON {points} (user_id)',
                    'CREATE TABLE IF NOT EXISTS {penalties} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  amount_cents INTEGER NOT NULL,
  reason TEXT NOT NULL DEFAULT \'\',
  entry_date TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT \'open\',
  paid_at TEXT DEFAULT NULL,
  paid_marked_by INTEGER DEFAULT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  deleted_at TEXT DEFAULT NULL,
  deleted_by INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {penalties}_user_id ON {penalties} (user_id)',
                    'CREATE TABLE IF NOT EXISTS {events} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  start_date TEXT NOT NULL,
  start_time TEXT DEFAULT NULL,
  end_date TEXT DEFAULT NULL,
  end_time TEXT DEFAULT NULL,
  location TEXT NOT NULL DEFAULT \'\',
  description TEXT NOT NULL DEFAULT \'\',
  url TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {events}_start_date ON {events} (start_date)',
                    'CREATE TABLE IF NOT EXISTS {albums} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  drive_id TEXT NOT NULL UNIQUE,
  year TEXT NOT NULL DEFAULT \'\',
  title TEXT NOT NULL DEFAULT \'\',
  sort_date TEXT NOT NULL,
  synced_at TEXT NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {photos} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  album_id INTEGER NOT NULL,
  drive_file_id TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL DEFAULT \'\',
  is_intern INTEGER NOT NULL DEFAULT 0,
  width INTEGER NOT NULL DEFAULT 0,
  height INTEGER NOT NULL DEFAULT 0,
  taken_at TEXT DEFAULT NULL,
  md5 TEXT NOT NULL DEFAULT \'\',
  file_key TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT \'pending\',
  error TEXT NOT NULL DEFAULT \'\'
)',
                    'CREATE INDEX IF NOT EXISTS {photos}_album_id ON {photos} (album_id)',
                    'CREATE INDEX IF NOT EXISTS {photos}_status ON {photos} (status)',
                ],
            ],
            // Fehlversuche je Bild: fehlgeschlagene Bilder werden beim Abgleich erneut versucht, höchstens 5-mal.
            2 => [
                'mysql' => ['ALTER TABLE {photos} ADD COLUMN attempts int(11) NOT NULL DEFAULT 0'],
                'sqlite' => ['ALTER TABLE {photos} ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0'],
            ],
            // Punktefaktor der Rolle beim Buchen (Issue #28): zählt points × factor.
            3 => [
                'mysql' => ['ALTER TABLE {points} ADD COLUMN factor decimal(4,2) NOT NULL DEFAULT 1.00'],
                'sqlite' => ['ALTER TABLE {points} ADD COLUMN factor REAL NOT NULL DEFAULT 1'],
            ],
            // Web Push (Issue #19): Abos der Geräte (user_id 0 = Gast) und Warteschlange für den Versand.
            // Nicht in Sicherungen: Abos gehören zu den Schlüsseln dieser Installation.
            4 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {push_subscriptions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  endpoint text NOT NULL,
  endpoint_hash char(64) NOT NULL,
  p256dh varchar(100) NOT NULL,
  auth varchar(40) NOT NULL,
  types varchar(255) NOT NULL DEFAULT \'\',
  details tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  last_sent_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  KEY user_id (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {push_queue} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subscription_id bigint(20) unsigned NOT NULL,
  payload text NOT NULL,
  urgency varchar(10) NOT NULL DEFAULT \'normal\',
  ttl int(11) NOT NULL DEFAULT 86400,
  attempts int(11) NOT NULL DEFAULT 0,
  next_try datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY next_try (next_try),
  KEY subscription_id (subscription_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {push_subscriptions} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL DEFAULT 0,
  endpoint TEXT NOT NULL,
  endpoint_hash TEXT NOT NULL,
  p256dh TEXT NOT NULL,
  auth TEXT NOT NULL,
  types TEXT NOT NULL DEFAULT \'\',
  details INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  last_sent_at TEXT DEFAULT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {push_subscriptions}_endpoint_hash ON {push_subscriptions} (endpoint_hash)',
                    'CREATE INDEX IF NOT EXISTS {push_subscriptions}_user_id ON {push_subscriptions} (user_id)',
                    'CREATE TABLE IF NOT EXISTS {push_queue} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  subscription_id INTEGER NOT NULL,
  payload TEXT NOT NULL,
  urgency TEXT NOT NULL DEFAULT \'normal\',
  ttl INTEGER NOT NULL DEFAULT 86400,
  attempts INTEGER NOT NULL DEFAULT 0,
  next_try TEXT NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {push_queue}_next_try ON {push_queue} (next_try)',
                    'CREATE INDEX IF NOT EXISTS {push_queue}_subscription_id ON {push_queue} (subscription_id)',
                ],
            ],
            // Dienstgrade (Issue #9): Liste mit Reihenfolge und optionaler Punkteschwelle, zugewiesener Dienstgrad je
            // Mitglied (der Kern hat keine Benutzer-Optionen) und Verlauf mit den Titeln als Momentaufnahme.
            5 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {ranks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(60) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  min_points int(11) DEFAULT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {member_ranks} (
  user_id bigint(20) unsigned NOT NULL,
  rank_id bigint(20) unsigned NOT NULL,
  assigned_at datetime NOT NULL,
  PRIMARY KEY (user_id),
  KEY rank_id (rank_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {rank_history} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  from_rank_id bigint(20) unsigned DEFAULT NULL,
  to_rank_id bigint(20) unsigned DEFAULT NULL,
  from_title varchar(60) NOT NULL DEFAULT \'\',
  to_title varchar(60) NOT NULL DEFAULT \'\',
  kind varchar(12) NOT NULL,
  points_at_change decimal(10,2) DEFAULT NULL,
  reason varchar(255) NOT NULL DEFAULT \'\',
  changed_by bigint(20) unsigned NOT NULL,
  changed_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {ranks} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  min_points INTEGER DEFAULT NULL,
  active INTEGER NOT NULL DEFAULT 1
)',
                    'CREATE TABLE IF NOT EXISTS {member_ranks} (
  user_id INTEGER PRIMARY KEY,
  rank_id INTEGER NOT NULL,
  assigned_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {member_ranks}_rank_id ON {member_ranks} (rank_id)',
                    'CREATE TABLE IF NOT EXISTS {rank_history} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  from_rank_id INTEGER DEFAULT NULL,
  to_rank_id INTEGER DEFAULT NULL,
  from_title TEXT NOT NULL DEFAULT \'\',
  to_title TEXT NOT NULL DEFAULT \'\',
  kind TEXT NOT NULL,
  points_at_change REAL DEFAULT NULL,
  reason TEXT NOT NULL DEFAULT \'\',
  changed_by INTEGER NOT NULL,
  changed_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {rank_history}_user_id ON {rank_history} (user_id)',
                ],
            ],
            // Titel (Issue #22): Ehrentitel und Ämter, unabhängig von Dienstgrad und Punkten; mehrere je Mitglied.
            6 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {titles} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(60) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {member_titles} (
  user_id bigint(20) unsigned NOT NULL,
  title_id bigint(20) unsigned NOT NULL,
  assigned_at datetime NOT NULL,
  PRIMARY KEY (user_id, title_id),
  KEY title_id (title_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {titles} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1
)',
                    'CREATE TABLE IF NOT EXISTS {member_titles} (
  user_id INTEGER NOT NULL,
  title_id INTEGER NOT NULL,
  assigned_at TEXT NOT NULL,
  PRIMARY KEY (user_id, title_id)
)',
                    'CREATE INDEX IF NOT EXISTS {member_titles}_title_id ON {member_titles} (title_id)',
                ],
            ],
            // Anwesenheit (Issue #21): Listen je Termin (aus dem Kalender oder frei) mit Titel und Datum als
            // Momentaufnahme, Status je Person, Punkte aus dem Vorschlag mit der ID der Liste.
            7 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {attendance_lists} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(10) NOT NULL,
  event_key varchar(64) NOT NULL,
  title varchar(191) NOT NULL,
  event_date date NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY event (source, event_key),
  KEY event_date (event_date)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {attendance_entries} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  status varchar(15) NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY list_user (list_id, user_id),
  KEY user_id (user_id)
) {options}',
                    // Eine Anweisung: wird übersprungen, wenn die Spalte schon da ist (wiederholbar).
                    'ALTER TABLE {points} ADD COLUMN attendance_id bigint(20) unsigned DEFAULT NULL, ADD KEY attendance_id (attendance_id)',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {attendance_lists} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  source TEXT NOT NULL,
  event_key TEXT NOT NULL,
  title TEXT NOT NULL,
  event_date TEXT NOT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {attendance_lists}_event ON {attendance_lists} (source, event_key)',
                    'CREATE INDEX IF NOT EXISTS {attendance_lists}_event_date ON {attendance_lists} (event_date)',
                    'CREATE TABLE IF NOT EXISTS {attendance_entries} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  list_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  status TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {attendance_entries}_list_user ON {attendance_entries} (list_id, user_id)',
                    'CREATE INDEX IF NOT EXISTS {attendance_entries}_user_id ON {attendance_entries} (user_id)',
                    'ALTER TABLE {points} ADD COLUMN attendance_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {points}_attendance_id ON {points} (attendance_id)',
                ],
            ],
            // Dokumente (Issue #2): Kategorien mit fester Reihenfolge und Dateien mit Stand und Sichtbarkeit. Die Dateien
            // liegen geschützt in der Dateiablage (zufälliger Name in file); version wechselt mit jeder neuen Fassung.
            8 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {doc_categories} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {documents} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  category_id bigint(20) unsigned DEFAULT NULL,
  doc_date date NOT NULL,
  visibility varchar(10) NOT NULL,
  file varchar(64) NOT NULL,
  ext varchar(5) NOT NULL,
  size bigint(20) unsigned NOT NULL,
  version varchar(16) NOT NULL,
  uploaded_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY category_id (category_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {doc_categories} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE TABLE IF NOT EXISTS {documents} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  category_id INTEGER DEFAULT NULL,
  doc_date TEXT NOT NULL,
  visibility TEXT NOT NULL,
  file TEXT NOT NULL,
  ext TEXT NOT NULL,
  size INTEGER NOT NULL,
  version TEXT NOT NULL,
  uploaded_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {documents}_category_id ON {documents} (category_id)',
                ],
            ],
            // Abzeichen der Dienstgrade (Issue #17): Name der Dateien in der geschützten Ablage (abzeichen/), ursprüngliches
            // Format und Fassung (wechselt mit jedem Hochladen, damit die Adresse). Leer = kein Abzeichen.
            9 => [
                'mysql' => [
                    "ALTER TABLE {ranks} ADD COLUMN badge_file varchar(40) NOT NULL DEFAULT ''",
                    "ALTER TABLE {ranks} ADD COLUMN badge_ext varchar(5) NOT NULL DEFAULT ''",
                    "ALTER TABLE {ranks} ADD COLUMN badge_version varchar(16) NOT NULL DEFAULT ''",
                ],
                'sqlite' => [
                    "ALTER TABLE {ranks} ADD COLUMN badge_file TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {ranks} ADD COLUMN badge_ext TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {ranks} ADD COLUMN badge_version TEXT NOT NULL DEFAULT ''",
                ],
            ],
            // Schwarzes Brett (Issue #5): dringende Nachrichten, gültig bis expires_at (anfangs fest 24 Stunden, seit Issue #172
            // frei wählbar; Titel, Verlauf usw. in Migration 29).
            10 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {board_messages} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  body text NOT NULL,
  author_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY expires_at (expires_at)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {board_messages} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  body TEXT NOT NULL,
  author_id INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {board_messages}_expires_at ON {board_messages} (expires_at)',
                ],
            ],
            // Umfragen (Issue #4): eine Frage je Umfrage. poll_votes hält fest, wer teilgenommen hat (für has_voted und die
            // Erinnerung); poll_answers die Antworten, je Teilnahme unter einem Pseudonym (vote_ref, HMAC der Benutzer-ID mit
            // dem Geheimnis der Installation). user_id nur bei namentlichen Umfragen, sonst NULL; keine Zeitstempel und keine
            // laufende Nummer, damit sich anonyme Antworten nicht über die Reihenfolge zuordnen lassen. option_id 0 = Freitext.
            11 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {polls} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  description text NOT NULL,
  type varchar(10) NOT NULL,
  anonymous tinyint(1) NOT NULL DEFAULT 0,
  results varchar(12) NOT NULL,
  ends_at datetime DEFAULT NULL,
  closed_at datetime DEFAULT NULL,
  reminded_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY ends_at (ends_at)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {poll_options} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  poll_id bigint(20) unsigned NOT NULL,
  title varchar(191) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY poll_id (poll_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {poll_votes} (
  poll_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  voted_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (poll_id, user_id),
  KEY user_id (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {poll_answers} (
  poll_id bigint(20) unsigned NOT NULL,
  vote_ref varchar(64) NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  option_id bigint(20) unsigned NOT NULL DEFAULT 0,
  answer_text text NOT NULL,
  PRIMARY KEY (poll_id, vote_ref, option_id),
  KEY user_id (user_id),
  KEY vote_ref (vote_ref)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {polls} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  description TEXT NOT NULL,
  type TEXT NOT NULL,
  anonymous INTEGER NOT NULL DEFAULT 0,
  results TEXT NOT NULL,
  ends_at TEXT DEFAULT NULL,
  closed_at TEXT DEFAULT NULL,
  reminded_at TEXT DEFAULT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {polls}_ends_at ON {polls} (ends_at)',
                    'CREATE TABLE IF NOT EXISTS {poll_options} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  poll_id INTEGER NOT NULL,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE INDEX IF NOT EXISTS {poll_options}_poll_id ON {poll_options} (poll_id)',
                    'CREATE TABLE IF NOT EXISTS {poll_votes} (
  poll_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  voted_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (poll_id, user_id)
)',
                    'CREATE INDEX IF NOT EXISTS {poll_votes}_user_id ON {poll_votes} (user_id)',
                    'CREATE TABLE IF NOT EXISTS {poll_answers} (
  poll_id INTEGER NOT NULL,
  vote_ref TEXT NOT NULL,
  user_id INTEGER DEFAULT NULL,
  option_id INTEGER NOT NULL DEFAULT 0,
  answer_text TEXT NOT NULL,
  PRIMARY KEY (poll_id, vote_ref, option_id)
) WITHOUT ROWID',
                    'CREATE INDEX IF NOT EXISTS {poll_answers}_user_id ON {poll_answers} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {poll_answers}_vote_ref ON {poll_answers} (vote_ref)',
                ],
            ],
            // Geburtstage (Issue #1): einer je Konto. year optional (NULL = ohne Jahr); visible = anderen Mitgliedern zeigen,
            // show_age = Alter anzeigen. last_notified: Tag (Zeitzone der Kompanie, Y-m-d), für den die Benachrichtigung
            // schon beansprucht wurde (gegen doppelten Versand bei wiederholten Läufen).
            12 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {birthdays} (
  user_id bigint(20) unsigned NOT NULL,
  month tinyint(2) unsigned NOT NULL,
  day tinyint(2) unsigned NOT NULL,
  year smallint(4) unsigned DEFAULT NULL,
  visible tinyint(1) NOT NULL DEFAULT 1,
  show_age tinyint(1) NOT NULL DEFAULT 0,
  last_notified date DEFAULT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id),
  KEY month_day (month, day)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {birthdays} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  month INTEGER NOT NULL,
  day INTEGER NOT NULL,
  year INTEGER DEFAULT NULL,
  visible INTEGER NOT NULL DEFAULT 1,
  show_age INTEGER NOT NULL DEFAULT 0,
  last_notified TEXT DEFAULT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {birthdays}_month_day ON {birthdays} (month, day)',
                ],
            ],
            // Inventar (Issue #6): ein Ort je Eintrag (gleiches Material an zwei Orten = zwei Einträge). quantity mit drei
            // Nachkommastellen; optionale Texte leer statt NULL. Gelöschte Einträge bleiben mit deleted_at stehen, damit der
            // Verlauf lesbar bleibt. inventory_log: genau ein Eintrag je Änderung und betroffenem Eintrag; changes als JSON
            // (Feld => {old, new}, beim Umlagern zusätzlich move), title, unit und location als Momentaufnahme.
            13 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(100) NOT NULL,
  category varchar(100) NOT NULL DEFAULT \'\',
  quantity decimal(15,3) NOT NULL DEFAULT 0,
  unit varchar(20) NOT NULL DEFAULT \'\',
  location varchar(100) NOT NULL,
  note text NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  deleted_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY deleted_at (deleted_at)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {inventory_log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL,
  action varchar(10) NOT NULL,
  changes text NOT NULL,
  reason varchar(255) NOT NULL DEFAULT \'\',
  title varchar(100) NOT NULL,
  unit varchar(20) NOT NULL DEFAULT \'\',
  location varchar(100) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY item_id (item_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_items} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT \'\',
  quantity NUMERIC NOT NULL DEFAULT 0,
  unit TEXT NOT NULL DEFAULT \'\',
  location TEXT NOT NULL,
  note TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT DEFAULT NULL,
  deleted_by INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {inventory_items}_deleted_at ON {inventory_items} (deleted_at)',
                    'CREATE TABLE IF NOT EXISTS {inventory_log} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  item_id INTEGER NOT NULL,
  action TEXT NOT NULL,
  changes TEXT NOT NULL,
  reason TEXT NOT NULL DEFAULT \'\',
  title TEXT NOT NULL,
  unit TEXT NOT NULL DEFAULT \'\',
  location TEXT NOT NULL,
  user_id INTEGER NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {inventory_log}_item_id ON {inventory_log} (item_id)',
                ],
            ],
            // Zusatzrollen (Issue #66): Die Grundrolle bleibt, wo sie war (Standalone users.level, WordPress Benutzer-Option);
            // hier stehen nur die zusätzlichen Rollen, beliebig viele je Person, in beiden Varianten im Kern. role: Schlüssel
            // aus Domain\RoleService (höchstens Auth\Roles::KEY_MAX Zeichen).
            14 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {member_roles} (
  user_id bigint(20) unsigned NOT NULL,
  role varchar(10) NOT NULL,
  assigned_at datetime NOT NULL,
  PRIMARY KEY (user_id, role),
  KEY role (role)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {member_roles} (
  user_id INTEGER NOT NULL,
  role TEXT NOT NULL,
  assigned_at TEXT NOT NULL,
  PRIMARY KEY (user_id, role)
)',
                    'CREATE INDEX IF NOT EXISTS {member_roles}_role ON {member_roles} (role)',
                ],
            ],
            // Fehlermeldungen (Issue #64): Warteschlange bis zum Versand an die Betreuer (project-cockpit). report: die
            // Angaben als JSON (Beschreibung, Erwartung, Seite, Version, Gerät, Rolle, ggf. Name, letzte Fehlermeldung).
            // Das Bildschirmfoto als Base64 in derselben Zeile (höchstens 2 MB, ohne Dateien neben der Datenbank: Löschen
            // nach dem Versand, nach 7 Tagen oder mit dem Konto entfernt alles auf einmal). user_id nur, wenn der Name
            // mitgeschickt wird (sonst 0), damit die Meldung mit dem Konto gelöscht wird. Nicht in Sicherungen.
            15 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {bug_reports} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(32) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  report text NOT NULL,
  screenshot mediumtext DEFAULT NULL,
  screenshot_type varchar(20) NOT NULL DEFAULT \'\',
  attempts int(11) NOT NULL DEFAULT 0,
  last_error varchar(255) NOT NULL DEFAULT \'\',
  created_at int(11) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uuid (uuid),
  KEY user_id (user_id),
  KEY created_at (created_at)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {bug_reports} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  uuid TEXT NOT NULL,
  user_id INTEGER NOT NULL DEFAULT 0,
  report TEXT NOT NULL,
  screenshot TEXT DEFAULT NULL,
  screenshot_type TEXT NOT NULL DEFAULT \'\',
  attempts INTEGER NOT NULL DEFAULT 0,
  last_error TEXT NOT NULL DEFAULT \'\',
  created_at INTEGER NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {bug_reports}_uuid ON {bug_reports} (uuid)',
                    'CREATE INDEX IF NOT EXISTS {bug_reports}_user_id ON {bug_reports} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {bug_reports}_created_at ON {bug_reports} (created_at)',
                ],
            ],
            // Fotos der Mitglieder: eines je Konto, als JPEG (Base64) in 128 (small) und 480 Pixeln (large). In der Datenbank
            // statt in der Dateiablage, damit das Löschen eines Kontos (UserData::purge, auch im WordPress-Netzwerk) sie
            // sicher mitnimmt und die Sicherung sie enthält. version wechselt mit jedem Hochladen (Adresse des Fotos).
            16 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {member_photos} (
  user_id bigint(20) unsigned NOT NULL,
  version varchar(32) NOT NULL,
  small mediumtext NOT NULL,
  large mediumtext NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {member_photos} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  version TEXT NOT NULL,
  small TEXT NOT NULL,
  large TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Ämter (Issue #112): Gruppen, Ämter, Amtszeiten (Jahre) und ihre Inhaber. Ein Inhaber ist ein Konto (user_id) oder
            // ein freier Name; name ist bei Konten die Momentaufnahme und bleibt stehen, wenn das Konto gelöscht wird
            // (user_id wird dann NULL). kind: period (Zeitraum, end_year NULL = bis heute) oder point (ein Jahr, z. B. eine
            // Ehrung). offices.title_id verknüpft ein Amt mit einem Titel, der mit laufenden Amtszeiten vergeben wird.
            17 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {office_groups} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(60) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {offices} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_id bigint(20) unsigned DEFAULT NULL,
  title varchar(60) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  title_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY group_id (group_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {office_terms} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  office_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL DEFAULT \'period\',
  start_year int(11) NOT NULL,
  end_year int(11) DEFAULT NULL,
  note varchar(100) NOT NULL DEFAULT \'\',
  PRIMARY KEY (id),
  KEY office_id (office_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {office_holders} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  term_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  name varchar(191) NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY term_id (term_id),
  KEY user_id (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {office_groups} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE TABLE IF NOT EXISTS {offices} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  group_id INTEGER DEFAULT NULL,
  title TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  title_id INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {offices}_group_id ON {offices} (group_id)',
                    'CREATE TABLE IF NOT EXISTS {office_terms} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  office_id INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT \'period\',
  start_year INTEGER NOT NULL,
  end_year INTEGER DEFAULT NULL,
  note TEXT NOT NULL DEFAULT \'\'
)',
                    'CREATE INDEX IF NOT EXISTS {office_terms}_office_id ON {office_terms} (office_id)',
                    'CREATE TABLE IF NOT EXISTS {office_holders} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  term_id INTEGER NOT NULL,
  user_id INTEGER DEFAULT NULL,
  name TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE INDEX IF NOT EXISTS {office_holders}_term_id ON {office_holders} (term_id)',
                    'CREATE INDEX IF NOT EXISTS {office_holders}_user_id ON {office_holders} (user_id)',
                ],
            ],
            // Fotos der Mitglieder zusätzlich in 1024 Pixeln (xlarge) für die vergrößerte Ansicht. Ohne Vorgabe (NULL):
            // Fotos von vorher haben diese Fassung erst nach erneutem Hochladen; die App nimmt bis dahin die 480er.
            18 => [
                'mysql' => ['ALTER TABLE {member_photos} ADD COLUMN xlarge mediumtext DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {member_photos} ADD COLUMN xlarge TEXT DEFAULT NULL'],
            ],
            // Ehemalige Mitglieder: ausgetreten, verstorben oder sonst ausgeschieden. Das Konto bleibt mit allen Daten, hat
            // aber die Rolle Gast (Port\UserDirectory::deactivate). reason: left | deceased | other; joined_on und left_on:
            // JJJJ-MM-TT, nur das Jahr (JJJJ) oder leer; founder: Gründungsmitglied. restore: Rollen und Ausnahmen bei den
            // Rechten von vorher als JSON, damit „Wieder aufnehmen“ den alten Stand herstellt.
            19 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {former_members} (
  user_id bigint(20) unsigned NOT NULL,
  reason varchar(10) NOT NULL,
  joined_on varchar(10) NOT NULL DEFAULT \'\',
  founder tinyint(1) NOT NULL DEFAULT 0,
  left_on varchar(10) NOT NULL DEFAULT \'\',
  restore text NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {former_members} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  reason TEXT NOT NULL,
  joined_on TEXT NOT NULL DEFAULT \'\',
  founder INTEGER NOT NULL DEFAULT 0,
  left_on TEXT NOT NULL DEFAULT \'\',
  restore TEXT NOT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Listen (Issue #121): gespeicherte Listen mit Titel, Spalten und Zeilen zum Drucken und als CSV. Spalten:
            // kind field (Wert aus der App, field nennt ihn) oder blank (leer zum Ausfüllen auf Papier). Zeilen: kind member
            // (Konto; user_id wird NULL, wenn das Konto gelöscht wird) oder free (name ist ein freier Name oder leer).
            // Werte der Mitglieder werden nicht gespeichert, sondern beim Lesen ermittelt.
            20 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {lists} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(120) NOT NULL,
  subtitle varchar(200) NOT NULL DEFAULT \'\',
  list_date date DEFAULT NULL,
  orientation varchar(10) NOT NULL DEFAULT \'portrait\',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {list_columns} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  kind varchar(10) NOT NULL DEFAULT \'blank\',
  field varchar(20) DEFAULT NULL,
  label varchar(60) NOT NULL DEFAULT \'\',
  width varchar(10) NOT NULL DEFAULT \'normal\',
  checkbox tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY list_id (list_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {list_rows} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  kind varchar(10) NOT NULL DEFAULT \'free\',
  user_id bigint(20) unsigned DEFAULT NULL,
  name varchar(100) NOT NULL DEFAULT \'\',
  PRIMARY KEY (id),
  KEY list_id (list_id),
  KEY user_id (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {lists} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  subtitle TEXT NOT NULL DEFAULT \'\',
  list_date TEXT DEFAULT NULL,
  orientation TEXT NOT NULL DEFAULT \'portrait\',
  created_by INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {list_columns} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  list_id INTEGER NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  kind TEXT NOT NULL DEFAULT \'blank\',
  field TEXT DEFAULT NULL,
  label TEXT NOT NULL DEFAULT \'\',
  width TEXT NOT NULL DEFAULT \'normal\',
  checkbox INTEGER NOT NULL DEFAULT 0
)',
                    'CREATE INDEX IF NOT EXISTS {list_columns}_list_id ON {list_columns} (list_id)',
                    'CREATE TABLE IF NOT EXISTS {list_rows} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  list_id INTEGER NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  kind TEXT NOT NULL DEFAULT \'free\',
  user_id INTEGER DEFAULT NULL,
  name TEXT NOT NULL DEFAULT \'\'
)',
                    'CREATE INDEX IF NOT EXISTS {list_rows}_list_id ON {list_rows} (list_id)',
                    'CREATE INDEX IF NOT EXISTS {list_rows}_user_id ON {list_rows} (user_id)',
                ],
            ],
            // Seite einer Person in der Mitgliederliste: Geburtstag (birthdays.profile) und Eintrittsjahr (join_years) zeigen
            // none (nicht), members (nur angemeldeten Mitgliedern) oder public (allen). Beides stellt nur die Person selbst
            // ein; Standard: nicht zeigen. join_years: Jahr des Eintritts aktiver Mitglieder, einer je Konto.
            21 => [
                'mysql' => [
                    "ALTER TABLE {birthdays} ADD COLUMN profile varchar(10) NOT NULL DEFAULT 'none'",
                    'CREATE TABLE IF NOT EXISTS {join_years} (
  user_id bigint(20) unsigned NOT NULL,
  year smallint(4) unsigned NOT NULL,
  profile varchar(10) NOT NULL DEFAULT \'none\',
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                ],
                'sqlite' => [
                    "ALTER TABLE {birthdays} ADD COLUMN profile TEXT NOT NULL DEFAULT 'none'",
                    'CREATE TABLE IF NOT EXISTS {join_years} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  year INTEGER NOT NULL,
  profile TEXT NOT NULL DEFAULT \'none\',
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Eintritt aktiver Mitglieder auch mit Tag und Monat: join_years.joined_on JJJJ-MM-TT, leer mit nur dem Jahr
            // (year bleibt in jedem Fall das Jahr).
            22 => [
                'mysql' => ["ALTER TABLE {join_years} ADD COLUMN joined_on varchar(10) NOT NULL DEFAULT ''"],
                'sqlite' => ["ALTER TABLE {join_years} ADD COLUMN joined_on TEXT NOT NULL DEFAULT ''"],
            ],
            // Seite in der Mitgliederliste: Standard ist jetzt „Mitgliedern anzeigen“ (members). Auch bestehende Geburtstage
            // und Eintritte mit none stellen auf members um (neue Einträge setzt das Programm selbst auf members).
            23 => [
                'mysql' => [
                    "UPDATE {birthdays} SET profile = 'members' WHERE profile = 'none'",
                    "UPDATE {join_years} SET profile = 'members' WHERE profile = 'none'",
                ],
                'sqlite' => [
                    "UPDATE {birthdays} SET profile = 'members' WHERE profile = 'none'",
                    "UPDATE {join_years} SET profile = 'members' WHERE profile = 'none'",
                ],
            ],
            // Fotos der Mitglieder zusätzlich in Originalauflösung (höchstens MemberPhotoService::MAX_EDGE) für die
            // Großansicht, die sie nach der 1024er nachlädt. Ohne Vorgabe (NULL): Fotos von vorher haben sie erst nach
            // erneutem Hochladen, ebenso wenn die Datenbank das große Foto nicht annimmt (max_allowed_packet).
            24 => [
                'mysql' => ['ALTER TABLE {member_photos} ADD COLUMN original mediumtext DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {member_photos} ADD COLUMN original TEXT DEFAULT NULL'],
            ],
            // Ämter (Issue #180): Haken „Ehrung“ an der Amtszeit, bei jeder Art. Bisher galt jedes einzelne Jahr (point) als
            // Ehrung; diese Einträge bekommen den Haken, damit der Zeitstrahl aussieht wie vorher.
            25 => [
                'mysql' => [
                    'ALTER TABLE {office_terms} ADD COLUMN honor tinyint(1) NOT NULL DEFAULT 0',
                    "UPDATE {office_terms} SET honor = 1 WHERE kind = 'point'",
                ],
                'sqlite' => [
                    'ALTER TABLE {office_terms} ADD COLUMN honor INTEGER NOT NULL DEFAULT 0',
                    "UPDATE {office_terms} SET honor = 1 WHERE kind = 'point'",
                ],
            ],
            // Ämter enden beim Ausscheiden (Issue #181): ended_for ist das Konto, für das die App das Ende beim Eintragen als
            // ehemalig gesetzt hat. Solange niemand die Amtszeit von Hand ändert, zieht eine Änderung des Austrittsdatums das
            // Ende nach.
            26 => [
                'mysql' => ['ALTER TABLE {office_terms} ADD COLUMN ended_for bigint(20) unsigned DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {office_terms} ADD COLUMN ended_for INTEGER DEFAULT NULL'],
            ],
            // Ämter (Issue #112): eigene Einzahl („Kapitän“ zu „Kapitäne“) für den Zeitstrahl einer Person; leer: wie bisher
            // der Name des verknüpften Titels bzw. die Bezeichnung.
            27 => [
                'mysql' => ["ALTER TABLE {offices} ADD COLUMN singular varchar(60) NOT NULL DEFAULT ''"],
                'sqlite' => ["ALTER TABLE {offices} ADD COLUMN singular TEXT NOT NULL DEFAULT ''"],
            ],
            // Nutzungsauswertung (Issue #175, Domain\ActivityService). Keine Inhalte, keine IP-Adressen, kein User-Agent; nicht
            // in Sicherungen. Zeiten als Unix-Zeit.
            // - activity: wer wann welchen Bereich wie genutzt hat (nur mit Erfassung je Person, 90 Tage, mit dem Konto gelöscht);
            // - activity_last: zuletzt aktiv, eine Zeile je Konto (nur mit Erfassung je Person, mit dem Konto gelöscht);
            // - activity_seen: zuletzt gesehen je Pseudonym (HMAC der Benutzer-ID) und Bereich, 31 Tage, für die Zahl aktiver
            //   Nutzer und Personen je Bereich;
            // - activity_daily: Tageszahlen ohne Personenbezug je Bereich (Personen, Aktionen); Tag in Ortszeit JJJJ-MM-TT.
            // In beiden steht area '_all' für irgendeinen Bereich.
            28 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {activity} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  area varchar(20) NOT NULL,
  action varchar(10) NOT NULL,
  at int(11) NOT NULL,
  PRIMARY KEY (id),
  KEY user_at (user_id, at),
  KEY at (at)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {activity_last} (
  user_id bigint(20) unsigned NOT NULL,
  at int(11) NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {activity_seen} (
  token char(32) NOT NULL,
  area varchar(20) NOT NULL,
  at int(11) NOT NULL,
  PRIMARY KEY (token, area),
  KEY area_at (area, at)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {activity_daily} (
  day varchar(10) NOT NULL,
  area varchar(20) NOT NULL,
  users int(11) NOT NULL DEFAULT 0,
  actions int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (day, area)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {activity} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  area TEXT NOT NULL,
  action TEXT NOT NULL,
  at INTEGER NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {activity}_user_at ON {activity} (user_id, at)',
                    'CREATE INDEX IF NOT EXISTS {activity}_at ON {activity} (at)',
                    'CREATE TABLE IF NOT EXISTS {activity_last} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  at INTEGER NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {activity_seen} (
  token TEXT NOT NULL,
  area TEXT NOT NULL,
  at INTEGER NOT NULL,
  PRIMARY KEY (token, area)
)',
                    'CREATE INDEX IF NOT EXISTS {activity_seen}_area_at ON {activity_seen} (area, at)',
                    'CREATE TABLE IF NOT EXISTS {activity_daily} (
  day TEXT NOT NULL,
  area TEXT NOT NULL,
  users INTEGER NOT NULL DEFAULT 0,
  actions INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (day, area)
)',
                ],
            ],
            // Schwarzes Brett (Issue #172): Titel, formatierter Inhalt (bereinigtes HTML), vorzeitiges Löschen mit Konto und
            // Zeitpunkt (deleted_at/deleted_by; expires_at wird dabei auf den Zeitpunkt gesetzt, damit auch ältere Versionen
            // die Nachricht nicht mehr zeigen). Bestehende Nachrichten (reiner Text) werden HTML-escaped, Zeilenumbrüche zu
            // <br>, und bekommen als Titel ihre erste Zeile (höchstens 80 Zeichen). In MySQL longtext statt text (höchstens
            // 64 KB); SQLite hat für TEXT keine eigene Grenze. title ist NULL-fähig, damit ältere Versionen weiter schreiben
            // können (MySQL erlaubt für longtext keinen Standardwert).
            // Dazu: Signaturen je Konto (user_signatures), Bilder in formatierten Inhalten (rich_images, Base64 wie die Fotos
            // der Mitglieder; owner_type signature, board oder draft für noch nicht gespeicherte), Änderungsverfolgung
            // (board_message_revisions, ohne Fremdschlüssel: überdauert das Löschen der Nachricht), Mailversand je
            // Empfänger (board_mails: Warteschlange und Protokoll) und Einstellungen je Konto (user_settings, z. B.
            // board_mail = 0 für „keine Mails vom Brett“).
            // Die erste Zeile über INSTR/LEFT statt SUBSTRING_INDEX: Das gibt es in der SQLite-Integration von WordPress nicht.
            29 => [
                'mysql' => [
                    'ALTER TABLE {board_messages} ADD COLUMN title longtext DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN deleted_at datetime DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN deleted_by bigint(20) unsigned DEFAULT NULL',
                    'ALTER TABLE {board_messages} MODIFY body longtext NOT NULL',
                    "UPDATE {board_messages} SET
  title = COALESCE(NULLIF(CASE WHEN CHAR_LENGTH(TRIM(LEFT(REPLACE(body, CHAR(13), ''), INSTR(CONCAT(REPLACE(body, CHAR(13), ''), CHAR(10)), CHAR(10)) - 1))) > 80
    THEN CONCAT(LEFT(TRIM(LEFT(REPLACE(body, CHAR(13), ''), INSTR(CONCAT(REPLACE(body, CHAR(13), ''), CHAR(10)), CHAR(10)) - 1)), 79), '…')
    ELSE TRIM(LEFT(REPLACE(body, CHAR(13), ''), INSTR(CONCAT(REPLACE(body, CHAR(13), ''), CHAR(10)), CHAR(10)) - 1)) END, ''), 'Nachricht'),
  body = CONCAT('<p>', REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(body, CHAR(13), ''), '&', '&amp;'), '<', '&lt;'), '>', '&gt;'), CHAR(10), '<br>'), '</p>')
WHERE title IS NULL",
                    'CREATE TABLE IF NOT EXISTS {user_signatures} (
  user_id bigint(20) unsigned NOT NULL,
  content longtext NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {rich_images} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid varchar(32) NOT NULL,
  owner_type varchar(20) NOT NULL,
  owner_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  mime varchar(20) NOT NULL,
  width int(11) NOT NULL,
  height int(11) NOT NULL,
  bytes bigint(20) unsigned NOT NULL,
  data longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uid (uid),
  KEY owner (owner_type, owner_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {board_message_revisions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  message_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  action varchar(20) NOT NULL,
  before_value longtext DEFAULT NULL,
  after_value longtext DEFAULT NULL,
  PRIMARY KEY (id),
  KEY message_id (message_id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {board_mails} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  message_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  email varchar(191) NOT NULL,
  status varchar(10) NOT NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  error text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY message_id (message_id),
  KEY status (status)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {user_settings} (
  user_id bigint(20) unsigned NOT NULL,
  name varchar(64) NOT NULL,
  value text NOT NULL,
  PRIMARY KEY (user_id, name)
) {options}',
                ],
                'sqlite' => [
                    'ALTER TABLE {board_messages} ADD COLUMN title TEXT DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN deleted_at TEXT DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN deleted_by INTEGER DEFAULT NULL',
                    "UPDATE {board_messages} SET
  title = COALESCE(NULLIF(CASE WHEN length(trim(substr(replace(body, char(13), ''), 1, instr(replace(body, char(13), '') || char(10), char(10)) - 1))) > 80
    THEN substr(trim(substr(replace(body, char(13), ''), 1, instr(replace(body, char(13), '') || char(10), char(10)) - 1)), 1, 79) || '…'
    ELSE trim(substr(replace(body, char(13), ''), 1, instr(replace(body, char(13), '') || char(10), char(10)) - 1)) END, ''), 'Nachricht'),
  body = '<p>' || replace(replace(replace(replace(replace(body, char(13), ''), '&', '&amp;'), '<', '&lt;'), '>', '&gt;'), char(10), '<br>') || '</p>'
WHERE title IS NULL",
                    'CREATE TABLE IF NOT EXISTS {user_signatures} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  content TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {rich_images} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  uid TEXT NOT NULL,
  owner_type TEXT NOT NULL,
  owner_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  mime TEXT NOT NULL,
  width INTEGER NOT NULL,
  height INTEGER NOT NULL,
  bytes INTEGER NOT NULL,
  data TEXT NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {rich_images}_uid ON {rich_images} (uid)',
                    'CREATE INDEX IF NOT EXISTS {rich_images}_owner ON {rich_images} (owner_type, owner_id)',
                    'CREATE TABLE IF NOT EXISTS {board_message_revisions} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  message_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  action TEXT NOT NULL,
  before_value TEXT DEFAULT NULL,
  after_value TEXT DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {board_message_revisions}_message_id ON {board_message_revisions} (message_id)',
                    'CREATE TABLE IF NOT EXISTS {board_mails} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  message_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  email TEXT NOT NULL,
  status TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  error TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {board_mails}_message_id ON {board_mails} (message_id)',
                    'CREATE INDEX IF NOT EXISTS {board_mails}_status ON {board_mails} (status)',
                    'CREATE TABLE IF NOT EXISTS {user_settings} (
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  value TEXT NOT NULL,
  PRIMARY KEY (user_id, name)
)',
                ],
            ],
            // Videos in der Galerie (Issue #182): media 'image' oder 'video'; bei Videos Dateityp, Größe in Bytes und Dauer aus
            // Drive. Abgespielt wird aus Drive (GalleryService::deliverVideo), gespeichert wird nur das Vorschaubild.
            30 => [
                'mysql' => [
                    "ALTER TABLE {photos} ADD COLUMN media varchar(10) NOT NULL DEFAULT 'image'",
                    "ALTER TABLE {photos} ADD COLUMN mime varchar(100) NOT NULL DEFAULT ''",
                    'ALTER TABLE {photos} ADD COLUMN bytes bigint(20) unsigned NOT NULL DEFAULT 0',
                    'ALTER TABLE {photos} ADD COLUMN duration_ms bigint(20) unsigned NOT NULL DEFAULT 0',
                ],
                'sqlite' => [
                    "ALTER TABLE {photos} ADD COLUMN media TEXT NOT NULL DEFAULT 'image'",
                    "ALTER TABLE {photos} ADD COLUMN mime TEXT NOT NULL DEFAULT ''",
                    'ALTER TABLE {photos} ADD COLUMN bytes INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE {photos} ADD COLUMN duration_ms INTEGER NOT NULL DEFAULT 0',
                ],
            ],
            // Kontaktangaben, die es in den Benutzerkonten nicht gibt: die Handynummer, die jede Person unter Meins → Konto
            // selbst pflegt. Eine Zeile je Konto; UserData::purge löscht sie mit dem Konto, die Sicherung enthält sie.
            31 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {member_contacts} (
  user_id bigint(20) unsigned NOT NULL,
  phone varchar(30) NOT NULL DEFAULT \'\',
  updated_at datetime NOT NULL,
  PRIMARY KEY (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {member_contacts} (
  user_id INTEGER NOT NULL PRIMARY KEY,
  phone TEXT NOT NULL DEFAULT \'\',
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // E-Mails aus der Verwaltung (Bereich mail, Recht send_mail): eine Zeile je geschriebener Mail mit Betreff,
            // formatiertem Inhalt (bereinigtes HTML) und der Auswahl der Empfänger (JSON: Rollen, Mitglieder und freie
            // Adressen je An, Cc und Bcc); mailing_recipients ist Warteschlange und Protokoll je Empfänger (field to, cc
            // oder bcc; user_id 0 bei freien Adressen).
            32 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {mailings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  author_id bigint(20) unsigned NOT NULL,
  subject varchar(255) NOT NULL,
  body longtext NOT NULL,
  selection longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY created_at (created_at)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {mailing_recipients} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  mailing_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(3) NOT NULL,
  name varchar(191) NOT NULL DEFAULT \'\',
  email varchar(191) NOT NULL,
  status varchar(10) NOT NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  error text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY mailing_id (mailing_id),
  KEY status (status)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {mailings} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  author_id INTEGER NOT NULL,
  subject TEXT NOT NULL,
  body TEXT NOT NULL,
  selection TEXT NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {mailings}_created_at ON {mailings} (created_at)',
                    'CREATE TABLE IF NOT EXISTS {mailing_recipients} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  mailing_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL DEFAULT 0,
  field TEXT NOT NULL,
  name TEXT NOT NULL DEFAULT \'\',
  email TEXT NOT NULL,
  status TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  error TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {mailing_recipients}_mailing_id ON {mailing_recipients} (mailing_id)',
                    'CREATE INDEX IF NOT EXISTS {mailing_recipients}_status ON {mailing_recipients} (status)',
                ],
            ],
            // Dateianhänge am Schwarzen Brett und an E-Mails aus der Verwaltung (AttachmentService): Datei geschützt in der
            // Dateiablage (anhaenge/anh-<uid>.bin), hier Besitzer (draft, board, mail), Name, Typ und Größe.
            33 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {attachments} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid varchar(32) NOT NULL,
  owner_type varchar(20) NOT NULL,
  owner_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  name varchar(255) NOT NULL,
  mime varchar(100) NOT NULL,
  bytes bigint(20) unsigned NOT NULL,
  file varchar(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uid (uid),
  KEY owner (owner_type, owner_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {attachments} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  uid TEXT NOT NULL,
  owner_type TEXT NOT NULL,
  owner_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  mime TEXT NOT NULL,
  bytes INTEGER NOT NULL,
  file TEXT NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {attachments}_uid ON {attachments} (uid)',
                    'CREATE INDEX IF NOT EXISTS {attachments}_owner ON {attachments} (owner_type, owner_id)',
                ],
            ],
            // Handynummern einheitlich schreiben wie die App sie jetzt speichert (packages/frontend/src/phone.ts):
            // +491716438655 → +49 171 6438655. Nur Nummern aus + und Ziffern; was schon Leerzeichen hat, bleibt.
            34 => self::phoneFormat(),
            // Postanschrift je Konto (Domain\Address) neben der Handynummer: Land als ISO-Code (DE), bei einem Land
            // außerhalb der Auswahl der Name in country_name. Alle Felder leer heißt keine Adresse.
            35 => [
                'mysql' => [
                    "ALTER TABLE {member_contacts} ADD COLUMN street varchar(100) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN house_number varchar(10) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN address_extra varchar(100) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN postal_code varchar(12) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN city varchar(60) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN country varchar(2) NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN country_name varchar(60) NOT NULL DEFAULT ''",
                ],
                'sqlite' => [
                    "ALTER TABLE {member_contacts} ADD COLUMN street TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN house_number TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN address_extra TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN postal_code TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN city TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN country TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE {member_contacts} ADD COLUMN country_name TEXT NOT NULL DEFAULT ''",
                ],
            ],
            // Aufbewahrungsfrist für Ehemalige: wann die persönlichen Angaben gelöscht wurden (die Chronik bleibt);
            // danach kommt die Person nicht wieder dran.
            36 => [
                'mysql' => ['ALTER TABLE {former_members} ADD COLUMN purged_at datetime DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {former_members} ADD COLUMN purged_at TEXT DEFAULT NULL'],
            ],
            // Listen: wer mit „Mitglieder aktualisieren“ in die Liste kommt, durch Komma getrennt: members (alle mit
            // Mitgliederbereich) und Schlüssel von Rollen ohne Mitgliederbereich (z. B. Anwärter). Leer: nur members.
            37 => [
                'mysql' => ["ALTER TABLE {lists} ADD COLUMN people varchar(255) NOT NULL DEFAULT ''"],
                'sqlite' => ["ALTER TABLE {lists} ADD COLUMN people TEXT NOT NULL DEFAULT ''"],
            ],
            // Sponsoren (Issue #279): Name (Pflicht, auch Alternativtext des Logos), Link (nur https, leer ohne), Reihenfolge.
            // Das Logo steht wie die Fotos der Mitglieder in der Datenbank (so enthält es die Sicherung): logo_type png
            // (Base64, höchstens 512 Pixel) oder svg (bereinigt, Klartext), leer ohne Logo; logo_version wechselt mit jedem
            // Logo (Adresse). updated_at in UTC.
            38 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {sponsors} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  url varchar(255) NOT NULL DEFAULT \'\',
  sort int(11) NOT NULL DEFAULT 0,
  logo_type varchar(4) NOT NULL DEFAULT \'\',
  logo_version varchar(32) NOT NULL DEFAULT \'\',
  logo mediumtext DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {sponsors} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  url TEXT NOT NULL DEFAULT \'\',
  sort INTEGER NOT NULL DEFAULT 0,
  logo_type TEXT NOT NULL DEFAULT \'\',
  logo_version TEXT NOT NULL DEFAULT \'\',
  logo TEXT DEFAULT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Kompanieliste (Issue #280): Kompanien mit Logo, Beschreibung und Links; Mitglieder optional zugeordnet
            // (mehrere je Person möglich, eindeutig ist das Paar).
            39 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {companies} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  short_name varchar(30) NOT NULL DEFAULT \'\',
  founded_year smallint(5) unsigned DEFAULT NULL,
  description mediumtext DEFAULT NULL,
  website_url varchar(255) NOT NULL DEFAULT \'\',
  app_url varchar(255) NOT NULL DEFAULT \'\',
  office_group_id bigint(20) unsigned DEFAULT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  logo_type varchar(4) NOT NULL DEFAULT \'\',
  logo_version varchar(32) NOT NULL DEFAULT \'\',
  logo mediumtext DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {member_companies} (
  user_id bigint(20) unsigned NOT NULL,
  company_id bigint(20) unsigned NOT NULL,
  assigned_at datetime NOT NULL,
  PRIMARY KEY (user_id, company_id),
  KEY company_id (company_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {companies} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  short_name TEXT NOT NULL DEFAULT \'\',
  founded_year INTEGER DEFAULT NULL,
  description TEXT DEFAULT NULL,
  website_url TEXT NOT NULL DEFAULT \'\',
  app_url TEXT NOT NULL DEFAULT \'\',
  office_group_id INTEGER DEFAULT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  logo_type TEXT NOT NULL DEFAULT \'\',
  logo_version TEXT NOT NULL DEFAULT \'\',
  logo TEXT DEFAULT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {member_companies} (
  user_id INTEGER NOT NULL,
  company_id INTEGER NOT NULL,
  assigned_at TEXT NOT NULL,
  PRIMARY KEY (user_id, company_id)
)',
                    'CREATE INDEX IF NOT EXISTS {member_companies}_company_id ON {member_companies} (company_id)',
                ],
            ],
            // Gemeinsame Amtszeiten einer Gruppe der Ämter (Issue #282), z. B. „Königshaus 2025–2026“ mit Gruppenbild:
            // office_groups.joint_terms schaltet sie je Gruppe ein; office_group_terms hält Jahre, Zusatz und Bild
            // (image_uid in rich_images). Je Amt bleibt eine normale Zeile in office_terms mit denselben Jahren
            // (group_term_id), damit Chronik, Jahre, Zeitstrahl, Titel und ein Zurückrollen weiter funktionieren.
            40 => [
                'mysql' => [
                    'ALTER TABLE {office_groups} ADD COLUMN joint_terms tinyint(1) NOT NULL DEFAULT 0',
                    // Spalte und Index in einer Anweisung: wiederholt ausgeführt überspringt der Migrator beides
                    'ALTER TABLE {office_terms} ADD COLUMN group_term_id bigint(20) unsigned DEFAULT NULL, ADD KEY group_term_id (group_term_id)',
                    'CREATE TABLE IF NOT EXISTS {office_group_terms} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL DEFAULT \'period\',
  start_year int(11) NOT NULL,
  end_year int(11) DEFAULT NULL,
  note varchar(100) NOT NULL DEFAULT \'\',
  image_uid varchar(32) DEFAULT NULL,
  PRIMARY KEY (id),
  KEY group_id (group_id)
) {options}',
                ],
                'sqlite' => [
                    'ALTER TABLE {office_groups} ADD COLUMN joint_terms INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE {office_terms} ADD COLUMN group_term_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {office_terms}_group_term_id ON {office_terms} (group_term_id)',
                    'CREATE TABLE IF NOT EXISTS {office_group_terms} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  group_id INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT \'period\',
  start_year INTEGER NOT NULL,
  end_year INTEGER DEFAULT NULL,
  note TEXT NOT NULL DEFAULT \'\',
  image_uid TEXT DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {office_group_terms}_group_id ON {office_group_terms} (group_id)',
                ],
            ],
            // Fotos für Amtsinhaber ohne Konto (Issue #283): Bild in rich_images (Besitzer office_holder), je Eintrag einer
            // Amtszeit; bei Konten bleibt das Foto des Kontos maßgeblich.
            41 => [
                'mysql' => ['ALTER TABLE {office_holders} ADD COLUMN image_uid varchar(32) DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {office_holders} ADD COLUMN image_uid TEXT DEFAULT NULL'],
            ],
            // Galerie-Quelle „eigener Server“ (Issue #285): Herkunft je Bild (drive aus dem Abgleich, upload in der App
            // hochgeladen; drive_file_id dann „upload:<Schlüssel>“) und je Album (drive, app: nur in der App, drive_id
            // „app:<Kennung>“). Der Abgleich mit Drive ändert und löscht nur, was aus Drive kommt.
            42 => [
                'mysql' => [
                    "ALTER TABLE {photos} ADD COLUMN source varchar(10) NOT NULL DEFAULT 'drive'",
                    "ALTER TABLE {albums} ADD COLUMN source varchar(10) NOT NULL DEFAULT 'drive'",
                ],
                'sqlite' => [
                    "ALTER TABLE {photos} ADD COLUMN source TEXT NOT NULL DEFAULT 'drive'",
                    "ALTER TABLE {albums} ADD COLUMN source TEXT NOT NULL DEFAULT 'drive'",
                ],
            ],
            // Eingereichte Bilder der Galerie (Issue #286): Datei im MediaStore (file_key), kleine Vorschau als Base64,
            // Status pending, approved (photo_id zeigt auf das Bild) oder rejected (Datei schon gelöscht, Grund bleibt).
            43 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {gallery_submissions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  album_id bigint(20) unsigned NOT NULL,
  file_key varchar(100) NOT NULL DEFAULT \'\',
  name varchar(255) NOT NULL DEFAULT \'\',
  width int(11) NOT NULL DEFAULT 0,
  height int(11) NOT NULL DEFAULT 0,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  md5 varchar(32) NOT NULL DEFAULT \'\',
  thumb mediumtext DEFAULT NULL,
  status varchar(10) NOT NULL DEFAULT \'pending\',
  consent_at datetime NOT NULL,
  created_at datetime NOT NULL,
  reviewed_by bigint(20) unsigned DEFAULT NULL,
  reviewed_at datetime DEFAULT NULL,
  reason varchar(255) NOT NULL DEFAULT \'\',
  photo_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id),
  KEY status (status)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {gallery_submissions} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  album_id INTEGER NOT NULL,
  file_key TEXT NOT NULL DEFAULT \'\',
  name TEXT NOT NULL DEFAULT \'\',
  width INTEGER NOT NULL DEFAULT 0,
  height INTEGER NOT NULL DEFAULT 0,
  bytes INTEGER NOT NULL DEFAULT 0,
  md5 TEXT NOT NULL DEFAULT \'\',
  thumb TEXT DEFAULT NULL,
  status TEXT NOT NULL DEFAULT \'pending\',
  consent_at TEXT NOT NULL,
  created_at TEXT NOT NULL,
  reviewed_by INTEGER DEFAULT NULL,
  reviewed_at TEXT DEFAULT NULL,
  reason TEXT NOT NULL DEFAULT \'\',
  photo_id INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {gallery_submissions}_user_id ON {gallery_submissions} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {gallery_submissions}_status ON {gallery_submissions} (status)',
                ],
            ],
            // Eigene Seiten (Issue #287): Text als RichText, Bilder in rich_images (Besitzer page), audience public oder members.
            44 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {app_pages} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(100) NOT NULL,
  body mediumtext DEFAULT NULL,
  audience varchar(10) NOT NULL DEFAULT \'members\',
  sort int(11) NOT NULL DEFAULT 0,
  updated_by bigint(20) unsigned DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {app_pages} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  body TEXT DEFAULT NULL,
  audience TEXT NOT NULL DEFAULT \'members\',
  sort INTEGER NOT NULL DEFAULT 0,
  updated_by INTEGER DEFAULT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Ämter: eigene Einzahl einer Gruppe („Königshaus“ zu „Königshäuser“) für eine einzelne gemeinsame Amtszeit und den
            // Zeitstrahl einer Person; leer: wie bisher die Bezeichnung.
            45 => [
                'mysql' => ["ALTER TABLE {office_groups} ADD COLUMN singular varchar(60) NOT NULL DEFAULT ''"],
                'sqlite' => ["ALTER TABLE {office_groups} ADD COLUMN singular TEXT NOT NULL DEFAULT ''"],
            ],
            // News in der App (Quelle „app“, NewsService): Text als RichText, Bilder in rich_images (Besitzer news).
            46 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {app_news} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(150) NOT NULL,
  body mediumtext DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY created_at (created_at)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {app_news} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  body TEXT DEFAULT NULL,
  created_by INTEGER DEFAULT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER DEFAULT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {app_news}_created_at ON {app_news} (created_at)',
                ],
            ],
            // Selbstregistrierung (Issue #314): Anträge auf einen Zugang, bis zur Freigabe ohne Konto. Nicht in Sicherungen.
            // status: unconfirmed (E-Mail-Adresse noch nicht bestätigt), pending (wartet auf Freigabe), rejected (abgelehnt,
            // nur ohne Mailversand eine Weile aufbewahrt, damit die Person es beim Anmelden erfährt).
            47 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {registration_requests} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  first_name varchar(100) NOT NULL DEFAULT \'\',
  last_name varchar(100) NOT NULL DEFAULT \'\',
  email varchar(191) NOT NULL DEFAULT \'\',
  login varchar(60) NOT NULL,
  password_hash varchar(255) NOT NULL,
  message text DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT \'pending\',
  token_hash varchar(64) DEFAULT NULL,
  reason text DEFAULT NULL,
  created_at datetime NOT NULL,
  confirmed_at datetime DEFAULT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY status (status),
  KEY login (login),
  KEY email (email),
  KEY token_hash (token_hash),
  KEY expires_at (expires_at)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {registration_requests} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  first_name TEXT NOT NULL DEFAULT \'\',
  last_name TEXT NOT NULL DEFAULT \'\',
  email TEXT NOT NULL DEFAULT \'\',
  login TEXT NOT NULL,
  password_hash TEXT NOT NULL,
  message TEXT DEFAULT NULL,
  status TEXT NOT NULL DEFAULT \'pending\',
  token_hash TEXT DEFAULT NULL,
  reason TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  confirmed_at TEXT DEFAULT NULL,
  expires_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {registration_requests}_status ON {registration_requests} (status)',
                    'CREATE INDEX IF NOT EXISTS {registration_requests}_login ON {registration_requests} (login)',
                    'CREATE INDEX IF NOT EXISTS {registration_requests}_email ON {registration_requests} (email)',
                    'CREATE INDEX IF NOT EXISTS {registration_requests}_token_hash ON {registration_requests} (token_hash)',
                    'CREATE INDEX IF NOT EXISTS {registration_requests}_expires_at ON {registration_requests} (expires_at)',
                ],
            ],
            // Begleitpersonen einer Amtszeit (z. B. Partnerin oder Partner, die das Amt nicht selbst bekleiden): eigene
            // Zeilen in office_holders mit der ID der Inhaber-Zeile, die sie begleiten; NULL: Inhaber wie bisher.
            48 => [
                'mysql' => ['ALTER TABLE {office_holders} ADD COLUMN companion_of bigint(20) unsigned DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {office_holders} ADD COLUMN companion_of INTEGER DEFAULT NULL'],
            ],
            // Öffentliche Nachrichten am Schwarzen Brett: audience public (alle, auch ohne Anmeldung) oder members (wer das
            // Brett liest, view_board; wie bei eigenen Seiten). Bestehende Nachrichten bleiben intern.
            49 => [
                'mysql' => ["ALTER TABLE {board_messages} ADD COLUMN audience varchar(10) NOT NULL DEFAULT 'members'"],
                'sqlite' => ["ALTER TABLE {board_messages} ADD COLUMN audience TEXT NOT NULL DEFAULT 'members'"],
            ],
            // Schwarzes Brett nur für bestimmte Kompanien (audience company) oder Personen (audience person): deren IDs,
            // durch Komma getrennt. NULL bei intern und öffentlich (und bei allen bestehenden Nachrichten).
            50 => [
                'mysql' => ['ALTER TABLE {board_messages} ADD COLUMN audience_ids text NULL'],
                'sqlite' => ['ALTER TABLE {board_messages} ADD COLUMN audience_ids TEXT DEFAULT NULL'],
            ],
            // Eigene Seiten aus Blöcken (Domain\Blocks\Blocks): Liste als JSON neben body. NULL bei allen bestehenden Seiten,
            // die dann als ein Textblock aus body gelesen werden; ältere Versionen lesen weiter body.
            51 => [
                'mysql' => ['ALTER TABLE {app_pages} ADD COLUMN blocks mediumtext NULL'],
                'sqlite' => ['ALTER TABLE {app_pages} ADD COLUMN blocks TEXT DEFAULT NULL'],
            ],
            // News in der App aus Blöcken (wie eigene Seiten, Migration 51): Liste als JSON neben body.
            52 => [
                'mysql' => ['ALTER TABLE {app_news} ADD COLUMN blocks mediumtext NULL'],
                'sqlite' => ['ALTER TABLE {app_news} ADD COLUMN blocks TEXT DEFAULT NULL'],
            ],
            // Nachrichten am Schwarzen Brett aus Blöcken (wie eigene Seiten, Migration 51): Liste als JSON neben body.
            53 => [
                'mysql' => ['ALTER TABLE {board_messages} ADD COLUMN blocks mediumtext NULL'],
                'sqlite' => ['ALTER TABLE {board_messages} ADD COLUMN blocks TEXT DEFAULT NULL'],
            ],
            // Fehlermeldungen erst an die Admins (BugReportService): Eingang der Meldungen in der App. Erst „Weiterleiten“
            // reiht eine Meldung in bug_reports (Versand an die Betreuer) ein; eine ältere Version sendet also nur, was
            // schon weitergeleitet ist. user_id: wer gemeldet hat (0 ohne Anmeldung), share_name: Name beim Weiterleiten
            // mitschicken. status open, closed (mit reason) oder forwarded; das Bildschirmfoto wird beim Schließen bzw.
            // Weiterleiten aus dieser Tabelle gelöscht. Erledigte Meldungen werden nach 30 Tagen gelöscht. Nicht in
            // Sicherungen.
            54 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {report_inbox} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(32) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  share_name tinyint(1) NOT NULL DEFAULT 0,
  report text NOT NULL,
  screenshot mediumtext DEFAULT NULL,
  screenshot_type varchar(20) NOT NULL DEFAULT \'\',
  status varchar(10) NOT NULL DEFAULT \'open\',
  reason text NULL,
  reviewed_by bigint(20) unsigned DEFAULT NULL,
  reviewed_at int(11) DEFAULT NULL,
  created_at int(11) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uuid (uuid),
  KEY user_id (user_id),
  KEY status (status)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {report_inbox} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  uuid TEXT NOT NULL,
  user_id INTEGER NOT NULL DEFAULT 0,
  share_name INTEGER NOT NULL DEFAULT 0,
  report TEXT NOT NULL,
  screenshot TEXT DEFAULT NULL,
  screenshot_type TEXT NOT NULL DEFAULT \'\',
  status TEXT NOT NULL DEFAULT \'open\',
  reason TEXT DEFAULT NULL,
  reviewed_by INTEGER DEFAULT NULL,
  reviewed_at INTEGER DEFAULT NULL,
  created_at INTEGER NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {report_inbox}_uuid ON {report_inbox} (uuid)',
                    'CREATE INDEX IF NOT EXISTS {report_inbox}_user_id ON {report_inbox} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {report_inbox}_status ON {report_inbox} (status)',
                ],
            ],
            // Benachrichtigungen: Arten, die ein Gerät schon angeboten bekam (PushService::addNewTypes). Später neu
            // angebotene Arten (z. B. nach einer neuen Rolle) schaltet die App ein, bewusst abgeschaltete bleiben aus.
            // NULL bei bestehenden Abos: Beim ersten Abgleich gilt das gerade Angebotene als bekannt.
            55 => [
                'mysql' => ['ALTER TABLE {push_subscriptions} ADD COLUMN offered varchar(255) DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {push_subscriptions} ADD COLUMN offered TEXT DEFAULT NULL'],
            ],
            // Titelbild eines Beitrags der News in der App (Issue #351): Kennung des Bildes in rich_images (Besitzer news).
            // NULL: wie bisher das erste Bild im Text als Vorschaubild.
            56 => [
                'mysql' => ['ALTER TABLE {app_news} ADD COLUMN cover varchar(32) NULL'],
                'sqlite' => ['ALTER TABLE {app_news} ADD COLUMN cover TEXT DEFAULT NULL'],
            ],
            // Eingereichte Videos (Issue #350): Dauer in Millisekunden, wie photos.duration_ms (0 bei Bildern).
            57 => [
                'mysql' => ['ALTER TABLE {gallery_submissions} ADD COLUMN duration_ms int(11) NOT NULL DEFAULT 0'],
                'sqlite' => ['ALTER TABLE {gallery_submissions} ADD COLUMN duration_ms INTEGER NOT NULL DEFAULT 0'],
            ],
            // Interner Kalender in der App (Quelle „app“ des internen Kalenders, CalendarService): Termine nur für
            // Angemeldete mit dem internen Kalender, getrennt von den öffentlichen Terminen (events), gleicher Aufbau.
            58 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {internal_events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  start_date date NOT NULL,
  start_time time DEFAULT NULL,
  end_date date DEFAULT NULL,
  end_time time DEFAULT NULL,
  location varchar(191) NOT NULL DEFAULT \'\',
  description text NOT NULL,
  url varchar(255) NOT NULL DEFAULT \'\',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY start_date (start_date)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {internal_events} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  start_date TEXT NOT NULL,
  start_time TEXT DEFAULT NULL,
  end_date TEXT DEFAULT NULL,
  end_time TEXT DEFAULT NULL,
  location TEXT NOT NULL DEFAULT \'\',
  description TEXT NOT NULL DEFAULT \'\',
  url TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {internal_events}_start_date ON {internal_events} (start_date)',
                ],
            ],
            // Änderungsprotokoll (Domain\ChangeLogService): wer wann welchen Eintrag angelegt, geändert oder gelöscht hat, mit
            // alten und neuen Werten (changes, JSON). Namen von Person und Eintrag zum Zeitpunkt (actor_name, label);
            // subject_user_id = die Person, um die es geht (Mitglied), personal = Werte persönlicher Angaben enthalten. Zeit
            // als Unix-Zeit. Nicht in Sicherungen; Einträge nach der eingestellten Frist gelöscht.
            59 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {change_log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  at int(11) NOT NULL,
  actor_id bigint(20) unsigned NOT NULL,
  actor_name varchar(191) NOT NULL DEFAULT \'\',
  area varchar(20) NOT NULL,
  type varchar(40) NOT NULL,
  item varchar(64) NOT NULL DEFAULT \'\',
  label varchar(191) NOT NULL DEFAULT \'\',
  action varchar(10) NOT NULL,
  subject_user_id bigint(20) unsigned DEFAULT NULL,
  personal tinyint(1) NOT NULL DEFAULT 0,
  changes longtext NOT NULL,
  PRIMARY KEY (id),
  KEY at (at),
  KEY actor_at (actor_id, at),
  KEY subject (subject_user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {change_log} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  at INTEGER NOT NULL,
  actor_id INTEGER NOT NULL,
  actor_name TEXT NOT NULL DEFAULT \'\',
  area TEXT NOT NULL,
  type TEXT NOT NULL,
  item TEXT NOT NULL DEFAULT \'\',
  label TEXT NOT NULL DEFAULT \'\',
  action TEXT NOT NULL,
  subject_user_id INTEGER DEFAULT NULL,
  personal INTEGER NOT NULL DEFAULT 0,
  changes TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {change_log}_at ON {change_log} (at)',
                    'CREATE INDEX IF NOT EXISTS {change_log}_actor_at ON {change_log} (actor_id, at)',
                    'CREATE INDEX IF NOT EXISTS {change_log}_subject ON {change_log} (subject_user_id)',
                ],
            ],
            // Änderungsprotokoll: gemeinsame Kennung der Einträge einer Aktion (batch), damit die Ansicht sie als eine Zeile
            // zeigt (z. B. Punkte für alle). Leer bei einzelnen Einträgen.
            60 => [
                'mysql' => ['ALTER TABLE {change_log} ADD COLUMN batch varchar(32) NOT NULL DEFAULT \'\''],
                'sqlite' => ['ALTER TABLE {change_log} ADD COLUMN batch TEXT NOT NULL DEFAULT \'\''],
            ],
            // Zu- und Absagen bei Terminen des internen Kalenders (Domain\EventResponseService): eine Rückmeldung je Person und
            // Termin (event_key = stabile Kennung des Termins in der Quelle), Titel und Datum als Momentaufnahme (Aufräumen,
            // Auskunft). Termine der App bekommen einen optionalen Anmeldeschluss (Datum, bis zum Ende dieses Tages).
            61 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {event_responses} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_key varchar(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  status varchar(10) NOT NULL,
  note varchar(191) NOT NULL DEFAULT \'\',
  event_title varchar(191) NOT NULL DEFAULT \'\',
  event_date date NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY event_user (event_key, user_id),
  KEY user_id (user_id),
  KEY event_date (event_date)
) {options}',
                    'ALTER TABLE {internal_events} ADD COLUMN respond_until date DEFAULT NULL',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {event_responses} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_key TEXT NOT NULL,
  user_id INTEGER NOT NULL,
  status TEXT NOT NULL,
  note TEXT NOT NULL DEFAULT \'\',
  event_title TEXT NOT NULL DEFAULT \'\',
  event_date TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {event_responses}_event_user ON {event_responses} (event_key, user_id)',
                    'CREATE INDEX IF NOT EXISTS {event_responses}_user_id ON {event_responses} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {event_responses}_event_date ON {event_responses} (event_date)',
                    'ALTER TABLE {internal_events} ADD COLUMN respond_until TEXT DEFAULT NULL',
                ],
            ],
            // Punkte und Strafen offline gebucht (Warteschlange der App): Kennung der Buchung (request_id, von der App erzeugt).
            // Kommt dieselbe Buchung noch einmal (Antwort ging unterwegs verloren), liefert der Server die Einträge von damals,
            // statt doppelt zu buchen. Eindeutig je Person: Ein gleichzeitiges zweites Senden scheitert, statt zu doppeln.
            62 => [
                'mysql' => [
                    'ALTER TABLE {points} ADD COLUMN request_id varchar(36) DEFAULT NULL, ADD UNIQUE KEY request_user (request_id, user_id)',
                    'ALTER TABLE {penalties} ADD COLUMN request_id varchar(36) DEFAULT NULL, ADD UNIQUE KEY request_user (request_id, user_id)',
                ],
                'sqlite' => [
                    'ALTER TABLE {points} ADD COLUMN request_id TEXT DEFAULT NULL',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {points}_request_user ON {points} (request_id, user_id)',
                    'ALTER TABLE {penalties} ADD COLUMN request_id TEXT DEFAULT NULL',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {penalties}_request_user ON {penalties} (request_id, user_id)',
                ],
            ],
            // Passive (Bereich passive, Domain\PassiveMemberService): eigene Einträge ohne Konto, damit sie nie einen Zugang
            // bekommen. Name, Adresse wie in member_contacts, Telefon, E-Mail, Geburtsdatum (JJJJ-MM-TT oder leer) und
            // optional ein Mitglied als Betreuer (caretaker_id, Konto-ID). Zeiten in UTC.
            63 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {passive_members} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  first_name varchar(100) NOT NULL,
  last_name varchar(100) NOT NULL DEFAULT \'\',
  street varchar(100) NOT NULL DEFAULT \'\',
  house_number varchar(10) NOT NULL DEFAULT \'\',
  address_extra varchar(100) NOT NULL DEFAULT \'\',
  postal_code varchar(12) NOT NULL DEFAULT \'\',
  city varchar(60) NOT NULL DEFAULT \'\',
  country varchar(2) NOT NULL DEFAULT \'\',
  country_name varchar(60) NOT NULL DEFAULT \'\',
  phone varchar(30) NOT NULL DEFAULT \'\',
  email varchar(100) NOT NULL DEFAULT \'\',
  birth_date date DEFAULT NULL,
  caretaker_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY caretaker_id (caretaker_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {passive_members} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  first_name TEXT NOT NULL,
  last_name TEXT NOT NULL DEFAULT \'\',
  street TEXT NOT NULL DEFAULT \'\',
  house_number TEXT NOT NULL DEFAULT \'\',
  address_extra TEXT NOT NULL DEFAULT \'\',
  postal_code TEXT NOT NULL DEFAULT \'\',
  city TEXT NOT NULL DEFAULT \'\',
  country TEXT NOT NULL DEFAULT \'\',
  country_name TEXT NOT NULL DEFAULT \'\',
  phone TEXT NOT NULL DEFAULT \'\',
  email TEXT NOT NULL DEFAULT \'\',
  birth_date TEXT DEFAULT NULL,
  caretaker_id INTEGER DEFAULT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {passive_members}_caretaker_id ON {passive_members} (caretaker_id)',
                ],
            ],
            // Titelbild eines Albums in der Galerie-Übersicht, in der App gewählt (manage_gallery). NULL: automatisch wie
            // bisher. Ein gewähltes Bild, das nicht mehr im Album liegt oder für den Betrachter nicht sichtbar ist (intern),
            // zählt nicht: Dann gilt die automatische Wahl (GalleryRepository::albumSummaries).
            64 => [
                'mysql' => [
                    'ALTER TABLE {albums} ADD COLUMN cover_photo_id bigint(20) unsigned DEFAULT NULL',
                ],
                'sqlite' => [
                    'ALTER TABLE {albums} ADD COLUMN cover_photo_id INTEGER DEFAULT NULL',
                ],
            ],
            // Beitrag der Passiven: je Passivem und Jahr höchstens eine Zahlung mit Betrag, Datum und Zahlungsart
            65 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {passive_payments} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  passive_id bigint(20) unsigned NOT NULL,
  year smallint(5) unsigned NOT NULL,
  amount_cents int(11) NOT NULL,
  paid_on date NOT NULL,
  method varchar(40) NOT NULL DEFAULT \'\',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY passive_year (passive_id, year)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {passive_payments} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  passive_id INTEGER NOT NULL,
  year INTEGER NOT NULL,
  amount_cents INTEGER NOT NULL,
  paid_on TEXT NOT NULL,
  method TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {passive_payments}_passive_year ON {passive_payments} (passive_id, year)',
                ],
            ],
            // Terminarten (z. B. Versammlung): je Termin des internen Kalenders, bei jeder Quelle in der App gespeichert
            // (event_key wie bei den Zu- und Absagen), dazu als Momentaufnahme an jeder Anwesenheitsliste.
            66 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {event_kinds} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_key varchar(64) NOT NULL,
  kind varchar(40) NOT NULL,
  event_title varchar(191) NOT NULL DEFAULT \'\',
  event_date date NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY event_key (event_key)
) {options}',
                    'ALTER TABLE {attendance_lists} ADD COLUMN kind varchar(40) NOT NULL DEFAULT \'\'',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {event_kinds} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_key TEXT NOT NULL,
  kind TEXT NOT NULL,
  event_title TEXT NOT NULL DEFAULT \'\',
  event_date TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {event_kinds}_event_key ON {event_kinds} (event_key)',
                    'ALTER TABLE {attendance_lists} ADD COLUMN kind TEXT NOT NULL DEFAULT \'\'',
                ],
            ],
            // Aufnahmen (Domain\AdmissionService): „Anwärter seit“ je Person und Anwärter-Rolle; since leer = unbekannt
            // (nachtragen).
            67 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {candidate_since} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  role_key varchar(64) NOT NULL,
  since varchar(10) NOT NULL DEFAULT \'\',
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY user_role (user_id, role_key)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {candidate_since} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  role_key TEXT NOT NULL,
  since TEXT NOT NULL DEFAULT \'\',
  updated_by INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {candidate_since}_user_role ON {candidate_since} (user_id, role_key)',
                ],
            ],
            // Passive: Eintritt (Jahr, Datum oder freier Text wie „vor 2014“) und eine Bemerkung (Wunsch vom 17.11.2026, für
            // den Import einer bestehenden Liste)
            68 => [
                'mysql' => [
                    'ALTER TABLE {passive_members} ADD COLUMN joined varchar(40) NOT NULL DEFAULT \'\', ADD COLUMN note varchar(500) NOT NULL DEFAULT \'\'',
                ],
                'sqlite' => [
                    'ALTER TABLE {passive_members} ADD COLUMN joined TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {passive_members} ADD COLUMN note TEXT NOT NULL DEFAULT \'\'',
                ],
            ],
            // Geburtstage der Passiven (PassiveMemberService::remindBirthdays): Tag des Geburtstags, an den zuletzt erinnert
            // wurde (JJJJ-MM-TT, leer = noch nie), damit jede Erinnerung nur einmal kommt.
            69 => [
                'mysql' => [
                    'ALTER TABLE {passive_members} ADD COLUMN birthday_reminded varchar(10) NOT NULL DEFAULT \'\'',
                ],
                'sqlite' => [
                    'ALTER TABLE {passive_members} ADD COLUMN birthday_reminded TEXT NOT NULL DEFAULT \'\'',
                ],
            ],
            // Einreichungen der Galerie in Google Drive (GalleryDriveService): ID der Datei im Ordner „Einreichungen“, solange
            // sie offen ist (leer: Datei liegt im MediaStore unter file_key). file_key bleibt, seine Endung zeigt Video oder Bild.
            70 => [
                'mysql' => ['ALTER TABLE {gallery_submissions} ADD COLUMN drive_file_id varchar(100) NOT NULL DEFAULT \'\''],
                'sqlite' => ['ALTER TABLE {gallery_submissions} ADD COLUMN drive_file_id TEXT NOT NULL DEFAULT \'\''],
            ],
            // Zugang beantragen mit Bereich Kompanien (RegistrationService): Kompanien, die die Person im Antrag gewählt hat,
            // als IDs mit Komma (leer: keine). Die Freigabe übernimmt sie als Zuordnung.
            71 => [
                'mysql' => ['ALTER TABLE {registration_requests} ADD COLUMN company_ids varchar(255) NOT NULL DEFAULT \'\''],
                'sqlite' => ['ALTER TABLE {registration_requests} ADD COLUMN company_ids TEXT NOT NULL DEFAULT \'\''],
            ],
            // Mehrere Terminarten je Termin und Anwesenheitsliste (EventKindRepository::columns()): alle Arten mit
            // Zeilenumbruch getrennt; kind behält die erste, damit eine ältere Version nach dem Zurückrollen weiter eine liest.
            // Leer: nur kind zählt (Zeilen von vorher).
            72 => [
                'mysql' => [
                    'ALTER TABLE {event_kinds} ADD COLUMN kinds varchar(1500) NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {attendance_lists} ADD COLUMN kinds varchar(1500) NOT NULL DEFAULT \'\'',
                ],
                'sqlite' => [
                    'ALTER TABLE {event_kinds} ADD COLUMN kinds TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {attendance_lists} ADD COLUMN kinds TEXT NOT NULL DEFAULT \'\'',
                ],
            ],
            // Namen je weiterer Sprache (Plan „Mehrsprachigkeit“, Storage\TranslationRepository): Art (z. B. nav, role), Kennung
            // in dieser Art, Feld und Sprache; der deutsche Name bleibt, wo er ist. Kurze Spalten, damit der Schlüssel auch
            // in älterem MySQL passt.
            73 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {translations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  ref varchar(100) NOT NULL,
  field varchar(20) NOT NULL,
  locale varchar(8) NOT NULL,
  text text NOT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY kind_ref (kind, ref, field, locale)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {translations} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  kind TEXT NOT NULL,
  ref TEXT NOT NULL,
  field TEXT NOT NULL,
  locale TEXT NOT NULL,
  text TEXT NOT NULL,
  updated_by INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {translations}_kind_ref ON {translations} (kind, ref, field, locale)',
                ],
            ],
            // Zu- und Absagen, die offline vor dem Ende der Frist getippt wurden und erst danach ankamen (EventResponseService):
            // Zeit des Tippens (UTC) zum Kennzeichnen „nachträglich übertragen“; NULL bei allen anderen.
            74 => [
                'mysql' => ['ALTER TABLE {event_responses} ADD COLUMN decided_at datetime DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {event_responses} ADD COLUMN decided_at TEXT DEFAULT NULL'],
            ],
            // Inhalte je Sprache (Plan „Mehrsprachigkeit“, PR 9b): Fassungen langer Texte (eigene Seiten, später News, Brett …)
            // stehen ebenfalls in translations; text reicht dafür in MySQL nicht (64 KB). SQLite kennt keine Grenze.
            75 => [
                'mysql' => ['ALTER TABLE {translations} MODIFY text mediumtext NOT NULL'],
                'sqlite' => [],
            ],
            // Zugänge für KI-Assistenten (Plan „MCP-Server“, Domain\AccessTokenService): je Person und Programm ein Zugang mit
            // Umfang (read, write), nur die SHA-256-Hashes der Tokens; Zeiten als Unix-Zeit.
            76 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {access_tokens} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  client varchar(100) NOT NULL DEFAULT \'\',
  scope varchar(10) NOT NULL,
  token_hash char(64) NOT NULL,
  refresh_hash char(64) NOT NULL,
  expires_at bigint(20) NOT NULL,
  refresh_expires_at bigint(20) NOT NULL,
  created_at bigint(20) NOT NULL,
  last_used_at bigint(20) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY token_hash (token_hash),
  UNIQUE KEY refresh_hash (refresh_hash),
  KEY user_id (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {access_tokens} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  client TEXT NOT NULL DEFAULT \'\',
  scope TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  refresh_hash TEXT NOT NULL,
  expires_at INTEGER NOT NULL,
  refresh_expires_at INTEGER NOT NULL,
  created_at INTEGER NOT NULL,
  last_used_at INTEGER DEFAULT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {access_tokens}_token ON {access_tokens} (token_hash)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {access_tokens}_refresh ON {access_tokens} (refresh_hash)',
                    'CREATE INDEX IF NOT EXISTS {access_tokens}_user ON {access_tokens} (user_id)',
                ],
            ],
            // Änderungsprotokoll: Änderung über einen Zugang für KI-Assistenten (MCP, Domain\AccessTokenService); via = Name des
            // Programms des Zugangs (z. B. Claude), leer bei Änderungen in der App selbst.
            77 => [
                'mysql' => ['ALTER TABLE {change_log} ADD COLUMN via varchar(100) NOT NULL DEFAULT \'\''],
                'sqlite' => ['ALTER TABLE {change_log} ADD COLUMN via TEXT NOT NULL DEFAULT \'\''],
            ],
            // Anmeldung per OAuth für KI-Assistenten (Domain\OAuthService, Plan „MCP-Server“, Schritt 3): Programme (selbst
            // registriert per DCR oder Metadaten-Dokument unter ihrer Adresse, CIMD), Freigaben im Gang (Anfrage, danach
            // einmaliger Code; nur Hashes) und je Zugang die Kennung des Programms, das ihn erneuern darf.
            78 => [
                'mysql' => [
                    'ALTER TABLE {access_tokens} ADD COLUMN client_id varchar(255) NOT NULL DEFAULT \'\'',
                    'CREATE TABLE IF NOT EXISTS {oauth_clients} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id varchar(255) NOT NULL,
  kind varchar(10) NOT NULL,
  name varchar(100) NOT NULL DEFAULT \'\',
  redirect_uris text NOT NULL,
  created_at bigint(20) NOT NULL,
  fetched_at bigint(20) DEFAULT NULL,
  last_used_at bigint(20) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY client_id (client_id(191))
) {options}',
                    'CREATE TABLE IF NOT EXISTS {oauth_grants} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_hash char(64) NOT NULL,
  code_hash char(64) DEFAULT NULL,
  client_id varchar(255) NOT NULL,
  redirect_uri text NOT NULL,
  code_challenge varchar(128) NOT NULL,
  state text NOT NULL,
  scope varchar(20) NOT NULL DEFAULT \'\',
  user_id bigint(20) unsigned DEFAULT NULL,
  expires_at bigint(20) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY request_hash (request_hash),
  UNIQUE KEY code_hash (code_hash)
) {options}',
                ],
                'sqlite' => [
                    'ALTER TABLE {access_tokens} ADD COLUMN client_id TEXT NOT NULL DEFAULT \'\'',
                    'CREATE TABLE IF NOT EXISTS {oauth_clients} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  client_id TEXT NOT NULL,
  kind TEXT NOT NULL,
  name TEXT NOT NULL DEFAULT \'\',
  redirect_uris TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  fetched_at INTEGER DEFAULT NULL,
  last_used_at INTEGER DEFAULT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {oauth_clients}_client ON {oauth_clients} (client_id)',
                    'CREATE TABLE IF NOT EXISTS {oauth_grants} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  request_hash TEXT NOT NULL,
  code_hash TEXT DEFAULT NULL,
  client_id TEXT NOT NULL,
  redirect_uri TEXT NOT NULL,
  code_challenge TEXT NOT NULL,
  state TEXT NOT NULL,
  scope TEXT NOT NULL DEFAULT \'\',
  user_id INTEGER DEFAULT NULL,
  expires_at INTEGER NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {oauth_grants}_request ON {oauth_grants} (request_hash)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {oauth_grants}_code ON {oauth_grants} (code_hash)',
                ],
            ],
            // Benachrichtigungen per E-Mail (Domain\NotificationMailService): Warteschlange und kurzes Protokoll je Mail;
            // die Einstellung je Konto steht in user_settings (notify_mail_off).
            79 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {notification_mails} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  type varchar(40) NOT NULL,
  email varchar(191) NOT NULL,
  title varchar(255) NOT NULL,
  body text NOT NULL,
  route varchar(255) NOT NULL,
  status varchar(10) NOT NULL,
  attempts int(11) NOT NULL DEFAULT 0,
  error text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id),
  KEY status (status)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {notification_mails} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  type TEXT NOT NULL,
  email TEXT NOT NULL,
  title TEXT NOT NULL,
  body TEXT NOT NULL,
  route TEXT NOT NULL,
  status TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  error TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {notification_mails}_user ON {notification_mails} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {notification_mails}_status ON {notification_mails} (status)',
                ],
            ],
            // Kalender-Abo (Domain\CalendarFeedService): Kopie vergangener Termine aus Google oder iCal, damit sie dauerhaft im
            // abonnierten Kalender bleiben (der Kalender selbst liefert nur CalendarService::PAST_DAYS zurück). Je Termin
            // eine Zeile unter seiner stabilen Kennung; keine Personendaten.
            80 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {calendar_archive} (
  event_key varchar(191) NOT NULL,
  title varchar(255) NOT NULL,
  location varchar(255) NOT NULL DEFAULT \'\',
  description text NOT NULL,
  start_at varchar(32) NOT NULL,
  end_at varchar(32) NOT NULL,
  all_day tinyint(1) NOT NULL DEFAULT 0,
  archived_at bigint(20) NOT NULL,
  PRIMARY KEY (event_key),
  KEY start_at (start_at)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {calendar_archive} (
  event_key TEXT NOT NULL PRIMARY KEY,
  title TEXT NOT NULL,
  location TEXT NOT NULL DEFAULT \'\',
  description TEXT NOT NULL,
  start_at TEXT NOT NULL,
  end_at TEXT NOT NULL,
  all_day INTEGER NOT NULL DEFAULT 0,
  archived_at INTEGER NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {calendar_archive}_start ON {calendar_archive} (start_at)',
                ],
            ],
            // Jubiläen (Domain\JubileeService, Issue #574): „geehrt am“ je Mitglied und Jubiläum (Jahre der Mitgliedschaft)
            81 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {jubilee_honors} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  years int(11) NOT NULL,
  honored_on varchar(10) NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY user_years (user_id, years)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {jubilee_honors} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  years INTEGER NOT NULL,
  honored_on TEXT NOT NULL,
  created_by INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {jubilee_honors}_user_years ON {jubilee_honors} (user_id, years)',
                ],
            ],
            // Ausrüstung je Mitglied (Domain\InventoryService, Issue #575): ausgegebenes Material aus dem Inventar. Bezeichnung,
            // Einheit, Kategorie, Herkunftsort und Name als Momentaufnahme, damit die Ausgabe auch nach dem Löschen des Eintrags
            // oder des Kontos (user_id NULL, UserData::purge) lesbar bleibt. Zurückgegebenes verschwindet (Menge 0 → Zeile weg).
            82 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_issues} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  name varchar(190) NOT NULL DEFAULT \'\',
  title varchar(100) NOT NULL,
  category varchar(100) NOT NULL DEFAULT \'\',
  unit varchar(20) NOT NULL DEFAULT \'\',
  location varchar(100) NOT NULL,
  quantity decimal(15,3) NOT NULL DEFAULT 0,
  issued_on varchar(10) NOT NULL,
  note text NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id),
  KEY item_id (item_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_issues} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  item_id INTEGER NOT NULL,
  user_id INTEGER DEFAULT NULL,
  name TEXT NOT NULL DEFAULT \'\',
  title TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT \'\',
  unit TEXT NOT NULL DEFAULT \'\',
  location TEXT NOT NULL,
  quantity NUMERIC NOT NULL DEFAULT 0,
  issued_on TEXT NOT NULL,
  note TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {inventory_issues}_user_id ON {inventory_issues} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {inventory_issues}_item_id ON {inventory_issues} (item_id)',
                ],
            ],
            // Lesebestätigung am Brett (Domain\BoardService, Issue #576): wer eine Nachricht wann gelesen hat, dazu je Nachricht
            // ob gezählt wird (reads_tracked, nur Nachrichten ab dieser Version) und die Erinnerung an alle, die sie noch nicht
            // gelesen haben (remind_at, einmal; reminded_at, sobald verschickt).
            83 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {board_reads} (
  message_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  read_at datetime NOT NULL,
  PRIMARY KEY (message_id, user_id),
  KEY user_id (user_id)
) {options}',
                    'ALTER TABLE {board_messages} ADD COLUMN reads_tracked tinyint(1) NOT NULL DEFAULT 0',
                    'ALTER TABLE {board_messages} ADD COLUMN remind_at datetime DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN reminded_at datetime DEFAULT NULL',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {board_reads} (
  message_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  read_at TEXT NOT NULL,
  PRIMARY KEY (message_id, user_id)
)',
                    'CREATE INDEX IF NOT EXISTS {board_reads}_user_id ON {board_reads} (user_id)',
                    'ALTER TABLE {board_messages} ADD COLUMN reads_tracked INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE {board_messages} ADD COLUMN remind_at TEXT DEFAULT NULL',
                    'ALTER TABLE {board_messages} ADD COLUMN reminded_at TEXT DEFAULT NULL',
                ],
            ],
            // Begleitung und Plätze bei Terminen (Issue #573, EventResponseService): Einstellung je Termin (event_key wie bei
            // den Zu- und Absagen, Titel und Datum als Momentaufnahme fürs Aufräumen), je Rückmeldung die Zahl der
            // Begleitpersonen und seit wann jemand auf der Warteliste steht (status 'wait').
            84 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {event_places} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_key varchar(64) NOT NULL,
  guests tinyint(1) NOT NULL DEFAULT 0,
  capacity int(10) unsigned DEFAULT NULL,
  event_title varchar(191) NOT NULL DEFAULT \'\',
  event_date date NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY event_key (event_key),
  KEY event_date (event_date)
) {options}',
                    'ALTER TABLE {event_responses} ADD COLUMN guests int(10) unsigned NOT NULL DEFAULT 0',
                    'ALTER TABLE {event_responses} ADD COLUMN waiting_since datetime DEFAULT NULL',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {event_places} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_key TEXT NOT NULL,
  guests INTEGER NOT NULL DEFAULT 0,
  capacity INTEGER DEFAULT NULL,
  event_title TEXT NOT NULL DEFAULT \'\',
  event_date TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {event_places}_event_key ON {event_places} (event_key)',
                    'CREATE INDEX IF NOT EXISTS {event_places}_event_date ON {event_places} (event_date)',
                    'ALTER TABLE {event_responses} ADD COLUMN guests INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE {event_responses} ADD COLUMN waiting_since TEXT DEFAULT NULL',
                ],
            ],
            // Listen zum Ausfüllen (Issue #572, ListService): feste Kennungen für Spalten und Zeilen (uid; bleiben beim Speichern
            // der ganzen Liste), Art der Eingabespalte (input: leer = auf Papier, text, check, number, choice) mit ihren
            // Möglichkeiten (choices, je Zeile eine), wem eine übernommene freie Zeile gehört (owner_id), Freigabe zum
            // Ausfüllen mit Sichtbarkeit und Ausfüllschluss, die eingetragenen Werte je Zelle (list_values).
            85 => [
                'mysql' => [
                    'ALTER TABLE {list_columns} ADD COLUMN uid varchar(16) NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_columns} ADD COLUMN input varchar(10) NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_columns} ADD COLUMN choices varchar(1300) NOT NULL DEFAULT \'\'',
                    'UPDATE {list_columns} SET uid = CONCAT(\'c\', id) WHERE uid = \'\'',
                    'ALTER TABLE {list_rows} ADD COLUMN uid varchar(16) NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_rows} ADD COLUMN owner_id bigint(20) unsigned DEFAULT NULL',
                    'UPDATE {list_rows} SET uid = CONCAT(\'r\', id) WHERE uid = \'\'',
                    'ALTER TABLE {lists} ADD COLUMN shared tinyint(1) NOT NULL DEFAULT 0',
                    'ALTER TABLE {lists} ADD COLUMN visibility varchar(10) NOT NULL DEFAULT \'all\'',
                    'ALTER TABLE {lists} ADD COLUMN fill_until datetime DEFAULT NULL',
                    'ALTER TABLE {lists} ADD COLUMN shared_at datetime DEFAULT NULL',
                    'ALTER TABLE {lists} ADD COLUMN reminded_at datetime DEFAULT NULL',
                    'CREATE TABLE IF NOT EXISTS {list_values} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  row_uid varchar(16) NOT NULL,
  col_uid varchar(16) NOT NULL,
  value varchar(500) NOT NULL DEFAULT \'\',
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY cell (list_id, row_uid, col_uid)
) {options}',
                ],
                'sqlite' => [
                    'ALTER TABLE {list_columns} ADD COLUMN uid TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_columns} ADD COLUMN input TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_columns} ADD COLUMN choices TEXT NOT NULL DEFAULT \'\'',
                    'UPDATE {list_columns} SET uid = \'c\' || id WHERE uid = \'\'',
                    'ALTER TABLE {list_rows} ADD COLUMN uid TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {list_rows} ADD COLUMN owner_id INTEGER DEFAULT NULL',
                    'UPDATE {list_rows} SET uid = \'r\' || id WHERE uid = \'\'',
                    'ALTER TABLE {lists} ADD COLUMN shared INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE {lists} ADD COLUMN visibility TEXT NOT NULL DEFAULT \'all\'',
                    'ALTER TABLE {lists} ADD COLUMN fill_until TEXT DEFAULT NULL',
                    'ALTER TABLE {lists} ADD COLUMN shared_at TEXT DEFAULT NULL',
                    'ALTER TABLE {lists} ADD COLUMN reminded_at TEXT DEFAULT NULL',
                    'CREATE TABLE IF NOT EXISTS {list_values} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  list_id INTEGER NOT NULL,
  row_uid TEXT NOT NULL,
  col_uid TEXT NOT NULL,
  value TEXT NOT NULL DEFAULT \'\',
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {list_values}_cell ON {list_values} (list_id, row_uid, col_uid)',
                ],
            ],
            // Arbeitsdienste (Domain\WorkDutyService): Dienste mit Datum, Uhrzeit und Ort in der Zeitzone der Kompanie, optional
            // mit einem Termin des internen Kalenders verknüpft (event_key, Titel als Momentaufnahme), und wer darauf steht
            // (work_duty_people: eingeteilt oder selbst gemeldet, Absage mit Grund, Stand nach dem Dienst).
            86 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {work_duties} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  description text NOT NULL,
  duty_date date NOT NULL,
  start_time varchar(5) DEFAULT NULL,
  end_time varchar(5) DEFAULT NULL,
  location varchar(191) NOT NULL DEFAULT \'\',
  needed int(11) DEFAULT NULL,
  self_signup tinyint(1) NOT NULL DEFAULT 1,
  event_key varchar(191) DEFAULT NULL,
  event_title varchar(191) DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY duty_date (duty_date)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {work_duty_people} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  duty_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  source varchar(10) NOT NULL,
  status varchar(10) DEFAULT NULL,
  cancel_note varchar(500) DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY duty_user (duty_id, user_id),
  KEY user_id (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {work_duties} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT \'\',
  duty_date TEXT NOT NULL,
  start_time TEXT DEFAULT NULL,
  end_time TEXT DEFAULT NULL,
  location TEXT NOT NULL DEFAULT \'\',
  needed INTEGER DEFAULT NULL,
  self_signup INTEGER NOT NULL DEFAULT 1,
  event_key TEXT DEFAULT NULL,
  event_title TEXT DEFAULT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {work_duties}_duty_date ON {work_duties} (duty_date)',
                    'CREATE TABLE IF NOT EXISTS {work_duty_people} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  duty_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  source TEXT NOT NULL,
  status TEXT DEFAULT NULL,
  cancel_note TEXT DEFAULT NULL,
  cancelled_at TEXT DEFAULT NULL,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL
)',
                    'CREATE UNIQUE INDEX IF NOT EXISTS {work_duty_people}_duty_user ON {work_duty_people} (duty_id, user_id)',
                    'CREATE INDEX IF NOT EXISTS {work_duty_people}_user_id ON {work_duty_people} (user_id)',
                ],
            ],
            // Arbeitsdienste: Punkte fürs Erscheinen und Strafe fürs Fehlen am Dienst (Vorschlag zum Buchen); points und
            // penalties merken sich den Dienst, aus dem gebucht wurde (work_duty_id, wie attendance_id), gegen doppeltes Buchen.
            87 => [
                'mysql' => [
                    'ALTER TABLE {work_duties} ADD COLUMN points int(11) DEFAULT NULL',
                    'ALTER TABLE {work_duties} ADD COLUMN penalty_cents int(11) DEFAULT NULL',
                    'ALTER TABLE {points} ADD COLUMN work_duty_id bigint(20) unsigned DEFAULT NULL, ADD KEY work_duty_id (work_duty_id)',
                    'ALTER TABLE {penalties} ADD COLUMN work_duty_id bigint(20) unsigned DEFAULT NULL, ADD KEY work_duty_id (work_duty_id)',
                ],
                'sqlite' => [
                    'ALTER TABLE {work_duties} ADD COLUMN points INTEGER DEFAULT NULL',
                    'ALTER TABLE {work_duties} ADD COLUMN penalty_cents INTEGER DEFAULT NULL',
                    'ALTER TABLE {points} ADD COLUMN work_duty_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {points}_work_duty_id ON {points} (work_duty_id)',
                    'ALTER TABLE {penalties} ADD COLUMN work_duty_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {penalties}_work_duty_id ON {penalties} (work_duty_id)',
                ],
            ],
            // Zugänge für KI-Assistenten: Bereiche, die die Person beim Verbinden angehakt hat (Mcp\Areas), mit Komma getrennt;
            // leer = alle Bereiche (Zugänge von vorher und Anfragen, über die noch nicht entschieden ist).
            88 => [
                'mysql' => [
                    'ALTER TABLE {access_tokens} ADD COLUMN areas varchar(1000) NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {oauth_grants} ADD COLUMN areas varchar(1000) NOT NULL DEFAULT \'\'',
                ],
                'sqlite' => [
                    'ALTER TABLE {access_tokens} ADD COLUMN areas TEXT NOT NULL DEFAULT \'\'',
                    'ALTER TABLE {oauth_grants} ADD COLUMN areas TEXT NOT NULL DEFAULT \'\'',
                ],
            ],
            // Materialliste im Inventar (Domain\InventoryService): je Material (Bezeichnung, Einheit, Kategorie) eine feste ID,
            // auf die die Einträge je Ort und die Ausgaben verweisen, statt über den Namen abzugleichen. Die Spalten title, unit
            // und category der Einträge bleiben als Kopie (ältere Versionen lesen sie). Die Zuordnung der vorhandenen Einträge
            // macht InventoryService beim ersten Zugriff (gleiche Bezeichnung und Einheit ohne Groß- und Kleinschreibung, auch
            // für Umlaute, was SQL in SQLite nicht kann); sie wiederholt sich für Einträge, die eine ältere Version anlegt.
            89 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_materials} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(100) NOT NULL,
  unit varchar(20) NOT NULL DEFAULT \'\',
  category varchar(100) NOT NULL DEFAULT \'\',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  deleted_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY deleted_at (deleted_at)
) {options}',
                    'ALTER TABLE {inventory_items} ADD COLUMN material_id bigint(20) unsigned DEFAULT NULL, ADD KEY material_id (material_id)',
                    'ALTER TABLE {inventory_issues} ADD COLUMN material_id bigint(20) unsigned DEFAULT NULL, ADD KEY material_id (material_id)',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_materials} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  unit TEXT NOT NULL DEFAULT \'\',
  category TEXT NOT NULL DEFAULT \'\',
  created_by INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL,
  deleted_at TEXT DEFAULT NULL,
  deleted_by INTEGER DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {inventory_materials}_deleted_at ON {inventory_materials} (deleted_at)',
                    'ALTER TABLE {inventory_items} ADD COLUMN material_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {inventory_items}_material_id ON {inventory_items} (material_id)',
                    'ALTER TABLE {inventory_issues} ADD COLUMN material_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {inventory_issues}_material_id ON {inventory_issues} (material_id)',
                ],
            ],
            // Inventar vormerken (Domain\InventoryReservationService): ein Material der Materialliste (über alle Orte) für ein
            // Konto an ganzen Tagen starts_on bis ends_on. Bezeichnung, Einheit, Kategorie und Name als Momentaufnahme; user_id
            // NULL nach dem Löschen des Kontos (UserData::purge). status: reserved, issued (über „Jetzt ausgeben“ zur Ausgabe
            // geworden), cancelled. Ausgaben aus einer Vormerkung tragen reservation_id und due_on (zurück fällig am).
            90 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_reservations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  material_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  name varchar(190) NOT NULL DEFAULT \'\',
  title varchar(100) NOT NULL,
  category varchar(100) NOT NULL DEFAULT \'\',
  unit varchar(20) NOT NULL DEFAULT \'\',
  quantity decimal(15,3) NOT NULL DEFAULT 0,
  starts_on varchar(10) NOT NULL,
  ends_on varchar(10) NOT NULL,
  note text NOT NULL,
  status varchar(20) NOT NULL DEFAULT \'reserved\',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  cancelled_by bigint(20) unsigned DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  KEY material_id (material_id),
  KEY user_id (user_id),
  KEY ends_on (ends_on)
) {options}',
                    'ALTER TABLE {inventory_issues} ADD COLUMN reservation_id bigint(20) unsigned DEFAULT NULL, ADD KEY reservation_id (reservation_id)',
                    'ALTER TABLE {inventory_issues} ADD COLUMN due_on varchar(10) DEFAULT NULL',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {inventory_reservations} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  material_id INTEGER NOT NULL,
  user_id INTEGER DEFAULT NULL,
  name TEXT NOT NULL DEFAULT \'\',
  title TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT \'\',
  unit TEXT NOT NULL DEFAULT \'\',
  quantity NUMERIC NOT NULL DEFAULT 0,
  starts_on TEXT NOT NULL,
  ends_on TEXT NOT NULL,
  note TEXT NOT NULL DEFAULT \'\',
  status TEXT NOT NULL DEFAULT \'reserved\',
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL,
  updated_at TEXT NOT NULL,
  cancelled_by INTEGER DEFAULT NULL,
  cancelled_at TEXT DEFAULT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {inventory_reservations}_material_id ON {inventory_reservations} (material_id)',
                    'CREATE INDEX IF NOT EXISTS {inventory_reservations}_user_id ON {inventory_reservations} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {inventory_reservations}_ends_on ON {inventory_reservations} (ends_on)',
                    'ALTER TABLE {inventory_issues} ADD COLUMN reservation_id INTEGER DEFAULT NULL',
                    'CREATE INDEX IF NOT EXISTS {inventory_issues}_reservation_id ON {inventory_issues} (reservation_id)',
                    'ALTER TABLE {inventory_issues} ADD COLUMN due_on TEXT DEFAULT NULL',
                ],
            ],
            // Suche in den Dokumenten (Plan „Textsuche in der Dokumentenliste“): Text aus der Datei, den der Browser beim
            // Hochladen ausliest (docText.ts). NULL = noch nicht ausgelesen (ältere Dateien, Upload aus einer älteren
            // Version), '' = die Datei hat keinen Text (Scan, Bild, altes Office-Format).
            91 => [
                'mysql' => ['ALTER TABLE {documents} ADD COLUMN content_text mediumtext DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE {documents} ADD COLUMN content_text TEXT DEFAULT NULL'],
            ],
            // Dokumente aus „Dokumente“ an Terminen der App (Domain\EventDocumentService): owner_type event (öffentlicher
            // Termin) oder calendar_entry (interner Kalender in der App), owner_id der Termin, sort die Reihenfolge.
            92 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {event_documents} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  owner_type varchar(20) NOT NULL,
  owner_id bigint(20) unsigned NOT NULL,
  document_id bigint(20) unsigned NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY owner (owner_type, owner_id),
  KEY document_id (document_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {event_documents} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_type TEXT NOT NULL,
  owner_id INTEGER NOT NULL,
  document_id INTEGER NOT NULL,
  sort INTEGER NOT NULL DEFAULT 0,
  created_by INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {event_documents}_owner ON {event_documents} (owner_type, owner_id)',
                    'CREATE INDEX IF NOT EXISTS {event_documents}_document_id ON {event_documents} (document_id)',
                ],
            ],
            // Alle Arten der Benachrichtigungen zusammen passen mit den neuen kaum noch in 255 Zeichen.
            93 => [
                'mysql' => ["ALTER TABLE {push_subscriptions} MODIFY types varchar(1000) NOT NULL DEFAULT '', MODIFY offered varchar(1000) DEFAULT NULL"],
                'sqlite' => [],
            ],
            // „Passwort vergessen“ per E-Mail (Domain\PasswordResetService, nicht in Sicherungen): user_id 0 = angefragt mit lookup
            // (Benutzername oder E-Mail-Adresse), die Aufgabe macht daraus je Konto einen Link; gespeichert ist nur sein Hash.
            94 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {password_resets} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  lookup varchar(190) NOT NULL DEFAULT \'\',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(191) NOT NULL DEFAULT \'\',
  token_hash varchar(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id),
  KEY token_hash (token_hash)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {password_resets} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lookup TEXT NOT NULL DEFAULT \'\',
  user_id INTEGER NOT NULL DEFAULT 0,
  email TEXT NOT NULL DEFAULT \'\',
  token_hash TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
)',
                    'CREATE INDEX IF NOT EXISTS {password_resets}_user_id ON {password_resets} (user_id)',
                    'CREATE INDEX IF NOT EXISTS {password_resets}_token_hash ON {password_resets} (token_hash)',
                ],
            ],
            // Zweiter Faktor (Domain\SecondFactorService, nicht in Sicherungen): Schlüssel der Authenticator-App,
            // zuletzt benutzter Zeitschritt, Hashes der Ersatzcodes (JSON); enabled_at NULL: angefangen, noch nicht bestätigt.
            95 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {second_factors} (
  user_id bigint(20) unsigned NOT NULL,
  secret varchar(64) NOT NULL,
  last_step bigint(20) NOT NULL DEFAULT 0,
  recovery text NOT NULL,
  created_at datetime NOT NULL,
  enabled_at datetime DEFAULT NULL,
  PRIMARY KEY (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {second_factors} (
  user_id INTEGER PRIMARY KEY,
  secret TEXT NOT NULL,
  last_step INTEGER NOT NULL DEFAULT 0,
  recovery TEXT NOT NULL,
  created_at TEXT NOT NULL,
  enabled_at TEXT DEFAULT NULL
)',
                ],
            ],
            // Eigene Seiten: Entwurf und Veröffentlichen (Issue #273, Domain\PageService). draft: Titel, Zielgruppe, in_app
            // und Blöcke als JSON; in_app 0: nur auf der Webseite. Bestehende Seiten sind veröffentlicht und in der App.
            96 => [
                'mysql' => [
                    'ALTER TABLE {app_pages} ADD COLUMN published tinyint(1) NOT NULL DEFAULT 1',
                    'ALTER TABLE {app_pages} ADD COLUMN in_app tinyint(1) NOT NULL DEFAULT 1',
                    'ALTER TABLE {app_pages} ADD COLUMN draft mediumtext NULL',
                ],
                'sqlite' => [
                    'ALTER TABLE {app_pages} ADD COLUMN published INTEGER NOT NULL DEFAULT 1',
                    'ALTER TABLE {app_pages} ADD COLUMN in_app INTEGER NOT NULL DEFAULT 1',
                    'ALTER TABLE {app_pages} ADD COLUMN draft TEXT DEFAULT NULL',
                ],
            ],
            // „Für Gäste ausblenden“ je Person (Domain\GuestHiddenService): ein Eintrag = ausgeblendet.
            97 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {guest_hidden} (
  user_id bigint(20) unsigned NOT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (user_id)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {guest_hidden} (
  user_id INTEGER PRIMARY KEY,
  updated_by INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Eigenes Logo der Installation und die App-Symbole daraus (Domain\BrandingService), PNG als Base64.
            98 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {brand_images} (
  name varchar(40) NOT NULL,
  data mediumtext NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (name)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {brand_images} (
  name TEXT PRIMARY KEY,
  data TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                ],
            ],
            // Gespeicherte Varianten des Aussehens (Domain\BrandingPresetService): data ist die Einstellung „branding“ als
            // JSON, die Bilder dazu wie in brand_images.
            99 => [
                'mysql' => [
                    'CREATE TABLE IF NOT EXISTS {brand_presets} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(60) NOT NULL,
  data text NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {options}',
                    'CREATE TABLE IF NOT EXISTS {brand_preset_images} (
  preset_id bigint(20) unsigned NOT NULL,
  name varchar(40) NOT NULL,
  data mediumtext NOT NULL,
  PRIMARY KEY  (preset_id,name)
) {options}',
                ],
                'sqlite' => [
                    'CREATE TABLE IF NOT EXISTS {brand_presets} (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  data TEXT NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)',
                    'CREATE TABLE IF NOT EXISTS {brand_preset_images} (
  preset_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  data TEXT NOT NULL,
  PRIMARY KEY (preset_id, name)
)',
                ],
            ],
        ];
    }

    /**
     * Anweisungen für Version 34: Leerzeichen nach der Ländervorwahl (Länder der Auswahl in phone.ts), bei deutschen
     * Handynummern auch nach der Netzvorwahl (015x vierstellig, 016x und 017x dreistellig). Dreistellige Vorwahlen zuerst;
     * jede Nummer wird nur einmal umgeschrieben, weil danach ein Leerzeichen darin steht.
     *
     * @return array{mysql: string[], sqlite: string[]}
     */
    private static function phoneFormat(): array
    {
        // Nur Ziffern nach dem +
        $mysqlOnly = "phone REGEXP '^[+][0-9]+$'";
        $sqliteOnly = "phone GLOB '+[0-9]*' AND substr(phone, 2) NOT GLOB '*[^0-9]*'";
        $sql = ['mysql' => [], 'sqlite' => []];
        // Deutsche Handynummern: Netzvorwahl mit $net Stellen, danach mindestens eine Ziffer
        foreach ([['15', 4], ['16', 3], ['17', 3]] as [$prefix, $net]) {
            $rest = 4 + $net;
            $sql['mysql'][] = "UPDATE {member_contacts} SET phone = CONCAT('+49 ', SUBSTRING(phone, 4, $net), ' ', SUBSTRING(phone, $rest))"
                . " WHERE $mysqlOnly AND phone LIKE '+49$prefix%' AND CHAR_LENGTH(phone) >= $rest";
            $sql['sqlite'][] = "UPDATE {member_contacts} SET phone = '+49 ' || substr(phone, 4, $net) || ' ' || substr(phone, $rest)"
                . " WHERE $sqliteOnly AND phone LIKE '+49$prefix%' AND length(phone) >= $rest";
        }
        foreach (['352', '420', '49', '43', '41', '31', '32', '33', '45', '48', '39', '34', '44', '90'] as $code) {
            $rest = strlen($code) + 2;
            $sql['mysql'][] = "UPDATE {member_contacts} SET phone = CONCAT('+$code ', SUBSTRING(phone, $rest))"
                . " WHERE $mysqlOnly AND phone LIKE '+$code%' AND CHAR_LENGTH(phone) >= $rest";
            $sql['sqlite'][] = "UPDATE {member_contacts} SET phone = '+$code ' || substr(phone, $rest)"
                . " WHERE $sqliteOnly AND phone LIKE '+$code%' AND length(phone) >= $rest";
        }
        return $sql;
    }

    public static function latest(): int
    {
        return max(array_keys(self::all()));
    }
}
