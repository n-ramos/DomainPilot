<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DnsZone extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['complete' => 'boolean', 'synced_at' => 'datetime'];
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

    /** @return HasMany<DnsRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(DnsRecord::class, 'zone_id');
    }

    /** @return HasMany<DnsVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DnsVersion::class, 'zone_id');
    }

    /** « $this->connection » désignerait ici la connexion à la base, pas la relation. */
    public function onCloudflare(): bool
    {
        return $this->getRelationValue('connection')?->provider === 'cloudflare';
    }
}
