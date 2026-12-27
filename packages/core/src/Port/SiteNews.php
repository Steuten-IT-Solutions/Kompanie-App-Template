<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/**
 * Beiträge der eigenen Webseite, die sich dort auch schreiben lassen (Quelle „site“): in der eigenständigen App die einer
 * verbundenen WordPress-Seite. available() sagt, ob es eine solche Verbindung gerade gibt.
 */
interface SiteNews extends NewsSource, NewsEditor
{
}
