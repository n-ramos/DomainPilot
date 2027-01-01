<?php

namespace App\Http\Controllers;

use App\Application\Monitoring\Checker;
use App\Models\Host;
use App\Models\Probe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sonde externe (par exemple un Raspberry Pi) : elle lit ses cibles et renvoie ses mesures. Aucun autre droit. */
class ProbeController extends Controller
{
    public function targets(Request $request): JsonResponse
    {
        $hosts = $this->hosts($this->probe($request))->with('domain')->get();

        return response()->json(['targets' => $hosts->map(fn (Host $h) => ['id' => $h->id, 'url' => 'https://'.$h->fqdn().($h->health_path ?: $h->path), 'interval_minutes' => $h->monitor_interval])]);
    }

    public function checks(Request $request, Checker $checker): JsonResponse
    {
        $probe = $this->probe($request);
        $data = $request->validate(['checks' => ['required', 'array', 'max:200'], 'checks.*.id' => ['required', 'integer'], 'checks.*.status' => ['required', 'in:up,down,unknown'], 'checks.*.http_status' => ['nullable', 'integer', 'between:100,599'], 'checks.*.latency_ms' => ['nullable', 'integer', 'between:0,120000'], 'checks.*.error' => ['nullable', 'string', 'max:200']]);
        $hosts = $this->hosts($probe)->with('domain')->whereIn('id', array_column($data['checks'], 'id'))->get()->keyBy('id');
        $accepted = 0;
        foreach ($data['checks'] as $c) {
            if ($host = $hosts->get($c['id'])) {
                $checker->record($host, array_diff_key($c, ['id' => 1]), 'sonde:'.mb_substr($probe->name, 0, 30));
                $accepted++;
            }
        }

        return response()->json(['accepted' => $accepted]);
    }

    private function probe(Request $request): Probe
    {
        $probe = Probe::where('token_hash', hash('sha256', (string) $request->bearerToken()))->first() ?? abort(401, 'Jeton refusé.');
        $probe->update(['last_seen_at' => now()]);

        return $probe;
    }

    /** @return Builder<Host> */
    private function hosts(Probe $probe): Builder
    {
        return Host::query()->where('monitor_enabled', true)->where('target', '!=', 'none')->whereHas('domain', fn ($q) => $q->where('workspace_id', $probe->workspace_id)->whereNull('archived_at'));
    }
}
