<?php

namespace App\Console\Commands;

use App\Application\Audit;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Seule voie de création et de secours des comptes : aucune inscription publique, aucun email requis. */
class ManageUser extends Command
{
    protected $signature = 'domainpilot:user
        {action : owner (premier propriétaire), member (membre d’un projet), password (nouveau mot de passe) ou reset-mfa}
        {email : adresse de connexion}
        {--name= : nom affiché}
        {--project= : projet du membre}
        {--role=viewer : viewer ou editor}
        {--workspace=Espace personnel : nom de l’espace créé avec le propriétaire}
        {--password-stdin : lire le mot de passe sur l’entrée standard}';

    protected $description = 'Crée et dépanne les comptes DomainPilot';

    public function handle(): int
    {
        $email = Str::lower((string) $this->argument('email'));

        return match ($this->argument('action')) {
            'owner' => $this->owner($email),
            'member' => $this->member($email),
            'password' => $this->existing($email, function (User $u): void {
                $u->forceFill(['password' => $this->secretValue(), 'remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $u->id)->delete();
                Audit::log($u->workspace(), 'user.password', "Mot de passe de {$u->name} réinitialisé en ligne de commande", level: 'warning');
            }),
            'reset-mfa' => $this->existing($email, function (User $u): void {
                $u->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'remember_token' => Str::random(60)])->save();
                $u->passkeys()->delete();
                DB::table('sessions')->where('user_id', $u->id)->delete();
                Audit::log($u->workspace(), 'user.mfa_reset', "Second facteur de {$u->name} réinitialisé en ligne de commande", level: 'warning');
            }),
            default => $this->refuse('Action attendue : owner, member, password ou reset-mfa.'),
        };
    }

    private function owner(string $email): int
    {
        if (DB::table('workspace_user')->where('role', 'owner')->exists()) {
            return $this->refuse('Un propriétaire existe déjà.');
        }
        $user = $this->create($email);
        if (! $user) {
            return self::FAILURE;
        }
        $ws = Workspace::create(['name' => (string) $this->option('workspace')]);
        $ws->users()->attach($user, ['role' => 'owner']);
        Audit::log($ws, 'user.created', "Propriétaire {$user->name} créé");
        $this->info('Propriétaire créé. Connecte-toi, puis active un second facteur ou une passkey.');

        return self::SUCCESS;
    }

    private function member(string $email): int
    {
        $ws = Workspace::first();
        $project = $ws?->projects()->where('name', $this->option('project'))->first();
        if (! $project || ! in_array($this->option('role'), ['viewer', 'editor'], true)) {
            return $this->refuse('Indique un projet existant (--project) et un rôle viewer ou editor.');
        }
        $user = User::where('email', $email)->first() ?? $this->create($email);
        if (! $user) {
            return self::FAILURE;
        }
        $ws->users()->syncWithoutDetaching([$user->id => ['role' => 'member']]);
        $project->users()->syncWithoutDetaching([$user->id => ['role' => $this->option('role')]]);
        Audit::log($ws, 'user.member', "{$user->name} a accès au projet {$project->name} ({$this->option('role')})");
        $this->info('Accès accordé.');

        return self::SUCCESS;
    }

    private function create(string $email): ?User
    {
        $data = ['email' => $email, 'name' => $this->option('name') ?: Str::before($email, '@'), 'password' => $this->secretValue()];
        $v = Validator::make($data, ['email' => ['required', 'email', 'unique:users'], 'name' => ['required', 'max:255'], 'password' => ['required', Password::defaults()]]);
        if ($v->fails()) {
            $this->refuse(implode(' ', $v->errors()->all()));

            return null;
        }

        return User::create($data);
    }

    /** @param callable(User): void $do */
    private function existing(string $email, callable $do): int
    {
        $user = User::where('email', $email)->first();
        if (! $user) {
            return $this->refuse('Compte introuvable.');
        }
        $do($user);
        $this->info('Fait. Les sessions de ce compte sont fermées.');

        return self::SUCCESS;
    }

    private function secretValue(): string
    {
        return $this->option('password-stdin') ? trim((string) fgets(STDIN)) : (string) $this->secret('Mot de passe');
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
