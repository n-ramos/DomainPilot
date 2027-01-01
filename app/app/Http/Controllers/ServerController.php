<?php

namespace App\Http\Controllers;

use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Models\Connection;
use App\Models\Host;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ServerController extends Controller
{
    public function index(): Response
    {
        $ws = $this->workspace();
        $servers = $ws->connections()->whereIn('provider', Connectors::with(Platform::class))->where('status', '!=', 'disconnected')->orderBy('name')->get();
        $linked = Host::with('domain:id,fqdn,unicode')->whereIn('connection_id', $servers->pluck('id'))->get()->groupBy('connection_id');

        return Inertia::render('servers/Index', ['servers' => $servers->map(function (Connection $c) use ($linked): array {
            $services = data_get($c->inventory, 'services', []);
            $seen = [];
            foreach ($services as $s) {
                foreach ($s['domains'] ?? [] as $d) {
                    $seen[strtolower($d['host']).($d['path'] ?? '/')][] = $s['name'];
                }
            }

            return [
                'id' => $c->id, 'name' => $c->name, 'platform' => Connectors::label($c->provider), 'url' => $c->base_url, 'status' => $c->status, 'error' => $c->last_error, 'synced_at' => $c->last_synced_at, 'version' => data_get($c->meta, 'version'), 'capabilities' => $c->capabilities,
                'nodes' => data_get($c->inventory, 'servers', []), 'services' => $services,
                'conflicts' => array_keys(array_filter($seen, fn ($x) => count($x) > 1)),
                'linked' => ($linked[$c->id] ?? collect())->map(fn (Host $h) => ['domain_id' => $h->domain_id, 'fqdn' => $h->fqdn(), 'service_id' => $h->service_id])->values(),
            ];
        })]);
    }

    /** Déploiements lus à la demande. */
    public function deployments(Request $request, Connection $connection): JsonResponse
    {
        abort_unless(in_array($connection->provider, Connectors::with(Platform::class), true), 404);
        $data = $request->validate(['type' => ['required', 'in:application,compose'], 'id' => ['required', 'string', 'max:100']]);
        $known = collect(data_get($connection->inventory, 'services', []))->contains(fn ($s) => $s['id'] === $data['id'] && $s['type'] === $data['type']);
        abort_unless($known, 404);
        $api = Connectors::platform($connection);

        $deployments = $api->deployments($data['type'], $data['id']);

        return response()->json([
            'tracked' => $deployments !== null,
            'deployments' => collect($deployments)->sortByDesc('createdAt')->take(8)->map(fn ($d) => ['id' => $d['deploymentId'], 'title' => $d['title'] ?? 'Déploiement', 'status' => $d['status'], 'at' => $d['createdAt']])->values(),
            'compose' => $data['type'] === 'compose' ? $api->composeServices($data['id']) : [],
        ]);
    }
}
