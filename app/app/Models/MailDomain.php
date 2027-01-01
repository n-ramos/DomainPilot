<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailDomain extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['key_secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['records' => 'array', 'key_secret' => 'encrypted', 'checked_at' => 'datetime', 'next_check_at' => 'datetime'];
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
