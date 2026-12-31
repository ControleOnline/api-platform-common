<?php

namespace ControleOnline\Service\Monitor;

/**
 * Reads the status document from C3PO. Only the API knows the C3PO address: the screen always calls our
 * /monitor/status. Address from MONITOR_STATUS_URL, or the first HEALTHCHECK_MONITORS base + /monitor/status.
 * MONITOR_STATUS_TOKEN, when set, is sent as Bearer so C3PO can return private items to the API.
 */
class MonitorStatusSource
{
    private const TIMEOUT_SECONDS = 4;

    /** @var array<string, mixed>|null */
    private ?array $env;

    /** @param array<string, mixed>|null $env defaults to $_ENV + $_SERVER + getenv() */
    public function __construct(?array $env = null)
    {
        $this->env = $env;
    }

    /** @return array<string, mixed>|null null when C3PO is not configured, unreachable or answers garbage */
    public function fetch(): ?array
    {
        $url = $this->url();
        if (null === $url) {
            return null;
        }

        $headers = ['Accept: application/json'];
        $token = $this->read('MONITOR_STATUS_TOKEN');
        if (null !== $token) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $headers),
            'timeout' => self::TIMEOUT_SECONDS,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $context);
        $code = self::statusCode($http_response_header ?? []);
        if (!is_string($raw) || $code < 200 || $code >= 300) {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) && is_array($data['services'] ?? null) ? $data : null;
    }

    public function url(): ?string
    {
        $url = $this->read('MONITOR_STATUS_URL');
        if (null === $url) {
            $monitors = preg_split('/[\s,;]+/', (string) $this->read('HEALTHCHECK_MONITORS')) ?: [];
            $base = rtrim(trim((string) ($monitors[0] ?? '')), '/');
            $url = '' === $base ? null : $base . '/monitor/status';
        }
        if (null === $url || false === filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    private function read(string $key): ?string
    {
        $value = null !== $this->env
            ? ($this->env[$key] ?? null)
            : ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key));
        $value = is_string($value) ? trim($value) : '';

        return '' === $value ? null : $value;
    }

    /** @param list<string> $headers */
    private static function statusCode(array $headers): int
    {
        $code = 0;
        foreach ($headers as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
                $code = (int) $m[1]; // last status line wins (redirects)
            }
        }

        return $code;
    }
}
