<?php

namespace RobertBoes\Patchbay;

use Illuminate\Contracts\Config\Repository as Config;
use Laravel\Reverb\Application;

class ApplicationFactory
{
    public function __construct(protected Config $config)
    {
        //
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function make(array $attributes): Application
    {
        return new Application(
            ...$this->maxChannels(),
            id: (string) $attributes['id'],
            key: (string) $attributes['key'],
            secret: (string) $attributes['secret'],
            pingInterval: (int) $this->setting($attributes, 'ping_interval'),
            activityTimeout: (int) $this->setting($attributes, 'activity_timeout'),
            allowedOrigins: $this->allowedOrigins($attributes),
            maxMessageSize: (int) $this->setting($attributes, 'max_message_size'),
            maxConnections: $this->nullableInt($this->setting($attributes, 'max_connections')),
            acceptClientEventsFrom: (string) $this->setting($attributes, 'accept_client_events_from'),
            rateLimiting: $this->rateLimiting($attributes),
            options: $this->options($attributes),
        );
    }

    /**
     * Reverb 1.14 added this argument, and 1.13 refuses a name it does not
     * know. A config published before it existed has no default for it, which
     * leaves Reverb's own; cast from empty it would let no one subscribe.
     *
     * @return array{maxChannelsPerConnection?: int}
     */
    protected function maxChannels(): array
    {
        $limit = $this->config->get('patchbay.defaults.max_channels_per_connection');

        return filled($limit) && method_exists(Application::class, 'maxChannelsPerConnection')
            ? ['maxChannelsPerConnection' => (int) $limit]
            : [];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function setting(array $attributes, string $key): mixed
    {
        // Empty falls back as well as null: a form field left blank saves [],
        // which as allowed_origins would reach Reverb as an allowlist that
        // admits no one.
        return filled($attributes[$key] ?? null)
            ? $attributes[$key]
            : $this->config->get("patchbay.defaults.{$key}");
    }

    /**
     * Reverb matches each entry against the host of the connection's Origin
     * header alone. "https://example.com" or "example.com:3000" would never
     * equal "example.com", so an origin is reduced to its host rather than
     * silently refusing every client.
     *
     * An application that restricts its origins also admits the panel's own,
     * or the debug console could not connect to it; nobody should have to
     * list the dashboard they are already using.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<int, string>
     */
    protected function allowedOrigins(array $attributes): array
    {
        // Reverb takes an empty entry as a match for a client that sends no
        // origin at all, so one that names no host is dropped.
        $origins = array_values(array_filter(array_map(
            fn(string $origin) => $this->host($origin),
            (array) $this->setting($attributes, 'allowed_origins'),
        ), filled(...)));

        $panel = $this->panelOrigin();

        if (in_array('*', $origins, strict: true) || $panel === null || in_array($panel, $origins, strict: true)) {
            return $origins;
        }

        return [...$origins, $panel];
    }

    protected function panelOrigin(): ?string
    {
        $origin = $this->config->get('patchbay.panel_origin') ?: $this->config->get('app.url');

        return $this->host((string) $origin) ?: null;
    }

    protected function host(string $origin): string
    {
        // Browsers send the host in lower case, and Reverb compares exactly.
        $origin = strtolower(trim($origin));

        if (str_contains($origin, '://')) {
            return (string) parse_url($origin, PHP_URL_HOST);
        }

        $host = (string) parse_url("//{$origin}", PHP_URL_HOST);

        // "*:3000" asks for one port, which Reverb cannot check. Refusing it
        // is safer than admitting everyone.
        return $host === '*' && $origin !== '*' ? '' : $host;
    }

    protected function nullableInt(mixed $value): ?int
    {
        // A blank line in .env is no limit, where zero would refuse everyone.
        return filled($value) ? (int) $value : null;
    }

    /**
     * Cast rather than passed through: env() and the form both hand over
     * strings, and Reverb gives decay_seconds to Carbon as it is, which throws
     * on "60" and fails every message the connection sends.
     *
     * Public so the panel describes a limit exactly as Reverb will receive it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{enabled: bool, max_attempts: int, decay_seconds: int, terminate_on_limit: bool}|null
     */
    public function rateLimiting(array $attributes): ?array
    {
        $limits = $this->setting($attributes, 'rate_limiting');

        if (! is_array($limits) || ! filter_var($limits['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return [
            'enabled' => true,
            'max_attempts' => (int) ($limits['max_attempts'] ?? 60),
            'decay_seconds' => (int) ($limits['decay_seconds'] ?? 60),
            'terminate_on_limit' => filter_var($limits['terminate_on_limit'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function options(array $attributes): array
    {
        return array_merge(
            (array) $this->config->get('patchbay.options', []),
            (array) ($attributes['options'] ?? []),
        );
    }
}
