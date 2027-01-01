<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Check extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    /** Chaque mesure retenue alimente le total du jour. Une insertion groupée doit l'écrire elle-même. */
    protected static function booted(): void
    {
        self::created(function (self $c): void {
            if (! $c->maintenance && in_array($c->status, ['up', 'down'], true)) {
                DB::statement('insert into check_days (host_id, day, up, total) values (?, ?, ?, 1)
                    on conflict (host_id, day) do update set up = check_days.up + excluded.up, total = check_days.total + 1', [$c->host_id, $c->checked_at->toDateString(), (int) ($c->status === 'up')]);
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'certificate_expires_at' => 'datetime', 'maintenance' => 'boolean'];
    }
}
