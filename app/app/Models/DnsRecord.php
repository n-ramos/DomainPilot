<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DnsRecord extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['proxied' => 'boolean', 'ttl' => 'integer', 'priority' => 'integer'];
    }
}
