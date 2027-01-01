<?php

namespace App\Domain\Dns;

final class ZoneDiff
{
    /** @param list<Record> $records */
    public static function hash(array $records): string
    {
        $rows = array_map(fn (Record $r) => $r->key().'|'.$r->ttl.'|'.(int) $r->proxied.'|'.$r->comment, $records);
        sort($rows);

        return hash('sha256', implode("\n", $rows));
    }

    /**
     * Écart entre deux états. Les entrées de même type et nom sont rapprochées en modification.
     *
     * @param  list<Record>  $from
     * @param  list<Record>  $to
     * @return list<array{op: 'create'|'update'|'delete', before: array<string, mixed>|null, after: array<string, mixed>|null}>
     */
    public static function between(array $from, array $to): array
    {
        $same = fn (Record $a, Record $b) => $a->key() === $b->key() && $a->ttl === $b->ttl && $a->proxied === $b->proxied && $a->comment === $b->comment;
        $out = [];
        foreach ([$same, fn (Record $a, Record $b) => $a->key() === $b->key(), fn (Record $a, Record $b) => $a->type === $b->type && $a->name === $b->name] as $pass => $match) {
            foreach ($to as $j => $b) {
                foreach ($from as $i => $a) {
                    if ($match($a, $b)) {
                        if ($pass > 0) {
                            $out[] = ['op' => 'update', 'before' => $a->toArray(), 'after' => $b->with(['remote_id' => $a->remoteId])->toArray()];
                        }
                        unset($from[$i], $to[$j]);
                        break;
                    }
                }
            }
        }
        foreach ($from as $a) {
            $out[] = ['op' => 'delete', 'before' => $a->toArray(), 'after' => null];
        }
        foreach ($to as $b) {
            $out[] = ['op' => 'create', 'before' => null, 'after' => $b->with(['remote_id' => null])->toArray()];
        }

        return $out;
    }

    /**
     * @param  list<Record>  $records
     * @param  list<array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>  $changes
     * @return list<Record>
     */
    public static function apply(array $records, array $changes): array
    {
        foreach ($changes as $c) {
            if ($c['before'] !== null) {
                $before = Record::make($c['before']);
                foreach ($records as $i => $r) {
                    if ($before->remoteId !== null ? $r->remoteId === $before->remoteId : $r->key() === $before->key()) {
                        unset($records[$i]);
                        break;
                    }
                }
            }
            if ($c['after'] !== null) {
                $records[] = Record::make($c['after']);
            }
        }

        return array_values($records);
    }
}
