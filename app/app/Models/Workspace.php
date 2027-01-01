<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;

class Workspace extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['push_keys'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['settings' => 'array', 'push_keys' => 'encrypted:array'];
    }

    /** Identité de ce serveur auprès des services push, créée au premier usage. @return array{publicKey: string, privateKey: string} */
    public function pushKeys(): array
    {
        return $this->push_keys ?? DB::transaction(function (): array {
            // En changer couperait tous les appareils : une seule création, sous verrou.
            $row = self::query()->lockForUpdate()->findOrFail($this->id);
            if (! $row->push_keys) {
                $row->update(['push_keys' => VAPID::createVapidKeys()]);
            }
            $this->push_keys = $row->push_keys;
            $this->syncOriginalAttribute('push_keys');

            return $row->push_keys;
        });
    }

    /** @return HasMany<Domain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    /** @return HasMany<Connection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** Domaine d'envoi des alertes : choisi dans les paramètres, vérifié et muni de sa clé. */
    public function alertSender(): ?MailDomain
    {
        return MailDomain::whereRelation('domain', 'workspace_id', $this->id)->where('status', 'verified')->whereNotNull('key_secret')->find($this->setting('notification_sender'));
    }

    /** Minutes laissées pour lire une alerte dans l'application avant l'email. */
    public function alertDelay(): int
    {
        return (int) $this->setting('alert_delay', 5);
    }

    /** @return HasMany<Channel, $this> */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_user')->withPivot('role');
    }

    public function connection(string $provider): ?Connection
    {
        return $this->connections()->where('provider', $provider)->where('status', '!=', 'disconnected')->orderBy('id')->first();
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }
}
