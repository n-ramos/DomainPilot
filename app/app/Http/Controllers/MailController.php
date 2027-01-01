<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Notifications\Mailer;
use App\Application\Operations\Operations;
use App\Application\Planning\Plan;
use App\Domain\Fqdn;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Resend\Resend;
use App\Models\Domain;
use App\Models\MailDomain;
use App\Models\MailMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MailController extends Controller
{
    /** Un nom, pas une adresse : « a@b.fr <c@b.fr> » ressemble à une usurpation. */
    public const NAME = ['nullable', 'string', 'max:80', 'not_regex:/[<>"@\r\n]/'];

    public const NAME_ERROR = ['from_name.not_regex' => 'Écris un nom, par exemple « DomainPilot », pas une adresse.'];

    public function index(): Response
    {
        $user = $this->user();
        $domains = Domain::query()->visibleTo($user)->whereNull('archived_at')->with(['mailDomains', 'serviceStates'])->orderBy('fqdn')->get();
        $ids = $domains->flatMap->mailDomains->pluck('id');
        $resend = $this->workspace()->connection('resend');
        $sent = fn () => MailMessage::where('workspace_id', $this->workspace()->id)->whereNotNull('remote_id');

        return Inertia::render('mail/Index', [
            'connection' => $user->isOwner() && $resend ? ['status' => $resend->status, 'can_manage' => $resend->can('domains'), 'error' => $resend->last_error, 'synced_at' => $resend->last_synced_at, 'domains' => count(data_get($resend->inventory, 'domains', []))] : null,
            'webhook' => (bool) config('domainpilot.resend.webhook_secret'),
            'limits' => Resend::limits($resend),
            'plan' => $user->isOwner() ? data_get($resend?->meta, 'usage') : null,
            'usage' => $user->isOwner() ? ['today' => $sent()->where('created_at', '>=', now()->utc()->startOfDay())->count(), 'month' => $sent()->where('created_at', '>=', now()->startOfMonth())->count()] : null,
            'domains' => $domains->flatMap(fn (Domain $d) => $d->mailDomains->map(fn (MailDomain $m) => ['id' => $m->id, 'domain_id' => $d->id, 'fqdn' => Fqdn::show($m->fqdn), 'status' => $m->status, 'from' => $m->from_address, 'key' => $m->key_secret !== null, 'checked_at' => $m->checked_at, 'dmarc' => $d->service('dmarc')?->state]))->values(),
            'elsewhere' => $user->isOwner() ? array_values(array_diff(array_column((array) data_get($resend?->inventory, 'domains', []), 'fqdn'), MailDomain::whereRelation('domain', 'workspace_id', $this->workspace()->id)->pluck('fqdn')->all())) : [],
            'without' => $domains->filter(fn (Domain $d) => $d->mailDomains->isEmpty())->map(fn (Domain $d) => $d->only('id', 'unicode'))->values(),
            'messages' => MailMessage::whereIn('mail_domain_id', $ids)->latest('id')->limit(30)->get(['id', 'mail_domain_id', 'kind', 'recipient', 'status', 'error', 'created_at']),
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(Domain $domain): array
    {
        return [
            'domains' => $domain->mailDomains->map(fn (MailDomain $m) => ['records' => self::sending($m)] + $m->only('id', 'fqdn', 'status', 'from_address', 'from_name', 'checked_at', 'next_check_at', 'verify_attempts', 'last_error') + ['has_key' => $m->key_secret !== null]),
            'dmarc' => $domain->service('dmarc')?->only('state', 'message', 'data'),
            'reception' => $domain->zone ? $domain->zone->records()->where('type', 'MX')->where('origin', '!=', 'resend')->orderBy('priority')->get(['name', 'content', 'priority']) : [],
            'messages' => MailMessage::whereIn('mail_domain_id', $domain->mailDomains->pluck('id'))->latest('id')->limit(15)->get(['id', 'kind', 'recipient', 'status', 'error', 'created_at']),
        ];
    }

    /** Resend propose aussi un MX de réception : hors périmètre, il n'est ni publié ni affiché. @return list<array<string, mixed>> */
    private static function sending(MailDomain $m): array
    {
        return array_values(array_filter($m->records ?? [], fn ($r) => ! in_array($r['record'] ?? '', ['Receiving', 'Inbound'], true)));
    }

    public function update(Request $request, Domain $domain, MailDomain $mail): RedirectResponse
    {
        $data = $request->validate(['from_address' => ['required', 'email', 'max:253', 'ends_with:@'.$mail->fqdn], 'from_name' => self::NAME, 'key' => ['nullable', 'string', 'max:200', 'starts_with:re_']], ['from_address.ends_with' => "L’expéditeur doit appartenir à {$mail->fqdn}."] + self::NAME_ERROR);
        $mail->update(['from_address' => strtolower($data['from_address']), 'from_name' => $data['from_name'] ?? null] + (! empty($data['key']) ? ['key_secret' => $data['key'], 'key_id' => null] : []));
        Audit::log($domain, 'mail.updated', "Expéditeur de {$mail->fqdn} modifié");
        $this->toast('Expéditeur enregistré.');

        return back();
    }

    public function test(Request $request, Domain $domain, MailDomain $mail, Mailer $mailer): RedirectResponse
    {
        // La clé vient du formulaire affiché : un double clic ou un renvoi ne produit qu'un seul email.
        $data = $request->validate(['to' => ['required', 'email', 'max:253'], 'nonce' => ['required', 'uuid']]);
        $message = $mailer->send($mail, 'test', $data['to'], 'Test DomainPilot', "Cet email confirme que l’envoi depuis {$mail->fqdn} fonctionne.\n\nEnvoyé à la demande de {$this->user()->name}.", 'test:'.$mail->id.':'.$data['nonce']);
        Audit::log($domain, 'mail.test', "Email de test envoyé depuis {$mail->fqdn}", null, ['recipient' => $data['to'], 'status' => $message->status]);
        $this->toast('Accepté par Resend. La livraison sera confirmée par le webhook.');

        return back();
    }

    public function refresh(Domain $domain, MailDomain $mail): RedirectResponse
    {
        $connection = $domain->workspace->connection('resend') ?? abort(422, 'Resend n’est pas connecté.');
        $remote = Connectors::resend($connection)->domain((string) $mail->remote_id);
        $mail->update(['status' => $remote['status'], 'records' => $remote['records'] ?? $mail->records, 'checked_at' => now()]);
        $this->toast('État relu chez Resend.');

        return back();
    }

    public function reveal(Domain $domain, MailDomain $mail): JsonResponse
    {
        abort_unless($mail->key_secret !== null, 404);
        Audit::log($domain, 'mail.key_revealed', "Clé d’envoi de {$mail->fqdn} affichée", level: 'warning');

        return response()->json(['secret' => $mail->key_secret])->header('Cache-Control', 'no-store');
    }

    public function rotate(Domain $domain, MailDomain $mail, Operations $operations): RedirectResponse
    {
        $connection = $domain->workspace->connection('resend') ?? abort(422, 'Resend n’est pas connecté.');
        $plan = (new Plan)->step('resend_key', 'resend_key', 'Nouvelle clé d’envoi', "Limitée à {$mail->fqdn}. ".($mail->key_secret ? 'L’ancienne reste active jusqu’à ce que tu la révoques.' : 'Les clés déjà utilisées par tes applications ne changent pas.'), ['connection_id' => $connection->id, 'fqdn' => $mail->fqdn, 'rotate' => true]);

        return to_route('operations.show', $operations->start($domain, 'mail', ($mail->key_secret ? 'Rotation de la clé' : 'Clé d’envoi')." de {$mail->fqdn}", $plan, $this->user()->id));
    }
}
