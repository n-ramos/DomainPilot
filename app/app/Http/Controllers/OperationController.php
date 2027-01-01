<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Operations\Runner;
use App\Models\Operation;
use App\Models\OperationStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OperationController extends Controller
{
    public function show(Operation $operation): Response
    {
        return Inertia::render('operations/Show', [
            'operation' => $operation->only('id', 'title', 'type', 'status', 'price', 'currency', 'created_at', 'approved_at', 'finished_at'),
            'domain' => $operation->domain?->only('id', 'unicode'),
            'can' => ['own' => $this->user()->isOwner()],
            // Les entrées techniques d'une étape ne sortent pas : seulement ce qui aide à décider.
            'steps' => $operation->steps->map(fn (OperationStep $s) => $s->only('id', 'key', 'label', 'detail', 'status', 'message', 'attempts', 'next_attempt_at', 'started_at', 'finished_at', 'depends_on')
                + ['output' => array_intersect_key($s->output ?? [], array_flip(['confirmable', 'needs_import', 'diff', 'diff_hash', 'copy', 'ds', 'nameservers', 'lost']))]),
        ]);
    }

    public function resume(Operation $operation, Runner $runner, ?OperationStep $step = null): RedirectResponse
    {
        abort_if($step && $step->operation_id !== $operation->id, 404);
        abort_unless(in_array($operation->status, Operation::RESUMABLE, true), 409, 'Rien à reprendre.');
        Audit::log($operation->domain ?? $operation->workspace, 'operation.resumed', 'Reprise : '.($step->label ?? $operation->title));
        $runner->resume($operation, $step);
        $this->toast('Reprise lancée. Les étapes réussies ne sont pas rejouées.', 'info');

        return back();
    }

    /** Approuve un diff précis, ou confirme une action faite à la main. */
    public function approve(Request $request, Operation $operation, OperationStep $step, Runner $runner): RedirectResponse
    {
        abort_if($step->operation_id !== $operation->id, 404);
        abort_unless(in_array($operation->status, Operation::RESUMABLE, true), 409, 'Cette opération est arrêtée ou déjà en cours.');
        abort_unless($step->status === 'action_required', 409, 'Cette étape n’attend plus d’action.');
        $input = $step->input ?? [];
        if ($hash = data_get($step->output, 'diff_hash')) {
            $request->validate(['hash' => ['required', 'string', 'size:64']]);
            abort_unless(hash_equals($hash, $request->string('hash')->toString()), 409, 'Le diff a changé. Vérifie-le de nouveau.');
            $input['approved_hash'] = $hash;
        } elseif (data_get($step->output, 'confirmable')) {
            $input['confirmed'] = true;
        } else {
            abort(409, 'Cette étape ne se confirme pas.');
        }
        $step->update(['input' => ['approved_at' => now()->toIso8601String()] + $input]);
        Audit::log($operation->domain ?? $operation->workspace, 'operation.step_approved', 'Approuvé : '.$step->label, null, ['changes' => data_get($step->output, 'diff')]);
        $runner->resume($operation, $step);

        return back();
    }

    /** Arrête les étapes restantes, sans défaire celles qui ont réussi. */
    public function cancel(Operation $operation): RedirectResponse
    {
        abort_if(in_array($operation->status, ['running', 'succeeded', 'cancelled'], true), 409, 'Cette opération ne peut pas être arrêtée maintenant.');
        abort_if($operation->hasUncertainPurchase(), 409, 'Une commande est en cours de vérification chez le registrar.');
        $operation->update(['status' => 'cancelled', 'finished_at' => now()]);
        Audit::log($operation->domain ?? $operation->workspace, 'operation.cancelled', 'Arrêtée : '.$operation->title, level: 'warning');
        $this->toast('Opération arrêtée. Les étapes réussies restent en place.');

        return back();
    }
}
