<?php

namespace App\Jobs;

use App\Application\Notifications\Mailer;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Un seul email pour toutes les notifications restées non lues d'une personne. */
final class SendUnreadMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /** @param list<int> $ids */
    public function __construct(public int $userId, public array $ids) {}

    /** Marquées et mises en file ensemble : une file injoignable annule tout. Sans expéditeur, elles attendent. @param list<int> $ids */
    public static function reserve(int $userId, array $ids): void
    {
        $user = User::find($userId);
        if (! $user?->workspace()->alertSender()) {
            return;
        }
        // Un type refusé est clos sans partir : le réactiver n'envoie pas l'arriéré.
        $wanted = Notification::whereKey($ids)->orderBy('id')->get()->filter(fn (Notification $n) => $user->wantsNotification($n->kind, 'mail'))->modelKeys();
        DB::transaction(function () use ($userId, $ids, $wanted): void {
            Notification::whereKey($ids)->update(['mailed_at' => now()]);
            if ($wanted) {
                self::dispatch($userId, $wanted)->afterCommit();
            }
        });
    }

    public function handle(Mailer $mailer): void
    {
        $user = User::find($this->userId);
        $sender = $user?->workspace()->alertSender();
        if (! $user || ! $sender) {
            return;
        }
        // Le contenu ne dépend que de la réservation : une reprise renvoie le même message sous la même clé.
        $rows = Notification::query()->visibleTo($user)->whereKey($this->ids)->orderBy('id')->get();
        if ($rows->isEmpty() || $rows->every(fn (Notification $n) => $n->read_at !== null)) {
            return;
        }
        $subject = $rows->count() === 1 ? $rows[0]->title : "{$rows->count()} notifications non lues · DomainPilot";
        $text = $rows->map(fn (Notification $n) => $n->title."\n".$n->body."\n".$n->created_at?->timezone(config('domainpilot.timezone'))->format('d/m/Y H:i')."\n".route('notifications.open', $n))->implode("\n\n");
        $mailer->send($sender, 'notification', $user->email, $subject, $text, 'unread:'.$user->id.':'.hash('sha256', implode(',', $this->ids)));
    }
}
