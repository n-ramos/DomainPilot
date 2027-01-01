<?php

namespace App\Infrastructure\Connectors;

use App\Domain\Dns\Record;

interface DnsProvider
{
    /** Vrai si les valeurs de même nom et de même type partagent un seul TTL. */
    public const SHARED_TTL = false;

    /** @return array{id: string, status: string, nameservers: list<string>}|null */
    public function findZone(string $fqdn): ?array;

    /** @return list<Record> */
    public function records(string $zoneId, string $fqdn): array;

    /** Entrées publiées que le dernier records() n'a pas pu rendre à l'identique, sous la forme « ALIAS @ ». Une migration s'arrête dessus. @return list<string> */
    public function unread(): array;

    /** L'entrée telle que ce fournisseur la relira après écriture : TTL ramené dans ses bornes, ce qu'il ne garde pas retiré. */
    public function stored(Record $r): Record;

    /** @param array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null} $change */
    public function applyChange(string $zoneId, string $fqdn, array $change): void;
}
