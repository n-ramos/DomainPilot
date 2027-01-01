<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SearchStat extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'fetched_at' => 'datetime'];
    }
}
