<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\PushSubscription;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use RuntimeException;
use Throwable;

final class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $subscriptionId, public int $notificationId) {}

    public function handle(): void
    {
        $device = PushSubscription::with('user')->find($this->subscriptionId);
        $notification = Notification::find($this->notificationId);
        // Lue entre-temps sur un autre appareil : inutile de faire sonner celui-ci.
        if (! $device || ! $notification || $notification->read_at) {
            return;
        }
        $ws = $device->user->workspace();
        // L'ouverture et le rétablissement d'un même incident occupent une seule place à l'écran.
        $tag = (string) preg_replace('/:(open|resolved)$/', '', $notification->key);
        $payload = ['title' => $notification->title, 'body' => $notification->body, 'tag' => $tag, 'url' => route('notifications.open', $notification, false),
            'unread' => Notification::query()->visibleTo($device->user)->whereNull('read_at')->count()];
        $push = new WebPush(
            ['VAPID' => ['subject' => config('app.url')] + $ws->pushKeys()],
            ['TTL' => 86400, 'urgency' => 'high', 'topic' => substr(hash('sha256', $tag), 0, 32)],
            Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->buildClient(),
        );
        $report = $push->sendOneNotification(Subscription::create($device->subscription), (string) json_encode($payload));
        if ($report->isSubscriptionExpired()) {
            $device->delete();

            return;
        }
        if (! $report->isSuccess()) {
            // Le motif brut contient l'adresse privée de l'appareil : seul le code est conservé.
            throw new RuntimeException('Notification refusée par le service push, code '.($report->getResponse()?->getStatusCode() ?? 'inconnu').'.');
        }
        $device->update(['last_sent_at' => now(), 'last_error' => null]);
    }

    public function failed(?Throwable $e): void
    {
        PushSubscription::whereKey($this->subscriptionId)->update(['last_error' => 'Dernier envoi en échec le '.now()->timezone(config('domainpilot.timezone'))->format('d/m/Y H:i').'.']);
    }
}
