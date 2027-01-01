<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceState extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'secret' => 'encrypted', 'checked_at' => 'datetime'];
    }
}
