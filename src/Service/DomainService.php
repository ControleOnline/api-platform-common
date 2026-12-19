<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\PeopleDomain;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use InvalidArgumentException;
use Doctrine\ORM\EntityManagerInterface;


class DomainService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private RequestStack $requestStack,
    ) {}

    private ?PeopleDomain $peopleDomain = null;
    private ?string $peopleDomainKey = null;

    /**
     * @return string
     */
    public function getDomain()
    {
        $request = $this->requestStack->getCurrentRequest();
        $domainSource = $request
            ? $this->resolveMcpPathDomain($request)
                ?? $this->resolveRequestDomain($request)
                ?? $this->getMainDomain()
            : $this->getMainDomain();

        $domain = $this->normalizeDomainCandidate($domainSource);

        if ($domain === null)
            throw new InvalidArgumentException('Please define header or path param "app-domain"', 301);
        return $domain;
    }

    public function getMainDomain()
    {
        $request = $this->requestStack->getCurrentRequest();
        $requestHost = $request?->server->get('HTTP_HOST') ?: $request?->getHost();
        if (is_string($requestHost) && trim($requestHost) !== '') {
            return $requestHost;
        }

        $configuredDomain = $this->resolveConfiguredDomain();
        if ($configuredDomain !== null) {
            return $configuredDomain;
        }

        return '';
    }

    private function resolveRequestDomain(Request $request): ?string
    {
        $candidateValues = [
            $request->headers->get('app-domain'),
            $request->attributes->get('App-domain'),
            $request->attributes->get('app-domain'),
            $this->resolvePathDomain($request),
            $request->headers->get('origin'),
            $request->headers->get('referer'),
            $this->getMainDomain(),
        ];

        foreach ($candidateValues as $candidate) {
            $domain = $this->normalizeDomainCandidate($candidate);

            if ($domain !== null) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * MCP clients select the tenant through the URL: `/mcp/{appDomain}` uses that
     * domain and `/mcp` (or `/mcp/`) uses the main domain. On these paths the URL
     * is authoritative, so `app-domain`, Origin and Referer are intentionally ignored.
     * A segment that is not a hostname (e.g. the static `/mcp/chat` route) is not a
     * tenant selector and falls back to the regular request resolution.
     */
    private function resolveMcpPathDomain(Request $request): ?string
    {
        if (preg_match('#^/mcp(?:/([^/]+))?/?$#', $request->getPathInfo(), $matches) !== 1) {
            return null;
        }

        if (!isset($matches[1]) || $matches[1] === '') {
            return $this->getMainDomain();
        }

        $domain = $this->normalizeDomainCandidate(urldecode($matches[1]));

        return $domain !== null && $this->looksLikeHostname($domain) ? $domain : null;
    }

    private function looksLikeHostname(string $domain): bool
    {
        return str_contains($domain, '.')
            || str_contains($domain, ':')
            || strtolower($domain) === 'localhost';
    }

    private function resolvePathDomain(Request $request): ?string
    {
        if (preg_match('#^/([^/]+)/files/\d+/download$#', $request->getPathInfo(), $matches) === 1) {
            return urldecode((string) $matches[1]);
        }

        return null;
    }

    private function normalizeDomainCandidate(mixed $candidate): ?string
    {
        if (!is_string($candidate)) {
            return null;
        }

        $candidate = trim($candidate);
        if ($candidate === '') {
            return null;
        }

        if (in_array(strtolower($candidate), ['undefined', 'null', 'false'], true)) {
            return null;
        }

        $parsedHost = $this->extractHostFromUrl($candidate);
        if ($parsedHost !== null) {
            return $parsedHost;
        }

        $candidate = preg_replace('/[\\/?#].*$/', '', $candidate);
        $candidate = preg_replace(
            "/[^a-zA-Z0-9.:_-]/",
            '',
            $candidate,
        );

        if (in_array(strtolower($candidate), ['undefined', 'null', 'false'], true)) {
            return null;
        }

        return $candidate !== '' ? $candidate : null;
    }

    private function resolveConfiguredDomain(): ?string
    {
        $candidates = [
            $_ENV['APP_DOMAIN'] ?? null,
            $_SERVER['APP_DOMAIN'] ?? null,
            $_ENV['ADMIN_APP_DOMAIN'] ?? null,
            $_SERVER['ADMIN_APP_DOMAIN'] ?? null,
            $_ENV['PUBLIC_APP_DOMAIN'] ?? null,
            $_SERVER['PUBLIC_APP_DOMAIN'] ?? null,
            getenv('APP_DOMAIN') ?: null,
            getenv('ADMIN_APP_DOMAIN') ?: null,
            getenv('PUBLIC_APP_DOMAIN') ?: null,
            $_SERVER['HTTP_HOST'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $domain = $this->normalizeDomainCandidate($candidate);
            if ($domain !== null) {
                return $domain;
            }
        }

        return null;
    }

    private function extractHostFromUrl(string $candidate): ?string
    {
        if (!preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $candidate) && !str_starts_with($candidate, '//')) {
            return null;
        }

        $host = parse_url($candidate, PHP_URL_HOST);

        if (!is_string($host) || trim($host) === '') {
            return null;
        }

        $port = parse_url($candidate, PHP_URL_PORT);

        if (is_int($port)) {
            return sprintf('%s:%d', $host, $port);
        }

        return $host;
    }

    public function getPeopleDomain(): PeopleDomain
    {
        $domain = $this->getDomain();

        if ($this->peopleDomainKey === $domain && $this->peopleDomain) {
            return $this->peopleDomain;
        }

        $peopleDomain = $this->manager->getRepository(PeopleDomain::class)->findOneBy(['domain' => $domain]);

        if (!$peopleDomain) {
            $domain = $this->getMainDomain();
            $peopleDomain = $this->manager->getRepository(PeopleDomain::class)->findOneBy(['domain' => $domain]);
        }

        if ($peopleDomain === null)
            throw new \Exception(
                sprintf('Main company "%s" not found', $domain)
            );

        $this->peopleDomainKey = $domain;
        $this->peopleDomain = $peopleDomain;

        return $peopleDomain;
    }
}
