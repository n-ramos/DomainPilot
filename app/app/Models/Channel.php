<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Channel extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['config'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['config' => 'encrypted:array', 'enabled' => 'boolean', 'last_sent_at' => 'datetime'];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
