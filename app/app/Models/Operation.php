<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Operation extends Model
{
    protected $guarded = ['id'];

    use HasUlids;

    /** États d'une étape qui attend quelqu'un. */
    public const STOPPED = ['action_required', 'failed'];

    /** États dans lesquels une opération peut repartir. */
    public const RESUMABLE = ['failed', 'action_required', 'waiting'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['plan' => 'array', 'approved_at' => 'datetime', 'finished_at' => 'datetime', 'price' => 'float'];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /** @return HasMany<OperationStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(OperationStep::class)->orderBy('position');
    }

    /** Commande envoyée sans résultat certain : sa trace empêche un second achat, elle ne doit ni être arrêtée ni effacée. */
    public function hasUncertainPurchase(): bool
    {
        return $this->steps->contains(fn (OperationStep $s) => $s->handler === 'purchase' && $s->submitted_at && $s->status !== 'succeeded');
    }
}
