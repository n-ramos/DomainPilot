<?php

namespace App\Http\Requests;

use App\Domain\Fqdn;
use App\Http\Controllers\MailController;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Connectors\Registrar;
use App\Infrastructure\Net\AddressGuard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Choix de l'assistant, pour un nouveau domaine comme pour un domaine existant. */
class ConfigurationRequest extends FormRequest
{
    private const LABEL = '/^(@|\*|(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?)(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?)*)$/';

    protected function prepareForValidation(): void
    {
        $hosts = array_map(fn ($h) => is_array($h) ? ['name' => strtolower(trim((string) ($h['name'] ?? '')))] + $h : $h, (array) $this->input('hosts', []));
        $this->merge(['hosts' => array_values($hosts)]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ws = $this->user()->workspace()->id;
        $connection = fn (array $providers) => Rule::exists('connections', 'id')->where('workspace_id', $ws)->whereIn('provider', $providers);

        return [
            'fqdn' => [$this->route('domain') ? 'exclude' : 'required', 'string', 'max:253', fn (string $a, mixed $v, Closure $fail) => Fqdn::tryParse((string) $v) ?? $fail('Ce nom de domaine n’est pas valide.')],
            'mode' => ['required', Rule::in(['connect', 'buy'])],
            'registrar_id' => ['nullable', 'integer', $connection(Connectors::with(Registrar::class))],
            'registrar_label' => ['nullable', 'string', 'max:80'],
            'quote_id' => ['nullable', 'string', 'ulid'],
            'privacy' => ['boolean'],
            'profile' => ['required', 'string', 'max:40'],
            'environment' => ['required', Rule::in(['production', 'staging', 'development'])],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('workspace_id', $ws)],
            'project_name' => ['nullable', 'string', 'max:80'],
            'hosts' => ['array', 'max:30'],
            'hosts.*.name' => ['required', 'string', 'max:190', 'regex:'.self::LABEL, 'distinct'],
            'hosts.*.target' => ['required', Rule::in(['none', 'external', ...Connectors::with(Platform::class)])],
            'hosts.*.connection_id' => ['nullable', 'integer', $connection(Connectors::with(Platform::class))],
            'hosts.*.service_type' => ['nullable', Rule::in(['application', 'compose'])],
            'hosts.*.service_id' => ['nullable', 'string', 'max:100'],
            'hosts.*.compose_service' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'hosts.*.port' => ['nullable', 'integer', 'between:1,65535'],
            'hosts.*.path' => ['nullable', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_.~-]*$#'],
            'hosts.*.certificate' => ['nullable', Rule::in(['letsencrypt', 'none', 'custom'])],
            'hosts.*.address' => ['nullable', 'string', 'max:253', function (string $a, mixed $v, Closure $fail): void {
                if (filter_var($v, FILTER_VALIDATE_IP)) {
                    AddressGuard::isPublic($v) || $fail('Cette adresse IP n’est pas publique.');
                } elseif (! Fqdn::tryParse((string) $v)) {
                    $fail('Indique une adresse IP ou un nom de domaine valide.');
                }
            }],
            'hosts.*.redirect_to' => ['nullable', 'string', 'max:253'],
            'hosts.*.environment' => ['nullable', Rule::in(['production', 'staging', 'development'])],
            'services' => ['array'],
            'services.*' => ['boolean'],
            'mail' => ['array'],
            'mail.enabled' => ['boolean'],
            'mail.fqdn' => ['nullable', 'string', 'max:253', fn (string $a, mixed $v, Closure $fail) => Fqdn::tryParse((string) $v) ?? $fail('Domaine d’envoi invalide.')],
            'mail.from_address' => ['nullable', 'email', 'max:253'],
            'mail.from_name' => MailController::NAME,
            'mail.region' => ['nullable', Rule::in(['eu-west-1', 'us-east-1', 'sa-east-1', 'ap-northeast-1'])],
            'mail.return_path' => ['nullable', 'string', 'max:63', 'regex:/^[a-z0-9-]+$/'],
            'sitemap' => ['nullable', 'url:https', 'max:300'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['mail.from_name.not_regex' => MailController::NAME_ERROR['from_name.not_regex']];
    }

    /** @return array<string, mixed> valeurs vides retirées, nom normalisé */
    public function config(): array
    {
        $c = $this->validated();
        $c['services'] = array_intersect_key($c['services'] ?? [], array_flip(['cloudflare', 'https_strict', 'waf', 'dnssec', 'turnstile', 'search_console', 'monitoring', 'alerts', 'preview']));
        $c['hosts'] = array_map(fn ($h) => array_filter($h, fn ($v) => $v !== null && $v !== ''), $c['hosts'] ?? []);
        $c['mail'] = array_filter($c['mail'] ?? [], fn ($v) => $v !== null && $v !== '');

        return $c;
    }

    public function fqdn(): Fqdn
    {
        return Fqdn::parse((string) $this->validated('fqdn'));
    }
}
