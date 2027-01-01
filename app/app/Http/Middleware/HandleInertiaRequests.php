<?php

namespace App\Http\Middleware;

use App\Application\Update;
use App\Models\Notification;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'demo' => (bool) config('domainpilot.demo'),
            'timezone' => config('domainpilot.timezone'),
            'auth' => ['user' => $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'owner' => $user->isOwner(), 'preferences' => $user->preferences ?? (object) []] : null],
            'workspace' => fn () => $user?->workspace()->name,
            'unread' => fn () => $user ? Notification::query()->visibleTo($user)->whereNull('read_at')->count() : 0,
            'update' => fn () => $user?->isOwner() ? Update::notice() : null,
            'source' => 'https://github.com/'.config('domainpilot.repository'),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
