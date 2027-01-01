<?php

namespace App\Http\Controllers;

use App\Http\Support\Svix;
use App\Models\Connection;
use App\Models\Host;
use App\Models\MailDomain;
use App\Models\MailMessage;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WebhookController extends Controller
{
    private const RANK = ['pending' => 0, 'accepted' => 1, 'sent' => 2, 'delayed' => 3, 'delivered' => 4, 'opened' => 5, 'clicked' => 6, 'suppressed' => 7, 'failed' => 7, 'bounced' => 8, 'complained' => 9];

    public function resend(Request $request): JsonResponse
    {
        $secret = (string) config('domainpilot.resend.webhook_secret');
        abort_if($secret === '', 404);
        $raw = $request->getContent();
        $id = (string) $request->header('svix-id');
        abort_unless(Svix::valid($secret, $id, (string) $request->header('svix-timestamp'), (string) $request->header('svix-signature'), $raw), 401, 'Signature refusée.');
        $event = (array) json_decode($raw, true);
        $type = (string) data_get($event, 'type');
        DB::transaction(function () use ($id, $type, $event): void {
            // Ni contenu ni destinataire conservés : seulement de quoi suivre l'état.
            $row = WebhookEvent::firstOrCreate(['source' => 'resend', 'event_id' => $id], ['type' => $type, 'summary' => ['object' => data_get($event, 'data.email_id') ?? data_get($event, 'data.id')]]);
            if (! $row->wasRecentlyCreated) {
                return;
            }
            if (str_starts_with($type, 'email.')) {
                $message = MailMessage::where('remote_id', data_get($event, 'data.email_id'))->lockForUpdate()->first();
                $status = ['email.delivery_delayed' => 'delayed'][$type] ?? substr($type, 6);
                // Les événements arrivent dans le désordre : un état ne régresse jamais.
                if ($message && (self::RANK[$status] ?? -1) > (self::RANK[$message->status] ?? 0)) {
                    $message->update(['status' => $status, 'error' => in_array($status, ['bounced', 'failed', 'suppressed'], true) ? mb_substr((string) data_get($event, 'data.'.($status === 'bounced' ? 'bounce' : $status).'.reason', data_get($event, 'data.bounce.message', '')), 0, 250) : null]);
                }
            } elseif ($type === 'domain.updated') {
                MailDomain::where('remote_id', data_get($event, 'data.id'))->each(fn (MailDomain $m) => $m->update(['status' => data_get($event, 'data.status', $m->status), 'records' => data_get($event, 'data.records', $m->records), 'checked_at' => now()]));
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Notification personnalisée de Dokploy ou de Coolify : un déploiement réussi déclenche une nouvelle capture. */
    public function deployed(Request $request, string $platform, Connection $connection, string $token): JsonResponse
    {
        $hook = (string) data_get($connection->credentials, 'hook');
        abort_unless($connection->provider === $platform && $hook !== '' && hash_equals($hook, $token), 404);
        $coolify = $request->input('event') === 'deployment_success' && ! $request->filled('pull_request_id');
        if ($coolify || $request->input('status') === 'success' || $request->input('type') === 'build') {
            $q = Host::where('connection_id', $connection->id)->where('preview_enabled', true);
            if (is_string($name = $request->input('applicationName') ?? $request->input('application_name')) && $name !== '') {
                $q->where('service_label', $name);
            }
            $q->update(['next_preview_at' => now()->addSeconds(30)]);
        }

        return response()->json(['ok' => true]);
    }
}
