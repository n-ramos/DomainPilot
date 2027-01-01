<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class Quote extends Model
{
    protected $guarded = ['id'];

    use HasUlids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'expires_at' => 'datetime'];
    }
}
