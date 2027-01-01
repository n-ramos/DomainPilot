<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Operations\Operations;
use App\Application\Planning\Plan;
use App\Application\Planning\Planner;
use App\Application\Planning\Profiles;
use App\Application\Planning\Quotes;
use App\Domain\Fqdn;
use App\Http\Requests\ConfigurationRequest;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Connectors\Registrar;
use App\Jobs\CheckDomain;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use App\Models\Quote;
use App\Models\Template;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WizardController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('domains/Wizard', $this->options() + ['domain' => null, 'initial' => null]);
    }

    public function edit(Domain $domain): Response
    {
        $mail = $domain->mailDomains->first();

        return Inertia::render('domains/Wizard', $this->options() + [
            'domain' => $domain->only('id', 'fqdn', 'unicode'),
            'initial' => [
                'mode' => 'connect', 'registrar_id' => $domain->registrar_id, 'profile' => $domain->profile, 'environment' => $domain->environment, 'project_id' => $domain->project_id,
                'hosts' => $domain->hosts->map(fn (Host $h) => $h->only('name', 'environment', 'target', 'connection_id', 'service_type', 'service_id', 'compose_service', 'port', 'path', 'certificate', 'address', 'redirect_to')),
                'services' => $domain->services ?? [],
                // Un domaine seulement repéré chez Resend n'a pas d'expéditeur : l'envoi n'est pas activé pour autant.
                'mail' => ['enabled' => $mail?->from_address !== null, 'fqdn' => $mail?->fqdn, 'from_address' => $mail?->from_address, 'from_name' => $mail?->from_name],
                'sitemap' => data_get($domain->service('search_console')?->data, 'sitemap'),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        $ws = $this->workspace();
        $list = $ws->connections()->where('status', '!=', 'disconnected')->orderBy('id')->get();
        $of = fn (string ...$p) => $list->whereIn('provider', $p)->values();

        return [
            'profiles' => Profiles::all(),
            'templates' => Template::where('workspace_id', $ws->id)->orderBy('name')->get(['id', 'name', 'config']),
            'projects' => $ws->projects()->orderBy('name')->get(['id', 'name']),
            'registrars' => $of(...Connectors::with(Registrar::class))->map(fn (Connection $c) => ['id' => $c->id, 'name' => $c->name, 'provider' => $c->provider, 'status' => $c->status, 'purchase' => $c->can('purchase')]),
            'servers' => $of(...Connectors::with(Platform::class))->map(fn (Connection $c) => ['id' => $c->id, 'name' => $c->name, 'provider' => $c->provider, 'status' => $c->status, 'synced_at' => $c->last_synced_at, 'ip' => data_get($c->inventory, 'servers.0.ip'), 'services' => array_map(fn ($s) => array_intersect_key($s, array_flip(['type', 'id', 'name', 'project', 'environment', 'status'])), data_get($c->inventory, 'services', []))]),
            'connected' => ['cloudflare' => $of('cloudflare')->contains('status', 'connected'), 'resend' => $of('resend')->contains('status', 'connected'), 'google' => $of('google')->contains('status', 'connected'), 'turnstile' => (bool) $of('cloudflare')->first()?->can('turnstile')],
            'purchasesEnabled' => (bool) config('domainpilot.purchases_enabled'),
        ];
    }

    public function quote(Request $request, Quotes $quotes): JsonResponse
    {
        $name = Fqdn::tryParse($request->string('fqdn')->toString()) ?? throw ValidationException::withMessages(['fqdn' => 'Ce nom de domaine n’est pas valide.']);

        return response()->json([
            'fqdn' => $name->ascii, 'unicode' => $name->unicode, 'known' => $this->workspace()->domains()->where('fqdn', $name->ascii)->value('id'),
            'offers' => $request->boolean('buy') ? $quotes->compare($this->workspace(), $name->ascii) : [],
        ]);
    }

    public function plan(ConfigurationRequest $request, Planner $planner, ?Domain $domain = null): JsonResponse
    {
        return response()->json($this->build($request, $planner, $domain)->toArray());
    }

    private function build(ConfigurationRequest $request, Planner $planner, ?Domain $domain): Plan
    {
        $fqdn = $domain?->exists ? $domain->fqdn : $request->fqdn()->ascii;
        $this->checkMail($request, $fqdn);

        return $planner->plan($this->workspace(), $fqdn, $request->config(), $domain?->exists ? $domain : null);
    }

    private function checkMail(ConfigurationRequest $request, string $fqdn): void
    {
        $mail = $request->config()['mail']['fqdn'] ?? $fqdn;
        if ($mail !== $fqdn && ! str_ends_with($mail, '.'.$fqdn)) {
            throw ValidationException::withMessages(['mail.fqdn' => "Le domaine d’envoi doit être {$fqdn} ou l’un de ses sous-domaines."]);
        }
    }

    public function store(ConfigurationRequest $request, Planner $planner, Operations $operations): RedirectResponse
    {
        $name = $request->fqdn();
        $ws = $this->workspace();
        if ($existing = $ws->domains()->where('fqdn', $name->ascii)->first()) {
            throw ValidationException::withMessages(['fqdn' => "{$existing->unicode} est déjà suivi. Ouvre sa fiche pour le configurer."]);
        }
        $c = $request->config();
        $buying = $c['mode'] === 'buy';
        if ($buying && ($request->input('confirm_fqdn') !== $name->ascii || ! $request->boolean('confirm_renewal'))) {
            throw ValidationException::withMessages(['confirm_fqdn' => 'Confirme le nom exact, le prix et les conditions de renouvellement.']);
        }
        $plan = $this->approved($request, $planner, null);
        $quote = $buying ? Quote::find($c['quote_id'] ?? null) : null;
        $domain = null;
        $operation = DB::transaction(function () use ($ws, $name, $c, $plan, $operations, $quote, $buying, &$domain) {
            $domain = $ws->domains()->create([
                'fqdn' => $name->ascii, 'unicode' => $name->unicode, 'state' => $plan->steps === [] ? 'reserved' : 'pending', 'environment' => $c['environment'], 'profile' => $c['profile'],
                'project_id' => $this->projectId($c), 'registrar_id' => $c['registrar_id'] ?? null, 'registrar_label' => $c['registrar_label'] ?? null, 'privacy' => $c['privacy'] ?? ($buying ? true : null),
                'services' => $c['services'], 'purchase_price' => $quote->data['first_year'] ?? null, 'renewal_price' => $quote->data['renewal'] ?? null, 'currency' => $quote->data['currency'] ?? null,
            ]);
            Audit::log($domain, 'domain.created', "{$name->unicode} ajouté");

            return $plan->steps === [] ? $domain : $operations->start($domain, $buying ? 'purchase' : 'setup', 'Mise en place de '.$name->unicode, $plan, $this->user()->id);
        });
        if (! $buying) {
            // Lecture seule et facultative : le contrôle quotidien la refera si le registrar ne répond pas.
            rescue(fn () => CheckDomain::registrar($domain), report: false);
        }
        if ($operation instanceof Domain) {
            $this->toast('Domaine ajouté.');

            return to_route('domains.show', $operation);
        }

        return to_route('operations.show', $operation);
    }

    public function update(ConfigurationRequest $request, Planner $planner, Operations $operations, Domain $domain): RedirectResponse
    {
        $c = $request->config();
        $plan = $this->approved($request, $planner, $domain);
        $before = $domain->services;
        $operation = DB::transaction(function () use ($domain, $c, $plan, $operations) {
            $domain->update(['profile' => $c['profile'], 'environment' => $c['environment'], 'project_id' => $this->projectId($c), 'registrar_id' => $c['registrar_id'] ?? $domain->registrar_id, 'services' => $c['services']]);
            foreach (['monitoring' => 'monitor_enabled', 'preview' => 'preview_enabled'] as $service => $column) {
                if (! ($c['services'][$service] ?? false)) {
                    $domain->hosts()->update([$column => false]);
                    if ($service === 'monitoring') {
                        Incident::close($domain->hosts()->pluck('id')->all());
                    }
                }
            }

            return $plan->steps === [] ? null : $operations->start($domain, 'configure', 'Configuration de '.$domain->unicode, $plan, $this->user()->id);
        });
        Audit::log($domain, 'domain.configured', 'Services modifiés', $before, $c['services']);
        if (! $operation) {
            $this->toast('Configuration enregistrée. Aucun changement externe n’était nécessaire.');

            return to_route('domains.show', $domain);
        }

        return to_route('operations.show', $operation);
    }

    /** Le plan est recalculé : seul celui que l'utilisateur a vu, prix compris, peut partir. */
    private function approved(ConfigurationRequest $request, Planner $planner, ?Domain $domain): Plan
    {
        $plan = $this->build($request, $planner, $domain);
        if ($plan->blocked()) {
            throw ValidationException::withMessages(['plan' => collect($plan->issues)->firstWhere('level', 'error')['message']]);
        }
        if (! hash_equals($plan->hash(), (string) $request->input('plan_hash'))) {
            throw ValidationException::withMessages(['plan' => 'La configuration ou le prix a changé depuis le récapitulatif. Vérifie-le de nouveau.']);
        }

        return $plan;
    }

    /** @param array<string, mixed> $c */
    private function projectId(array $c): ?int
    {
        if (! empty($c['project_name'])) {
            return $this->workspace()->projects()->firstOrCreate(['name' => trim($c['project_name'])])->id;
        }

        return $c['project_id'] ?? null;
    }

    public function saveTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'config' => ['required', 'array:profile,environment,services,hosts,mail'], 'config.services' => ['array'], 'config.services.*' => ['boolean'], 'config.hosts' => ['array', 'max:30'], 'config.hosts.*' => ['string', 'max:190'], 'config.mail' => ['boolean'], 'config.environment' => [Rule::in(['production', 'staging', 'development'])], 'config.profile' => ['string', 'max:40']]);
        Template::updateOrCreate(['workspace_id' => $this->workspace()->id, 'name' => $data['name']], ['config' => $data['config']]);
        $this->toast('Modèle enregistré.');

        return back();
    }

    public function removeTemplate(Template $template): RedirectResponse
    {
        abort_if($template->workspace_id !== $this->workspace()->id, 404);
        $template->delete();
        $this->toast('Modèle supprimé.');

        return back();
    }
}
