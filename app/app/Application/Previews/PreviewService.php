<?php

namespace App\Application\Previews;

use App\Application\Audit;
use App\Application\Notifications\Notifier;
use App\Infrastructure\Net\SafeHttp;
use App\Infrastructure\Previews\Renderer;
use App\Models\Host;
use App\Models\Preview;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class PreviewService
{
    public function __construct(private Renderer $renderer, private SafeHttp $http, private Notifier $notifier) {}

    public static function eligible(Host $host): bool
    {
        return $host->preview_enabled && $host->hasSite() && ! $host->redirect_to && $host->domain->archived_at === null;
    }

    public function capture(Host $host, string $format): Preview
    {
        $base = ['host_id' => $host->id, 'path' => $host->path, 'format' => $format, 'captured_at' => now()];
        // L'adresse vient toujours d'un hôte enregistré, jamais d'une saisie libre.
        $url = 'https://'.$host->fqdn().$host->path;
        try {
            $this->http->inspect($url);
            $shot = $this->renderer->capture($url, $format, $host->preview_masks ?? []);
            $previous = $this->reference($host, $format);
            $diff = $previous ? $this->compare($previous, $shot['image']) : null;
            $threshold = (float) config('domainpilot.previews.diff_threshold');
            if ($diff && $diff['percent'] > $threshold) {
                // Deuxième capture pour écarter un état transitoire avant d'alerter.
                $shot = $this->renderer->capture($url, $format, $host->preview_masks ?? []);
                $diff = $this->compare($previous, $shot['image']);
            }
            $this->assertRoom($host, strlen($shot['image']) + strlen($shot['thumb']));
        } catch (RuntimeException $e) {
            $failed = Preview::create($base + ['status' => 'failed', 'reason' => mb_substr($e->getMessage(), 0, 250)]);
            $host->previews()->where('format', $format)->where('status', 'failed')->where('id', '<', $failed->id)->delete();

            return $failed;
        }
        $dir = 'previews/'.$host->id;
        $id = (string) Str::ulid();
        $preview = Preview::create($base + [
            'status' => 'success', 'render_ms' => $shot['ms'], 'hash' => hash('sha256', $shot['image']), 'bytes' => strlen($shot['image']) + strlen($shot['thumb']) + strlen($diff['diff'] ?? ''),
            'file' => $this->write("{$dir}/{$id}.webp", $shot['image']), 'thumb' => $this->write("{$dir}/{$id}-thumb.webp", $shot['thumb']),
            'diff_percent' => $diff['percent'] ?? null, 'diff_file' => $diff ? $this->write("{$dir}/{$id}-diff.webp", $diff['diff']) : null,
        ]);
        $host->previews()->where('format', $format)->where('status', 'failed')->delete();
        $this->prune($host, $format);
        if ($diff && $diff['percent'] > $threshold) {
            $text = sprintf('%s : apparence modifiée de %s %% (%s). Ce n’est pas forcément une anomalie.', $host->label(), number_format($diff['percent'], 1, ',', ' '), $format === 'desktop' ? 'ordinateur' : 'mobile');
            Audit::log($host->domain, 'preview.changed', $text, level: 'warning');
            if ($host->domain->wants('alerts')) {
                $this->notifier->send($host->domain, 'visual', 'Changement visuel · '.$host->domain->unicode, $text, 'preview:'.$preview->id, "/domaines/{$host->domain_id}?onglet=apercu");
            }
        }

        return $preview;
    }

    private function reference(Host $host, string $format): ?Preview
    {
        $q = $host->previews()->where('format', $format)->where('path', $host->path)->where('status', 'success');

        return (clone $q)->where('reference', true)->latest('id')->first() ?? $q->latest('id')->first();
    }

    /** @return array{percent: float, diff: string}|null */
    private function compare(Preview $previous, string $image): ?array
    {
        $old = Storage::get((string) $previous->file);

        return $old ? $this->renderer->compare($old, $image) : null;
    }

    /** Écriture atomique : fichier temporaire puis renommage. */
    private function write(string $path, string $bytes): string
    {
        Storage::put($path.'.tmp', $bytes);
        Storage::move($path.'.tmp', $path);

        return $path;
    }

    private function assertRoom(Host $host, int $bytes): void
    {
        $domain = $host->domain;
        $used = (int) Preview::whereHas('host.domain', fn ($q) => $domain->project_id ? $q->where('project_id', $domain->project_id) : $q->whereKey($domain->id))->sum('bytes');
        if ($used + $bytes > config('domainpilot.previews.max_bytes_per_project')) {
            throw new RuntimeException('Limite de stockage des aperçus atteinte pour ce projet.');
        }
    }

    private function prune(Host $host, string $format): void
    {
        $all = $host->previews()->where('format', $format)->where('path', $host->path)->where('status', 'success')->latest('id')->get();
        $keep = $all->take((int) config('domainpilot.previews.keep'));
        // La référence approuvée compte dans les cinq : la plus ancienne non référencée sort.
        if (($ref = $all->firstWhere('reference', true)) && ! $keep->contains($ref)) {
            $keep = $keep->slice(0, -1)->push($ref);
        }
        $all->diff($keep)->each(fn (Preview $p) => $this->delete($p));
    }

    public function delete(Preview $p): void
    {
        Storage::delete(array_values(array_filter([$p->file, $p->thumb, $p->diff_file])));
        $p->delete();
    }
}
