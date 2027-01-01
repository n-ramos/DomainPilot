<?php

namespace App\Application\Planning;

/** Plan lisible, sans effet : ce que l'utilisateur approuve, étape par étape. */
final class Plan
{
    /** @var list<array{key: string, handler: string, label: string, detail: string, depends_on: list<string>, input: array<string, mixed>}> */
    public array $steps = [];

    /** @var list<array{level: string, message: string}> */
    public array $issues = [];

    /** @var array{amount: float|null, currency: string, renewal: float|null, taxes_included: bool}|null */
    public ?array $price = null;

    /** @param array<string, mixed> $input @param list<string> $after */
    public function step(string $key, string $handler, string $label, string $detail, array $input = [], array $after = []): self
    {
        $known = array_column($this->steps, 'key');
        $this->steps[] = ['key' => $key, 'handler' => $handler, 'label' => $label, 'detail' => $detail, 'depends_on' => array_values(array_intersect($after, $known)), 'input' => $input];

        return $this;
    }

    public function block(string $message): void
    {
        $this->issues[] = ['level' => 'error', 'message' => $message];
    }

    public function warn(string $message): void
    {
        $this->issues[] = ['level' => 'warning', 'message' => $message];
    }

    public function blocked(): bool
    {
        return in_array('error', array_column($this->issues, 'level'), true);
    }

    /** L'approbation porte sur cette empreinte : étapes, entrées et prix compris. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([$this->steps, $this->price], JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'steps' => array_map(fn ($s) => ['key' => $s['key'], 'label' => $s['label'], 'detail' => $s['detail'], 'records' => $s['input']['records'] ?? null], $this->steps),
            'issues' => $this->issues, 'price' => $this->price, 'hash' => $this->hash(), 'blocked' => $this->blocked(),
        ];
    }
}
