<?php

namespace App\Infrastructure\Connectors\Resend;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Models\Connection;
use Illuminate\Http\Client\Response;

/** https://resend.com/docs/api-reference — la clé d'administration vient de l'environnement, jamais de la base. */
final class Resend extends Connector
{
    protected const NAME = 'Resend';

    public const BASE = 'https://api.resend.com';

    public const LABEL = 'Resend';

    public const TEXT = 'Domaines d’envoi, vérification et clés limitées.';

    public const HELP = 'La clé d’administration reste dans l’environnement du serveur (RESEND_ADMIN_API_KEY).';

    public const DOCS = 'https://resend.com/docs/';

    public const ICON = 'mail';

    public const MANY = false;

    private ?string $sendingKey = null;

    protected function token(): string
    {
        return $this->sendingKey ?? (string) config('domainpilot.resend.admin_key');
    }

    /** Les envois utilisent une clé dédiée, limitée au domaine. */
    public function withSendingKey(string $key): self
    {
        $c = clone $this;
        $c->sendingKey = $key;

        return $c;
    }

    public function test(): array
    {
        if ($this->token() === '') {
            throw new ApiException('auth', 'Resend : RESEND_ADMIN_API_KEY est absente de l’environnement du serveur.');
        }
        try {
            $this->usage($this->call('GET', '/domains', ['limit' => 1]));
        } catch (ApiException $e) {
            if ($e->kind === 'forbidden') {
                return ['domains' => self::no('Clé limitée à l’envoi : gestion des domaines impossible.'), 'keys' => self::no('Clé limitée à l’envoi.'), 'send' => self::yes('Expéditeur déjà vérifié uniquement.')];
            }
            throw $e;
        }

        return ['domains' => self::yes(), 'keys' => self::yes('Clés sending_access restreintes par domain_id.'), 'send' => self::yes()];
    }

    public function inventory(): array
    {
        // Une clé limitée à l'envoi ne liste pas les domaines.
        $rows = $this->connection->can('domains') ? $this->domains() : [];

        return ['domains' => array_map(fn ($d) => ['fqdn' => strtolower($d['name']), 'id' => $d['id'], 'status' => $d['status']], $rows)];
    }

    /** Consommation de tout le compte. L'API ne nomme pas l'offre, mais n'envoie la consommation du jour qu'aux comptes gratuits. */
    private function usage(Response $r): void
    {
        $read = fn (string $h) => is_numeric($r->header($h)) ? (int) $r->header($h) : null;
        $day = $read('x-resend-daily-quota');
        $month = $read('x-resend-monthly-quota');
        // Selon la route appelée, Resend n'envoie pas ces en-têtes : la dernière lecture reste valable.
        if ($day === null && $month === null) {
            return;
        }
        $this->connection->meta = ['usage' => ['free' => $day !== null, 'today' => $day, 'month' => $month]] + ($this->connection->meta ?? []);
    }

    /** Un réglage du serveur prime ; null : limite inconnue, Resend tranche. @return array{domains: ?int, daily: ?int, monthly: ?int} */
    public static function limits(?Connection $c): array
    {
        $free = data_get($c?->meta, 'usage.free') === true;
        $set = config('domainpilot.resend.limits');

        // Offre gratuite relevée le 31/12/2026.
        return ['domains' => $set['domains'] ?? ($free ? 3 : null), 'daily' => $set['daily'] ?? ($free ? 100 : null), 'monthly' => $set['monthly'] ?? ($free ? 3000 : null)];
    }

    /** @return list<array<string, mixed>> toutes les pages */
    public function domains(): array
    {
        $out = [];
        $after = null;
        do {
            $json = $this->call('GET', '/domains', array_filter(['limit' => 100, 'after' => $after]))->json();
            $out = [...$out, ...($json['data'] ?? [])];
            $after = end($json['data'])['id'] ?? null;
        } while (($json['has_more'] ?? false) && $after);

        return $out;
    }

    /** @return array<string, mixed>|null correspondance exacte : un parent vérifié ne vaut pas pour ses sous-domaines */
    public function findDomain(string $fqdn): ?array
    {
        foreach ($this->domains() as $d) {
            if (strtolower($d['name']) === $fqdn) {
                return $d;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function domain(string $id): array
    {
        return (array) $this->call('GET', "/domains/{$id}")->json();
    }

    /** @return array<string, mixed> */
    public function createDomain(string $fqdn, string $region, ?string $returnPath = null): array
    {
        return (array) $this->call('POST', '/domains', array_filter(['name' => $fqdn, 'region' => $region, 'custom_return_path' => $returnPath]) + ['open_tracking' => false, 'click_tracking' => false, 'capabilities' => ['sending' => 'enabled', 'receiving' => 'disabled']])->json();
    }

    public function verifyDomain(string $id): void
    {
        $this->call('POST', "/domains/{$id}/verify");
    }

    /** @return array{id: string, token: string} */
    public function createSendingKey(string $name, string $domainId): array
    {
        $json = $this->call('POST', '/api-keys', ['name' => $name, 'permission' => 'sending_access', 'domain_id' => $domainId])->json();

        return ['id' => $json['id'], 'token' => $json['token']];
    }

    public function send(string $from, string $to, string $subject, string $text, string $idempotencyKey): string
    {
        $r = $this->call('POST', '/emails', ['from' => $from, 'to' => [$to], 'subject' => $subject, 'text' => $text], ['Idempotency-Key' => $idempotencyKey]);
        $this->usage($r);
        if ($this->connection->isDirty('meta')) {
            $this->connection->save();
        }

        return (string) $r->json('id');
    }

    protected function error(Response $r): ApiException
    {
        $name = (string) $r->json('name');
        if ($r->status() === 401 && $name === 'restricted_api_key') {
            return new ApiException('forbidden', 'Resend : cette clé ne permet que l’envoi.', status: 401);
        }
        if (in_array($name, ['daily_quota_exceeded', 'monthly_quota_exceeded'], true)) {
            return new ApiException('quota', $name === 'daily_quota_exceeded' ? 'Resend : quota journalier atteint.' : 'Resend : quota mensuel atteint.', status: 429);
        }

        return parent::error($r);
    }
}
