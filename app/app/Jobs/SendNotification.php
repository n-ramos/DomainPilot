<?php

namespace App\Jobs;

use App\Application\Notifications\Mailer;
use App\Infrastructure\Net\SafeHttp;
use App\Models\Channel;
use App\Models\MailDomain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use RuntimeException;
use Throwable;

final class SendNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $channelId, public string $subject, public string $body, public string $key) {}

    public function handle(Mailer $mailer, SafeHttp $http): void
    {
        $channel = Channel::find($this->channelId);
        if (! $channel?->enabled) {
            return;
        }
        $config = $channel->config;
        if ($channel->type === 'mail') {
            $sender = MailDomain::whereRelation('domain', 'workspace_id', $channel->workspace_id)->find($channel->workspace->setting('notification_sender'));
            if (! $sender) {
                $channel->update(['last_error' => 'Aucun expéditeur choisi dans les paramètres.']);

                return;
            }
            $mailer->send($sender, 'notification', $config['to'], $this->subject, $this->body, "notif:{$channel->id}:{$this->key}");
        } else {
            $payload = ['id' => $this->key, 'subject' => $this->subject, 'text' => $this->body, 'sent_at' => now()->toIso8601String()];
            $time = (string) time();
            try {
                $http->post($config['url'], $payload, ['X-DomainPilot-Timestamp' => $time, 'X-DomainPilot-Signature' => hash_hmac('sha256', $time.'.'.json_encode($payload), $config['secret'])])->throw();
            } catch (Throwable $e) {
                // L'adresse du canal vaut souvent un secret : ni message d'origine, ni exception précédente dans les journaux.
                throw new RuntimeException('Webhook en échec, '.($e instanceof RequestException ? 'code '.$e->response->status() : 'sans réponse').'.');
            }
        }
        $channel->update(['last_sent_at' => now(), 'last_error' => null]);
    }

    public function failed(?Throwable $e): void
    {
        Channel::whereKey($this->channelId)->update(['last_error' => 'Dernier envoi en échec le '.now()->timezone(config('domainpilot.timezone'))->format('d/m/Y H:i').'.']);
    }
}
