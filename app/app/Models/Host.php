<?php

namespace App\Models;

use App\Domain\Fqdn;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Host extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['preview_masks' => 'array', 'preview_enabled' => 'boolean', 'monitor_enabled' => 'boolean', 'next_check_at' => 'datetime', 'next_preview_at' => 'datetime'];
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return HasMany<Check, $this> */
    public function checks(): HasMany
    {
        return $this->hasMany(Check::class);
    }

    /** @return HasMany<Preview, $this> */
    public function previews(): HasMany
    {
        return $this->hasMany(Preview::class);
    }

    /** @return HasMany<Incident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function fqdn(): string
    {
        return $this->name === '@' ? $this->domain->fqdn : $this->name.'.'.$this->domain->fqdn;
    }

    /** Nom affiché, accents compris. */
    public function label(): string
    {
        return Fqdn::show($this->fqdn());
    }

    public function hasSite(): bool
    {
        return $this->target !== 'none';
    }

    /** Servi par une application d'une plateforme connectée (Dokploy, Coolify). */
    public function hosted(): bool
    {
        return in_array($this->target, Connectors::with(Platform::class), true);
    }
}
