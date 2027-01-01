<?php

namespace App\Domain\Dns;

use InvalidArgumentException;

/**
 * Entrée DNS normalisée, indépendante du fournisseur.
 * Nom relatif à la zone (@ pour la racine). TTL 1 = automatique.
 * MX : priorité + cible. SRV : priorité + « poids port cible ». CAA : « 0 issue "autorité" ».
 */
final readonly class Record
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV', 'NS'];

    public function __construct(
        public string $type,
        public string $name,
        public string $content,
        public int $ttl = 1,
        public ?int $priority = null,
        public bool $proxied = false,
        public ?string $comment = null,
        public string $origin = 'manual',
        public ?string $remoteId = null,
    ) {}

    /** @param array<string, mixed> $a */
    public static function make(array $a, string $zone = ''): self
    {
        if (! isset($a['type'], $a['content']) || array_filter($a, 'is_array') !== []) {
            throw new InvalidArgumentException('Entrée DNS non reconnue : type, nom et valeur attendus.');
        }
        $type = strtoupper((string) $a['type']);
        $content = trim((string) $a['content']);
        if ($type === 'TXT') {
            $content = BindFile::unquote($content);
        }
        if (in_array($type, ['CNAME', 'MX', 'NS'], true) && $content !== '.') {
            $content = rtrim(mb_strtolower($content), '.');
        }
        if ($type === 'SRV') {
            $content = rtrim((string) preg_replace('/\s+/', ' ', mb_strtolower($content)), '.');
        }
        if ($type === 'AAAA' && ($bin = @inet_pton($content)) !== false) {
            $content = (string) inet_ntop($bin);
        }
        $hasPriority = in_array($type, ['MX', 'SRV'], true);

        return new self(
            type: $type,
            name: self::relative((string) ($a['name'] ?? '@'), $zone),
            content: $content,
            ttl: max(1, (int) ($a['ttl'] ?? 1)),
            priority: $hasPriority && isset($a['priority']) && $a['priority'] !== '' ? (int) $a['priority'] : null,
            proxied: (bool) ($a['proxied'] ?? false),
            comment: isset($a['comment']) && $a['comment'] !== '' ? (string) $a['comment'] : null,
            origin: (string) ($a['origin'] ?? 'manual'),
            remoteId: isset($a['remote_id']) ? (string) $a['remote_id'] : null,
        );
    }

    /** Ramène un nom absolu ou relatif à la zone, sans jamais doubler le suffixe. */
    public static function relative(string $name, string $zone): string
    {
        $name = rtrim(mb_strtolower(trim($name)), '.');
        $zone = rtrim(mb_strtolower($zone), '.');
        if ($name === '' || $name === '@' || ($zone !== '' && $name === $zone)) {
            return '@';
        }

        return $zone !== '' && str_ends_with($name, '.'.$zone) ? substr($name, 0, -strlen($zone) - 1) : $name;
    }

    public function absolute(string $zone): string
    {
        return $this->name === '@' ? $zone : $this->name.'.'.$zone;
    }

    /** Identité fonctionnelle : deux entrées de même clé sont des doublons. */
    public function key(): string
    {
        return implode('|', [$this->type, $this->name, $this->content, $this->priority ?? '']);
    }

    /** Un nom de service ou de messagerie ne passe jamais par le proxy HTTP. */
    public function canBeProxied(): bool
    {
        return in_array($this->type, ['A', 'AAAA', 'CNAME'], true)
            && ! preg_match('/^(smtp|mail|rp|send|imap|pop3?|mx\d*|autodiscover|autoconfig|ftp|.*_domainkey|_.*)(\.|$)/', $this->name)
            && ! str_contains($this->name, '._');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'name' => $this->name, 'content' => $this->content, 'ttl' => $this->ttl, 'priority' => $this->priority, 'proxied' => $this->proxied, 'comment' => $this->comment, 'origin' => $this->origin, 'remote_id' => $this->remoteId];
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::make(array_merge($this->toArray(), $changes));
    }
}
