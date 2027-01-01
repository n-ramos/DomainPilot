<?php

namespace App\Infrastructure\Previews;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Client du service Chromium isolé. Il ne reçoit que l'adresse publique, le format et les masques. */
final class Renderer
{
    /** @param list<string> $masks @return array{image: string, thumb: string, ms: int} contenu binaire WebP */
    public function capture(string $url, string $format, array $masks): array
    {
        $r = $this->call('/capture', ['url' => $url, 'format' => $format, 'masks' => $masks]);

        return ['image' => (string) base64_decode($r['image']), 'thumb' => (string) base64_decode($r['thumb']), 'ms' => (int) $r['ms']];
    }

    /** @return array{percent: float, diff: string}|null null si les tailles diffèrent */
    public function compare(string $before, string $after): ?array
    {
        $r = $this->call('/compare', ['before' => base64_encode($before), 'after' => base64_encode($after)]);

        return isset($r['percent']) ? ['percent' => (float) $r['percent'], 'diff' => (string) base64_decode($r['diff'])] : null;
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function call(string $path, array $body): array
    {
        try {
            $r = Http::withToken((string) config('domainpilot.renderer.token'))->timeout(75)->connectTimeout(3)->post(rtrim((string) config('domainpilot.renderer.url'), '/').$path, $body);
        } catch (ConnectionException) {
            throw new RuntimeException('Service de capture injoignable.');
        }
        if ($r->failed()) {
            throw new RuntimeException((string) ($r->json('error') ?? 'Capture impossible.'));
        }

        return $r->json();
    }
}
