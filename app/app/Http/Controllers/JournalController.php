<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Operation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class JournalController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $this->user();
        $ids = Domain::query()->visibleTo($user)->pluck('unicode', 'id');
        $q = AuditLog::with(['user:id,name', 'domain:id,unicode'])->where('workspace_id', $this->workspace()->id)->latest('id');
        if (! $user->isOwner()) {
            $q->whereIn('domain_id', $ids->keys());
        }
        if ($s = trim($request->string('q')->toString())) {
            $q->whereLike('summary', '%'.addcslashes($s, '%_\\').'%');
        }
        if (in_array($level = $request->string('niveau')->toString(), ['info', 'warning', 'error'], true)) {
            $q->where('level', $level);
        }
        if ($request->filled('domaine')) {
            $q->where('domain_id', $request->integer('domaine'));
        }
        $page = $q->paginate(40)->withQueryString();

        return Inertia::render('journal/Index', [
            'entries' => ['data' => collect($page->items())->map(fn (AuditLog $l) => ['id' => $l->id, 'action' => $l->action, 'summary' => $l->summary, 'level' => $l->level, 'at' => $l->created_at, 'user' => $l->user?->name, 'domain' => $l->domain?->only('id', 'unicode'), 'before' => $l->before, 'after' => $l->after]), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'operations' => Operation::with('domain:id,unicode')->where('workspace_id', $this->workspace()->id)->whereIn('domain_id', $ids->keys())->whereNotIn('status', ['succeeded', 'cancelled'])->latest()->limit(10)->get()->map(fn (Operation $o) => $o->only('id', 'title', 'status', 'created_at')),
            'filters' => $request->only('q', 'niveau', 'domaine'),
            'domains' => $ids->map(fn ($name, $id) => ['id' => $id, 'unicode' => $name])->values(),
        ]);
    }
}
