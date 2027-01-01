<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Incident extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    /** Surveillance coupée : plus rien ne viendrait refermer ces incidents. @param list<int> $hostIds */
    public static function close(array $hostIds): void
    {
        self::whereIn('host_id', $hostIds)->whereNull('resolved_at')->update(['resolved_at' => now()]);
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
