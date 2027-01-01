<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Models\Domain;
use App\Models\Preview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class PreviewController extends Controller
{
    /** Image privée : même contrôle d'accès que le domaine, cache du navigateur seulement. */
    public function image(Request $request, Preview $preview, string $variant): Response
    {
        $this->visible($preview);
        $path = ['image' => $preview->file, 'thumb' => $preview->thumb, 'diff' => $preview->diff_file][$variant];
        abort_if($path === null || ! Storage::exists($path), 404);
        $response = response('', 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=86400', 'Content-Disposition' => 'inline']);
        $response->setEtag($preview->hash.$variant);
        if (! $response->isNotModified($request)) {
            $response->setContent((string) Storage::get($path));
        }

        return $response;
    }

    public function reference(Preview $preview): RedirectResponse
    {
        $domain = $this->visible($preview);
        $this->authorize('update', $domain);
        abort_unless($preview->status === 'success', 422);
        Preview::where('host_id', $preview->host_id)->where('format', $preview->format)->update(['reference' => false]);
        $preview->update(['reference' => true]);
        Audit::log($domain, 'preview.reference', 'Référence visuelle approuvée pour '.$preview->host->fqdn());
        $this->toast('Cette version sert maintenant de référence.');

        return back();
    }

    private function visible(Preview $preview): Domain
    {
        return Domain::query()->visibleTo($this->user())->findOrFail($preview->host->domain_id);
    }
}
