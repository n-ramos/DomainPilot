<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Google\Google;
use App\Jobs\FetchSearchStats;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\SearchStat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SearchController extends Controller
{
    public function index(): Response
    {
        $rows = Domain::query()->visibleTo($this->user())->whereNull('archived_at')->with('serviceStates')->orderBy('fqdn')->get();
        $stats = SearchStat::whereIn('domain_id', $rows->pluck('id'))->where('days', 30)->get()->keyBy('domain_id');

        return Inertia::render('search/Index', [
            'connected' => $this->workspace()->connection('google') !== null, 'configured' => (bool) config('domainpilot.google.client_id'),
            'domains' => $rows->map(fn (Domain $d) => ['id' => $d->id, 'unicode' => $d->unicode, 'state' => $d->service('search_console')?->state, 'message' => $d->service('search_console')?->message, 'eligible' => $this->eligible($d), 'current' => $stats->get($d->id)?->data['current'] ?? null, 'previous' => $stats->get($d->id)?->data['previous'] ?? null, 'fetched_at' => $stats->get($d->id)?->fetched_at]),
        ]);
    }

    private function eligible(Domain $d): bool
    {
        return $d->environment === 'production' && ! in_array($d->profile, ['api', 'private', 'staging', 'reserved'], true);
    }

    public function connect(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        if (! config('domainpilot.google.client_id')) {
            $this->toast('GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET sont absents de l’environnement du serveur.', 'error');

            return back();
        }
        $request->session()->put('google_state', $state = Str::random(40));

        return Inertia::location(Google::authorizeUrl(route('google.callback'), $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = (string) $request->session()->pull('google_state');
        if ($state === '' || ! hash_equals($state, $request->string('state')->toString()) || ! $request->filled('code')) {
            $this->toast($request->filled('error') ? 'Autorisation Google refusée.' : 'Retour Google invalide ou expiré. Recommence.', 'error');

            return to_route('connections.index');
        }
        $tokens = Google::exchange(['grant_type' => 'authorization_code', 'code' => $request->string('code')->toString(), 'redirect_uri' => route('google.callback')]);
        if (empty($tokens['refresh_token'])) {
            throw new ApiException('auth', 'Google n’a pas fourni d’accès durable. Retire l’accès de DomainPilot dans ton compte Google, puis reconnecte-le.');
        }
        // Le jeton d'identité arrive directement de Google en TLS : seule l'adresse affichée en est lue.
        $email = data_get(json_decode((string) base64_decode(strtr(explode('.', (string) ($tokens['id_token'] ?? ''))[1] ?? '', '-_', '+/')), true), 'email', 'Compte Google');
        unset($tokens['id_token']);
        $c = Connection::updateOrCreate(['workspace_id' => $this->workspace()->id, 'provider' => 'google', 'name' => $email], ['credentials' => $tokens, 'status' => 'unknown', 'last_error' => null]);
        Audit::log($this->workspace(), 'connection.saved', "Compte Google {$email} connecté");
        SyncConnection::dispatch($c->id);
        $this->toast('Compte Google connecté.');

        return to_route('connections.index');
    }

    public function refresh(Request $request, Domain $domain): RedirectResponse
    {
        $days = (int) $request->validate(['days' => ['required', Rule::in([7, 30, 90])]])['days'];
        FetchSearchStats::dispatch($domain->id, $days);
        $this->toast('Actualisation demandée.', 'info');

        return back();
    }

    public function sitemap(Request $request, Domain $domain): RedirectResponse
    {
        $url = $request->validate(['sitemap' => ['required', 'url:https', 'max:300']])['sitemap'];
        abort_unless($this->eligible($domain), 422, 'Un staging, une API ou une application privée n’est pas soumis à Google.');
        $host = (string) parse_url($url, PHP_URL_HOST);
        abort_unless($host === $domain->fqdn || str_ends_with($host, '.'.$domain->fqdn), 422, 'Le sitemap doit appartenir à ce domaine.');
        $state = $domain->service('search_console');
        abort_unless($state?->state === 'active', 422, 'Propriété non validée.');
        $c = Connection::where('workspace_id', $domain->workspace_id)->findOrFail(data_get($state->data, 'connection_id'));
        Connectors::google($c)->submitSitemap($domain->fqdn, $url);
        $domain->setService('search_console', 'active', null, ['sitemap' => $url]);
        Audit::log($domain, 'search.sitemap', 'Sitemap soumis', null, ['url' => $url]);
        $this->toast('Sitemap soumis à Google.');

        return back();
    }
}
