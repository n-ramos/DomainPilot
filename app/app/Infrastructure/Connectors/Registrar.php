<?php

namespace App\Infrastructure\Connectors;

interface Registrar
{
    /** @return list<array<string, mixed>> fiches normalisées : fqdn, expires_at, auto_renew, nameservers, privacy */
    public function domains(): array;

    /** @return array<string, mixed>|null */
    public function domain(string $fqdn): ?array;

    /** @return array<string, mixed> available, currency, first_year, renewal, privacy_price, taxes_included, premium, note */
    public function check(string $fqdn): array;

    /**
     * Envoie une commande payante. À n'appeler qu'une fois : voir PurchaseDomain.
     * Un échec avant la commande elle-même (contrôle préalable) lève une ApiException « sent: false ».
     *
     * @param  array<string, mixed>  $quote
     */
    public function order(string $fqdn, array $quote, bool $privacy): void;

    /** @return 'registered'|'pending'|'failed'|'absent' */
    public function orderStatus(string $fqdn): string;

    /** @param list<string> $nameservers */
    public function setNameservers(string $fqdn, array $nameservers): void;

    /** @return list<array<string, mixed>> */
    public function dsRecords(string $fqdn): array;

    /** @param array<string, mixed> $key algorithm, public_key, flags */
    public function addDs(string $fqdn, array $key): void;
}
