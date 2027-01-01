<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'password', 'preferences'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    private ?Workspace $resolvedWorkspace = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'preferences' => 'array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Workspace, $this> */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')->withPivot('role');
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('role');
    }

    // Un compte appartient à un seul espace ; un sélecteur d'espace n'a pas d'usage pour l'instant.
    public function workspace(): Workspace
    {
        return $this->resolvedWorkspace ??= $this->workspaces()->firstOrFail();
    }

    /** Tout est actif par défaut : seul un refus est enregistré. @param 'push'|'mail' $by */
    public function wantsNotification(string $kind, string $by): bool
    {
        return (bool) data_get($this->preferences, "notifications.{$kind}.{$by}", true);
    }

    public function isOwner(): bool
    {
        return $this->workspace()->getRelation('pivot')->getAttribute('role') === 'owner';
    }
}
