<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Operations\Operations;
use App\Application\Planning\Plan;
use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\SafeHttp;
use App\Infrastructure\Net\UnresolvedHost;
use App\Jobs\SendNotification;
use App\Models\Channel;
use App\Models\MailDomain;
use App\Models\Notification;
use App\Models\Probe;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function workspacePage(): Response
    {
        $ws = $this->workspace();

        return Inertia::render('settings/Workspace', [
            'channels' => $ws->channels()->orderBy('id')->get()->map(fn (Channel $c) => ['id' => $c->id, 'type' => $c->type, 'label' => $c->label, 'enabled' => $c->enabled, 'target' => $c->type === 'mail' ? $c->config['to'] : (string) parse_url($c->config['url'], PHP_URL_HOST), 'last_sent_at' => $c->last_sent_at, 'last_error' => $c->last_error, 'duplicate' => $c->type === 'mail' && $ws->users()->where('email', strtolower($c->config['to']))->exists()]),
            'senders' => MailDomain::whereRelation('domain', 'workspace_id', $ws->id)->where('status', 'verified')->orderBy('fqdn')->get()->map(fn (MailDomain $m) => $m->only('id', 'domain_id', 'fqdn', 'from_address', 'from_name') + ['has_key' => $m->key_secret !== null]),
            'delay' => $ws->alertDelay(),
            'sending' => $ws->alertSender() !== null,
            'sender' => $ws->setting('notification_sender'),
            'probes' => Probe::where('workspace_id', $ws->id)->get(['id', 'name', 'last_seen_at']),
            'projects' => $ws->projects()->withCount('domains')->orderBy('name')->get(['id', 'name', 'client']),
            'members' => $ws->users()->orderBy('name')->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->getRelation('pivot')->getAttribute('role')]),
        ]);
    }

    public function preferences(Request $request): RedirectResponse
    {
        $data = $request->validate(['view' => ['sometimes', Rule::in(['grid', 'table'])], 'filters' => ['sometimes', 'array', 'max:8'], 'filters.*' => ['nullable', 'string', 'max:80'],
            'notifications' => ['sometimes', 'array:'.implode(',', Notification::KINDS)], 'notifications.*' => ['array:push,mail'], 'notifications.*.*' => ['boolean']]);
        $user = $this->user();
        $user->update(['preferences' => array_merge($user->preferences ?? [], $data)]);

        return back();
    }

    /** Choix de l'expéditeur, adresse et clé d'envoi en une seule validation. */
    public function sender(Request $request, Operations $operations): RedirectResponse
    {
        $ws = $this->workspace();
        $id = $request->validate(['sender' => ['present', 'nullable', 'integer']])['sender'];
        $mail = $id ? MailDomain::whereRelation('domain', 'workspace_id', $ws->id)->where('status', 'verified')->find($id) ?? abort(422, 'Ce domaine n’est pas vérifié chez Resend.') : null;
        if ($mail) {
            $data = $request->validate(['from_address' => ['required', 'email', 'max:253', 'ends_with:@'.$mail->fqdn], 'from_name' => MailController::NAME, 'delay' => ['required', Rule::in([5, 15, 30, 60])]],
                ['from_address.ends_with' => "L’adresse doit appartenir à {$mail->fqdn}."] + MailController::NAME_ERROR);
            $mail->update(['from_address' => strtolower($data['from_address']), 'from_name' => $data['from_name'] ?? null]);
        }
        $ws->update(['settings' => ['notification_sender' => $mail?->id] + ($mail ? ['alert_delay' => (int) $data['delay']] : []) + ($ws->settings ?? [])]);
        Audit::log($ws, 'settings.sender', $mail ? "Alertes envoyées depuis {$mail->from_address}" : 'Emails d’alerte coupés');
        if ($mail && ! $mail->key_secret) {
            $connection = $ws->connection('resend') ?? abort(422, 'Resend n’est pas connecté.');
            $plan = (new Plan)->step('resend_key', 'resend_key', 'Clé d’envoi', "Limitée à {$mail->fqdn}. Les clés déjà utilisées par tes applications ne changent pas.", ['connection_id' => $connection->id, 'fqdn' => $mail->fqdn]);
            $operation = $operations->start($mail->domain()->sole(), 'mail', "Clé d’envoi de {$mail->fqdn}", $plan, $this->user()->id, sync: true);
            if (! $mail->refresh()->key_secret) {
                return to_route('operations.show', $operation);
            }
        }
        $this->toast($mail ? 'Alertes par email enregistrées.' : 'Alertes par email coupées.');

        return back();
    }

    public function addChannel(Request $request, SafeHttp $http): RedirectResponse
    {
        $data = $request->validate(['type' => ['required', 'in:mail,webhook'], 'label' => ['required', 'string', 'max:60'], 'to' => ['required_if:type,mail', 'nullable', 'email'], 'url' => ['required_if:type,webhook', 'nullable', 'url:https', 'max:500']]);
        if ($data['type'] === 'mail' && $this->workspace()->users()->where('email', strtolower($data['to']))->exists()) {
            throw ValidationException::withMessages(['to' => 'Cette adresse reçoit déjà les alertes non lues.']);
        }
        $secret = null;
        if ($data['type'] === 'webhook') {
            try {
                $http->inspect($data['url']);
            } catch (BlockedDestination|UnresolvedHost $e) {
                throw ValidationException::withMessages(['url' => $e->getMessage()]);
            }
            $secret = Str::random(48);
        }
        $this->workspace()->channels()->create(['type' => $data['type'], 'label' => $data['label'], 'config' => $secret ? ['url' => $data['url'], 'secret' => $secret] : ['to' => $data['to']]]);
        Audit::log($this->workspace(), 'channel.created', "Canal « {$data['label']} » ajouté");
        $this->toast('Canal ajouté.');
        if ($secret) {
            Inertia::flash('once', ['title' => 'Secret de signature', 'hint' => 'Il sert à vérifier l’en-tête X-DomainPilot-Signature. Il ne sera plus affiché.', 'value' => $secret]);
        }

        return back();
    }

    public function toggleChannel(Channel $channel): RedirectResponse
    {
        abort_if($channel->workspace_id !== $this->workspace()->id, 404);
        $channel->update(['enabled' => ! $channel->enabled]);

        return back();
    }

    public function testChannel(Channel $channel): RedirectResponse
    {
        abort_if($channel->workspace_id !== $this->workspace()->id, 404);
        SendNotification::dispatch($channel->id, 'Test DomainPilot', 'Ce canal reçoit bien les alertes.', 'test:'.Str::uuid());
        $this->toast('Test envoyé au canal.', 'info');

        return back();
    }

    public function removeChannel(Channel $channel): RedirectResponse
    {
        abort_if($channel->workspace_id !== $this->workspace()->id, 404);
        $channel->delete();
        Audit::log($this->workspace(), 'channel.removed', "Canal « {$channel->label} » retiré");
        $this->toast('Canal retiré.');

        return back();
    }

    public function addProbe(Request $request): RedirectResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:40']])['name'];
        $token = 'dpp_'.Str::random(48);
        Probe::create(['workspace_id' => $this->workspace()->id, 'name' => $name, 'token_hash' => hash('sha256', $token)]);
        Audit::log($this->workspace(), 'probe.created', "Sonde « {$name} » créée");
        Inertia::flash('once', ['title' => 'Jeton de la sonde', 'hint' => 'Il ne sera plus affiché. Voir la documentation des sondes externes.', 'value' => $token]);

        return back();
    }

    public function removeProbe(Probe $probe): RedirectResponse
    {
        abort_if($probe->workspace_id !== $this->workspace()->id, 404);
        $probe->delete();
        Audit::log($this->workspace(), 'probe.removed', "Sonde « {$probe->name} » révoquée");
        $this->toast('Sonde révoquée.');

        return back();
    }

    public function endSession(Request $request, string $id): RedirectResponse
    {
        $rows = DB::table('sessions')->where('user_id', $this->user()->id)->where('id', '!=', $request->session()->getId());
        // L'identifiant réel n'est jamais envoyé au navigateur.
        $closed = false;
        foreach ($rows->pluck('id') as $sid) {
            if ($id === 'all' || hash_equals(hash('sha256', $sid), $id)) {
                DB::table('sessions')->where('id', $sid)->delete();
                $closed = true;
            }
        }
        // « Rester connecté » rouvrirait la session fermée : le jeton est commun à tous les appareils.
        if ($closed || $id === 'all') {
            $this->user()->forceFill(['remember_token' => Str::random(60)])->save();
        }
        Audit::log($this->workspace(), 'session.ended', $id === 'all' ? 'Autres sessions fermées' : 'Session fermée');
        $this->toast('Session fermée.');

        return back();
    }
}
