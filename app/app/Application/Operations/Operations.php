<?php

namespace App\Application\Operations;

use App\Application\Audit;
use App\Application\Planning\Plan;
use App\Models\Domain;
use App\Models\Operation;
use Illuminate\Support\Facades\DB;

final class Operations
{
    /** Enregistre un plan approuvé et le lance. */
    public function start(Domain $domain, string $type, string $title, Plan $plan, int $userId, bool $sync = false): Operation
    {
        $operation = DB::transaction(function () use ($domain, $type, $title, $plan, $userId): Operation {
            $operation = Operation::create([
                'workspace_id' => $domain->workspace_id, 'domain_id' => $domain->id, 'user_id' => $userId, 'type' => $type, 'title' => $title,
                'status' => 'queued', 'plan' => $plan->toArray(), 'plan_hash' => $plan->hash(), 'price' => $plan->price['amount'] ?? null, 'currency' => $plan->price['currency'] ?? null,
                'approved_by' => $userId, 'approved_at' => now(),
            ]);
            foreach ($plan->steps as $i => $s) {
                $operation->steps()->create(['position' => $i] + $s);
            }
            Audit::log($domain, 'operation.approved', $title, null, ['steps' => array_column($plan->steps, 'label'), 'price' => $plan->price], userId: $userId);

            return $operation;
        });

        $sync ? RunOperation::dispatchSync($operation->id) : RunOperation::dispatch($operation->id)->afterCommit();

        return $operation->refresh();
    }
}
