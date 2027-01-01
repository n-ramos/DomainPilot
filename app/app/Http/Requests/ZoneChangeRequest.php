<?php

namespace App\Http\Requests;

use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneValidator;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Entrées à créer, modifier (par id) ou supprimer. */
class ZoneChangeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'upsert' => ['array', 'max:500'],
            'upsert.*.replaces' => ['nullable', 'array'],
            'upsert.*.type' => ['required', Rule::in(Record::TYPES)],
            'upsert.*.name' => ['required', 'string', 'max:253'],
            'upsert.*.content' => ['required', 'string', 'max:4096'],
            'upsert.*.ttl' => ['nullable', 'integer', 'between:1,604800'],
            'upsert.*.priority' => ['nullable', 'integer', 'between:0,65535'],
            'upsert.*.proxied' => ['boolean'],
            'upsert.*.comment' => ['nullable', 'string', 'max:100'],
            'upsert.*.origin' => ['nullable', Rule::in(['manual', 'import', ...Connectors::with(Platform::class), 'resend', 'google', 'other'])],
            'delete' => ['array', 'max:500'],
            'delete.*' => ['array'],
        ];
    }

    /** @param list<Record> $current @return list<Record> */
    public function target(array $current, string $zone): array
    {
        $gone = [...array_column($this->input('upsert', []), 'replaces'), ...$this->input('delete', [])];
        try {
            $keys = array_map(fn ($r) => Record::make($r, $zone)->key(), array_filter($gone));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['upsert' => $e->getMessage()]);
        }
        foreach ($keys as $key) {
            $found = false;
            foreach ($current as $i => $r) {
                if ($r->key() === $key) {
                    unset($current[$i]);
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                throw ValidationException::withMessages(['upsert' => 'Cette entrée a changé ou disparu. La zone vient d’être relue.']);
            }
        }
        foreach ($this->input('upsert', []) as $i => $row) {
            $r = Record::make(['remote_id' => null] + array_diff_key($row, ['replaces' => 1]), $zone);
            if ($errors = ZoneValidator::recordErrors($r)) {
                throw ValidationException::withMessages(["upsert.{$i}.{$errors[0][0]}" => $errors[0][1]]);
            }
            $current[] = $r;
        }

        return array_values($current);
    }
}
