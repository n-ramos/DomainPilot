<?php

namespace App\Domain\Dns;

use InvalidArgumentException;

/** Import et export au format de zone BIND (sous-ensemble : types pris en charge, $ORIGIN, $TTL, parenthèses). */
final class BindFile
{
    /** @param list<Record> $records */
    public static function export(array $records, string $zone): string
    {
        $lines = ['$ORIGIN '.$zone.'.', '$TTL 3600'];
        foreach ($records as $r) {
            $value = match ($r->type) {
                'CNAME', 'NS' => $r->content.'.',
                'MX' => $r->priority.' '.$r->content.'.',
                'SRV' => $r->priority.' '.$r->content.'.',
                'TXT' => self::quote($r->content),
                default => $r->content,
            };
            $lines[] = implode("\t", [$r->name, $r->ttl === 1 ? 3600 : $r->ttl, 'IN', $r->type, $value]).($r->comment ? ' ; '.str_replace(["\n", "\r"], ' ', $r->comment) : '');
        }

        return implode("\n", $lines)."\n";
    }

    /** @return array{records: list<Record>, skipped: list<string>} */
    public static function import(string $text, string $zone): array
    {
        if (strlen($text) > 1_000_000) {
            throw new InvalidArgumentException('Fichier de zone trop volumineux.');
        }
        $origin = $zone;
        $ttl = 3600;
        $last = '@';
        $records = $skipped = [];
        foreach (self::logicalLines($text) as $line) {
            if (preg_match('/^\$ORIGIN\s+(\S+)/i', $line, $m)) {
                $origin = rtrim(strtolower($m[1]), '.');

                continue;
            }
            if (preg_match('/^\$TTL\s+(\S+)/i', $line, $m)) {
                $ttl = self::seconds($m[1]);

                continue;
            }
            if (! preg_match('/^(\S*)\s+(?:(\d+[smhdw]?)\s+)?(?:IN\s+)?(?:(\d+[smhdw]?)\s+)?([A-Z]+)\s+(.+)$/i', $line, $m)) {
                $skipped[] = trim($line);

                continue;
            }
            [, $name, $t1, $t2, $type, $value] = $m;
            $last = $name === '' ? $last : $name;
            $type = strtoupper($type);
            $full = fn (string $n) => $n === '@' ? $origin : (str_ends_with($n, '.') ? rtrim($n, '.') : $n.'.'.$origin);
            if (! in_array($type, Record::TYPES, true)) {
                $skipped[] = trim($line);

                continue;
            }
            $priority = null;
            $value = trim($value);
            if (in_array($type, ['MX', 'SRV'], true)) {
                [$priority, $value] = array_pad(preg_split('/\s+/', $value, 2) ?: [], 2, '');
            }
            $value = match ($type) {
                'TXT' => self::unquote($value),
                'CNAME', 'NS', 'MX' => $full($value),
                'SRV' => (string) preg_replace_callback('/\S+$/', fn ($x) => $full($x[0]), $value),
                default => $value,
            };
            $records[] = Record::make(['type' => $type, 'name' => $full($last), 'content' => $value, 'ttl' => self::seconds($t1 ?: $t2 ?: (string) $ttl), 'priority' => $priority, 'origin' => 'import'], $zone);
        }

        return ['records' => $records, 'skipped' => $skipped];
    }

    /** @return list<string> */
    private static function logicalLines(string $text): array
    {
        $out = [];
        $buffer = '';
        $depth = 0;
        $quoted = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $raw) {
            for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
                $c = $raw[$i];
                if ($c === '\\' && $quoted) {
                    $buffer .= $c.($raw[++$i] ?? '');

                    continue;
                }
                if ($c === '"') {
                    $quoted = ! $quoted;
                }
                if (! $quoted) {
                    if ($c === ';') {
                        break;
                    }
                    if ($c === '(' || $c === ')') {
                        $depth += $c === '(' ? 1 : -1;
                        $buffer .= ' ';

                        continue;
                    }
                }
                $buffer .= $c;
            }
            if ($depth > 0) {
                $buffer .= ' ';

                continue;
            }
            if (trim($buffer) !== '') {
                $out[] = rtrim($buffer);
            }
            $buffer = '';
            $quoted = false;
        }

        return $out;
    }

    private static function seconds(string $v): int
    {
        $unit = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][strtolower(substr($v, -1))] ?? 1;

        return (int) $v * $unit;
    }

    public static function quote(string $v): string
    {
        return implode(' ', array_map(fn ($p) => '"'.addcslashes($p, '"\\').'"', str_split($v, 255)));
    }

    /** Un TXT long arrive en plusieurs chaînes entre guillemets : elles se concatènent. */
    public static function unquote(string $v): string
    {
        if (! str_starts_with(trim($v), '"')) {
            return $v;
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $v, $m);

        return stripslashes(implode('', $m[1]));
    }
}
