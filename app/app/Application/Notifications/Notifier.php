<?php

namespace App\Application\Notifications;

use App\Jobs\SendNotification;
use App\Jobs\SendPush;
use App\Models\Domain;
use App\Models\Notification;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\Workspace;

final class Notifier
{
    /** Alerte complète : canaux de l'espace, cloche et appareils. @param string $key stable par événement : évite tout doublon d'envoi */
    public function send(Domain $domain, string $kind, string $subject, string $body, string $key, string $url): void
    {
        foreach ($domain->workspace->channels()->where('enabled', true)->get() as $channel) {
            SendNotification::dispatch($channel->id, $subject, $body, $key);
        }
        $this->bell($domain->workspace, $domain, $kind, $subject, $body, $key, $url);
    }

    /** Cloche et appareils des personnes qui voient ce domaine ; sans domaine, des propriétaires. */
    public function bell(Workspace $ws, ?Domain $domain, string $kind, string $title, string $body, string $key, ?string $url = null): void
    {
        foreach ($ws->users()->get() as $user) {
            if ($domain ? Domain::query()->visibleTo($user)->whereKey($domain->id)->exists() : $user->isOwner()) {
                $this->to($user, $domain, $kind, $title, $body, $key, $url);
            }
        }
    }

    public function to(User $user, ?Domain $domain, string $kind, string $title, string $body, string $key, ?string $url = null): void
    {
        $n = Notification::firstOrCreate(['user_id' => $user->id, 'key' => $key], ['domain_id' => $domain?->id, 'kind' => $kind, 'title' => mb_substr($title, 0, 250), 'body' => mb_substr($body, 0, 500), 'url' => $url]);
        if ($n->wasRecentlyCreated && $user->wantsNotification($kind, 'push')) {
            foreach (PushSubscription::where('user_id', $user->id)->pluck('id') as $id) {
                SendPush::dispatch($id, $n->id)->afterCommit();
            }
        }
    }
}
