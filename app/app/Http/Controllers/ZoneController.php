<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Dns\ZoneService;
use App\Application\Operations\Operations;
use App\Application\Planning\Plan;
use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Dns\ZoneValidator;
use App\Domain\Fr;
use App\Http\Requests\ZoneChangeRequest;
use App\Models\DnsRecord;
use App\Models\DnsVersion;
use App\Models\DnsZone;
use App\Models\Domain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class ZoneController extends Controller
{
    public function __construct(private ZoneService $zones) {}

    public function index(Request $request): Response
    {
        $q = Domain::query()->visibleTo($this->user())->whereNull('archived_at')->with(['zone.connection', 'zone.records'])->orderBy('fqdn');
        if ($s = trim($request->string('q')->toString())) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->whereLike('fqdn', $like)->orWhereLike('unicode', $like));
        }
        $page = $q->paginate(50)->withQueryString();

        return Inertia::render('zones/Index', ['zones' => ['data' => $page->getCollection()->map(fn (Domain $d) => [
            'id' => $d->id, 'unicode' => $d->unicode, 'provider' => $d->zone?->connection->name ?? 'DNS externe', 'status' => $d->zone->status ?? 'local', 'records' => $d->zone?->records->count() ?? 0,
            'synced_at' => $d->zone?->synced_at, 'issues' => $d->zone ? count(array_filter(ZoneValidator::check($d->zone->records->map(fn (DnsRecord $r) => Record::make($r->attributesToArray()))->values()->all()), fn ($i) => $i['level'] === 'error')) : 0,
        ]), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()], 'filters' => $request->only('q')]);
    }

    /** Calcule le diff depuis l'état distant relu à l'instant. */
    public function preview(ZoneChangeRequest $request, Domain $domain): JsonResponse
    {
        $zone = $this->zones->for($domain);
        $drift = $this->zones->sync($zone);

        return $this->diff($zone, $request->target($this->zones->local($zone), $domain->fqdn), $drift);
    }

    /** @param list<Record> $target */
    private function diff(DnsZone $zone, array $target, bool $drift): JsonResponse
    {
        $current = $this->zones->local($zone);
        [$changes, $target] = $this->zones->plan($zone, $current, $target);
        $issues = $this->zones->newIssues($current, $target);
        // Seulement ce que ce changement provoque : un écart déjà présent s'affiche sur la zone.
        $known = array_column($this->zones->routeIssues($zone->domain, $current), 'message');
        array_push($issues, ...array_values(array_filter($this->zones->routeIssues($zone->domain, $target), fn ($i) => ! in_array($i['message'], $known, true))));
        $mail = array_filter($changes, fn ($c) => ($c['before']['type'] ?? null) === 'MX');
        if ($mail) {
            $issues[] = ['level' => 'warning', 'code' => 'mx', 'message' => 'Cette modification touche ta réception d’emails (MX).', 'record' => '@'];
        }

        return response()->json(['changes' => $changes, 'target_hash' => ZoneDiff::hash($target), 'issues' => $issues, 'blocked' => in_array('error', array_column($issues, 'level'), true), 'drift' => $drift, 'remote' => $this->zones->isRemote($zone)]);
    }

    public function apply(Request $request, Domain $domain, Operations $operations): RedirectResponse
    {
        $data = $request->validate(['changes' => ['required', 'array', 'min:1', 'max:500'], 'changes.*.op' => ['required', 'in:create,update,delete'], 'changes.*.before' => ['nullable', 'array'], 'changes.*.after' => ['nullable', 'array'], 'target_hash' => ['required', 'string', 'size:64'], 'reason' => ['nullable', 'string', 'max:120']]);
        // Les entrées reviennent du navigateur : elles sont renormalisées et revalidées ici.
        $changes = array_map(function (array $c) use ($domain): array {
            $make = fn (?array $r) => $r === null ? null : $this->record($r, $domain)->toArray();
            if (($c['op'] !== 'create' && empty($c['before'])) || ($c['op'] !== 'delete' && empty($c['after']))) {
                throw ValidationException::withMessages(['changes' => 'Modification incomplète.']);
            }
            if ($c['op'] !== 'delete' && $errors = ZoneValidator::recordErrors($this->record($c['after'], $domain))) {
                throw ValidationException::withMessages(['changes' => $errors[0][1]]);
            }

            return ['op' => $c['op'], 'before' => $make($c['before'] ?? null), 'after' => $make($c['after'] ?? null)];
        }, $data['changes']);
        $reason = ($data['reason'] ?? null) ?: 'Modification manuelle';
        $plan = (new Plan)->step('dns', 'dns_change', $reason, Fr::count(count($changes), 'modification'), ['changes' => $changes, 'target_hash' => $data['target_hash'], 'reason' => $reason]);
        $operation = $operations->start($domain, 'dns', 'Zone DNS : '.$reason, $plan, $this->user()->id, sync: true);
        $step = $operation->steps->first();
        if ($operation->status === 'succeeded') {
            $this->toast($step->message);

            return back();
        }
        if (in_array($operation->status, ['waiting', 'queued', 'running'], true)) {
            return to_route('operations.show', $operation);
        }
        $operation->update(['status' => 'cancelled', 'finished_at' => now()]);
        throw ValidationException::withMessages(['changes' => (string) $step->message]);
    }

    /** @param array<string, mixed> $r */
    private function record(array $r, Domain $domain): Record
    {
        try {
            return Record::make($r, $domain->fqdn);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['changes' => $e->getMessage()]);
        }
    }

    public function sync(Domain $domain): RedirectResponse
    {
        $zone = $this->zones->for($domain);
        if (! $this->zones->isRemote($zone)) {
            $this->toast('Zone tenue localement : aucun fournisseur à relire.', 'info');

            return back();
        }
        $drift = $this->zones->sync($zone);
        $this->toast($drift ? 'La zone avait été modifiée ailleurs. La version précédente est dans l’historique.' : 'Zone à jour.', $drift ? 'warning' : 'success');

        return back();
    }

    /** Lit un export BIND ou JSON et renvoie les entrées, sans rien écrire. */
    public function parse(Request $request, Domain $domain): JsonResponse
    {
        $request->validate(['content' => ['required', 'string', 'max:500000']]);

        [$records, $skipped] = $this->read($request->string('content')->toString(), $domain);

        return response()->json(['records' => array_map(fn (Record $r) => $r->toArray(), $records), 'skipped' => $skipped]);
    }

    /** @return array{0: list<Record>, 1: list<string>} entrées, puis lignes non reprises (hors SOA) */
    private function read(string $text, Domain $domain): array
    {
        try {
            $json = json_decode($text, true);
            $parsed = is_array($json)
                ? ['skipped' => [], 'records' => array_map(fn ($r) => is_array($r) && isset($r['type'], $r['content']) && is_scalar($r['content']) ? Record::make(['origin' => 'import', 'remote_id' => null] + $r, $domain->fqdn) : throw new InvalidArgumentException('JSON non reconnu : une liste d’entrées avec type, name et content est attendue.'), array_values((array) ($json['records'] ?? $json)))]
                : BindFile::import($text, $domain->fqdn);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['content' => $e->getMessage()]);
        }
        $records = array_values(array_filter($parsed['records'], fn (Record $r) => in_array($r->type, Record::TYPES, true)));
        if ($records === [] || count($records) > 2000) {
            throw ValidationException::withMessages(['content' => $records === [] ? 'Aucune entrée DNS reconnue.' : 'Trop d’entrées.']);
        }

        return [$records, array_values(array_filter($parsed['skipped'], fn ($l) => ! preg_match('/\sSOA\s/i', $l)))];
    }

    /** L'utilisateur atteste que l'export est complet : seule condition qui débloque la délégation. */
    public function inventory(Request $request, Domain $domain): RedirectResponse
    {
        $request->validate(['content' => ['required', 'string', 'max:500000'], 'complete' => ['accepted']]);
        [$records] = $this->read($request->string('content')->toString(), $domain);
        $this->zones->snapshot($this->zones->for($domain), 'Inventaire importé et confirmé', $records, $this->user()->id);
        Audit::log($domain, 'dns.inventory', count($records).' entrées importées et déclarées complètes');
        $this->toast('Inventaire enregistré. Reprends l’opération pour continuer.');

        return back();
    }

    public function export(Domain $domain, string $format): \Illuminate\Http\Response
    {
        $records = $this->zones->local($this->zones->for($domain));
        $body = $format === 'json'
            ? json_encode(['zone' => $domain->fqdn, 'records' => array_map(fn (Record $r) => array_diff_key($r->toArray(), ['remote_id' => 1]), $records)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : BindFile::export($records, $domain->fqdn);

        return response((string) $body, 200, ['Content-Type' => $format === 'json' ? 'application/json' : 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="'.$domain->fqdn.($format === 'json' ? '.json' : '.zone').'"']);
    }

    public function version(Domain $domain, DnsVersion $version): JsonResponse
    {
        $zone = $this->zones->for($domain);
        abort_if($version->zone_id !== $zone->id, 404);
        $drift = $this->zones->sync($zone);
        $current = $this->zones->local($zone);
        // Les NS de la racine appartiennent au fournisseur actif : une restauration ne les touche pas.
        $apexNs = fn (Record $r) => $r->type === 'NS' && $r->name === '@';
        $target = [...array_filter(array_map(fn ($r) => Record::make(['remote_id' => null] + $r), $version->records), fn ($r) => ! $apexNs($r)), ...array_filter($current, $apexNs)];

        return $this->diff($zone, array_values($target), $drift);
    }
}
