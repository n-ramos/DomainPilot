<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    /** Types réglables par personne. Un test part toujours. */
    public const KINDS = ['alert', 'resolved', 'warning', 'visual', 'action', 'failed', 'done', 'sync', 'update'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'mailed_at' => 'datetime'];
    }

    /** Un accès retiré masque aussi les notifications déjà reçues. @param Builder<self> $query */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id)->where(fn (Builder $q) => $q->whereNull('domain_id')->orWhereIn('domain_id', Domain::query()->visibleTo($user)->select('domains.id')));
    }

    /** @return array<string, mixed> */
    public function row(): array
    {
        return [...$this->only('id', 'kind', 'title', 'body'), 'read' => $this->read_at !== null, 'at' => $this->created_at];
    }
}
