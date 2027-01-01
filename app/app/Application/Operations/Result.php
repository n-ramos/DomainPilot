<?php

namespace App\Application\Operations;

final readonly class Result
{
    /** @param array<string, mixed> $output */
    private function __construct(public string $status, public ?string $message = null, public array $output = [], public int $retryIn = 0) {}

    /** @param array<string, mixed> $output */
    public static function done(?string $message = null, array $output = []): self
    {
        return new self('succeeded', $message, $output);
    }

    /** Attente normale (propagation, vérification distante). @param array<string, mixed> $output */
    public static function wait(string $message, int $seconds, array $output = []): self
    {
        return new self('waiting', $message, $output, $seconds);
    }

    /** L'utilisateur doit agir ou approuver. @param array<string, mixed> $output */
    public static function action(string $message, array $output = []): self
    {
        return new self('action_required', $message, $output);
    }

    public static function fail(string $message): self
    {
        return new self('failed', $message);
    }
}
