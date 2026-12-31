<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

/** Das Cockpit gibt zu diesem Update-Schlüssel nichts heraus; $reason wie im Protokoll (z. B. unknown_key, blocked). */
final class UpdateKeyRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
