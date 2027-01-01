<?php

namespace App\Http\Controllers;

use App\Application\Notifications\Notifier;
use App\Models\Notification;
use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    /** Services push des navigateurs. Toute autre adresse est refusée : le serveur n'appelle rien d'autre. */
    private const HOSTS = '#^https://(web\.push\.apple\.com|fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9-]+\.notify\.windows\.com)/#';

    public function index(Request $request): Response
    {
        $user = $this->user();
        $page = Notification::query()->visibleTo($user)->when($request->query('filtre') === 'non-lues', fn ($q) => $q->whereNull('read_at'))->latest('created_at')->latest('id')->paginate(30)->withQueryString();

        return Inertia::render('notifications/Index', [
            'notifications' => ['data' => collect($page->items())->map(fn (Notification $n) => $n->row()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'mail' => $this->workspace()->alertSender() ? $user->email : null,
            'delay' => $this->workspace()->alertDelay(),
            'filter' => $request->query('filtre') === 'non-lues' ? 'non-lues' : '',
            'devices' => PushSubscription::where('user_id', $user->id)->latest()->get(['id', 'device', 'last_sent_at', 'last_error', 'created_at']),
        ]);
    }

    /** Contenu de la cloche, relu à l'ouverture et chaque minute. */
    public function recent(): JsonResponse
    {
        $q = Notification::query()->visibleTo($this->user());

        return response()->json(['unread' => (clone $q)->whereNull('read_at')->count(), 'items' => $q->latest('created_at')->latest('id')->limit(20)->get()->map(fn (Notification $n) => $n->row())]);
    }

    public function open(Notification $notification): RedirectResponse
    {
        abort_unless(Notification::query()->visibleTo($this->user())->whereKey($notification->id)->exists(), 404);
        $notification->update(['read_at' => $notification->read_at ?? now()]);

        return redirect($notification->url ?? route('notifications.index'));
    }

    public function readAll(): HttpResponse
    {
        Notification::where('user_id', $this->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function test(Notifier $notifier): HttpResponse
    {
        $notifier->to($this->user(), null, 'test', 'Test DomainPilot', 'Cet appareil reçoit bien tes alertes.', 'test:'.Str::uuid(), route('notifications.index', absolute: false));

        return response()->noContent();
    }

    public function key(): JsonResponse
    {
        return response()->json(['key' => $this->workspace()->pushKeys()['publicKey']]);
    }

    public function subscribe(Request $request): HttpResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000', 'regex:'.self::HOSTS], 'keys' => ['required', 'array'], 'keys.p256dh' => ['required', 'string', 'regex:/^[\w-]{80,100}={0,2}$/'], 'keys.auth' => ['required', 'string', 'regex:/^[\w-]{16,32}={0,2}$/']]);
        // Un appareil qui change de compte ne reçoit plus que les alertes du dernier connecté.
        PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $data['endpoint'])], ['user_id' => $this->user()->id, 'device' => self::device((string) $request->userAgent()), 'last_error' => null,
            'subscription' => ['endpoint' => $data['endpoint'], 'keys' => ['p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth']], 'contentEncoding' => 'aes128gcm']]);

        return response()->noContent();
    }

    /** Désactive l'appareil courant, reconnu par son adresse push. */
    public function unsubscribe(Request $request): HttpResponse
    {
        $endpoint = $request->validate(['endpoint' => ['required', 'string', 'max:1000']])['endpoint'];
        PushSubscription::where('user_id', $this->user()->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();

        return response()->noContent();
    }

    public function forget(PushSubscription $device): RedirectResponse
    {
        abort_if($device->user_id !== $this->user()->id, 404);
        $device->delete();
        $this->toast('Appareil retiré.');

        return back();
    }

    private static function device(string $ua): string
    {
        $on = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Windows') => 'Windows',
            default => 'Ordinateur',
        };
        $with = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            default => 'Safari',
        };

        return in_array($on, ['iPhone', 'iPad'], true) ? $on : "{$on}, {$with}";
    }
}
