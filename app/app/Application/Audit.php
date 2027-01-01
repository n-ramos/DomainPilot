<?php

namespace App\Application;

use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;

final class Audit
{
    private const SECRET = '/(secret|token|password|passwd|api[_-]?key|private[_-]?key|credential|_key$)/i';

    /** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    public static function log(Workspace|Domain $on, string $action, string $summary, ?array $before = null, ?array $after = null, string $level = 'info', ?int $userId = null): AuditLog
    {
        return AuditLog::create([
            'workspace_id' => $on instanceof Domain ? $on->workspace_id : $on->id,
            'domain_id' => $on instanceof Domain ? $on->id : null,
            'user_id' => $userId ?? Auth::id(),
            'action' => $action,
            'summary' => mb_substr($summary, 0, 250),
            'level' => $level,
            'before' => self::mask($before),
            'after' => self::mask($after),
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    /** @param array<array-key, mixed>|null $data @return array<array-key, mixed>|null */
    public static function mask(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        foreach ($data as $k => $v) {
            $data[$k] = match (true) {
                is_array($v) => self::mask($v),
                is_string($k) && preg_match(self::SECRET, $k) === 1 && $v !== null && $v !== '' => '••••••',
                is_string($v) => preg_replace('/\b(re_[A-Za-z0-9_]{8,}|whsec_[A-Za-z0-9+\/=]{8,}|0x4[A-Za-z0-9_-]{20,}|pat_[A-Za-z0-9_-]{8,}|ya29\.[A-Za-z0-9_.-]+)/', '••••••', $v),
                default => $v,
            };
        }

        return $data;
    }
}
