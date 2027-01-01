<?php

namespace App\Infrastructure\Connectors;

use RuntimeException;

/** Erreur d'un fournisseur, déjà traduite et sans secret. */
final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly string $kind, // auth | forbidden | not_found | conflict | invalid | rate_limited | quota | timeout | server | unsupported
        string $message,
        public readonly ?int $retryAfter = null,
        public readonly ?int $status = null,
        public readonly bool $sent = true, // faux : la demande qui engage n'est pas partie, la renvoyer est sans risque
    ) {
        parent::__construct($message);
    }

    /** Une nouvelle tentative peut réussir sans intervention. */
    public function transient(): bool
    {
        return in_array($this->kind, ['rate_limited', 'timeout', 'server'], true);
    }
}
