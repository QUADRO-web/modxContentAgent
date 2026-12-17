<?php

namespace ContentAgent\OAuth;

use ContentAgent\Model\Client;
use ContentAgent\Model\Connection;
use ContentAgent\Support\Urls;
use MODX\Revolution\modX;

/**
 * Anwendungen, die sich verbinden möchten. Zwei Wege:
 *
 *   Client-ID ist eine URL    ContentAgent lädt dort Name und Rücksprungadressen (Claude macht das so)
 *   Registrierung             die Anwendung meldet sich vorher selbst an (RFC 7591)
 *
 * In beiden Fällen sind die Angaben unbestätigt. Verlässlich ist nur der Host der Rücksprungadresse,
 * deshalb gibt es dafür eine Freigabeliste.
 */
class Clients
{
    private const CACHE = 3600;
    private const MAX_PER_HOUR = 100;
    private const MAX_DOCUMENT = 65536;

    /** @var callable(string): string */
    private $fetch;

    public function __construct(private modX $modx, ?callable $fetch = null)
    {
        $this->fetch = $fetch ?? self::download(...);
    }

    public function find(string $clientId): Client
    {
        /** @var Client|null $client */
        $client = $clientId !== '' && strlen($clientId) <= 191 ? $this->modx->getObject(Client::class, ['client_id' => $clientId], false) : null;
        if (!preg_match('~^https://~i', $clientId)) {
            return $client ?? throw new OAuthException('invalid_client', 'Unknown client_id', 401);
        }
        if ($client && strtotime((string) $client->get('fetchedon')) > time() - self::CACHE) {
            return $client;
        }
        $url = parse_url($clientId);
        if (strlen($clientId) > 191 || !$url || isset($url['user']) || isset($url['fragment']) || trim($url['path'] ?? '', '/') === '' || preg_match('~/\.\.?(/|$)~', $url['path'])) {
            throw new OAuthException('invalid_client', 'client_id is not a valid metadata URL', 401);
        }
        $data = json_decode(($this->fetch)($clientId), true);
        if (!is_array($data) || ($data['client_id'] ?? null) !== $clientId) {
            throw new OAuthException('invalid_client', 'The client metadata document is invalid', 401);
        }
        [$name, $uris] = $this->validate($data);
        $client ??= $this->modx->newObject(Client::class);
        $client->fromArray(['client_id' => $clientId, 'name' => $name, 'redirect_uris' => $uris, 'fetchedon' => time()] + ($client->isNew() ? ['createdon' => time()] : []));
        $client->save();

        return $client;
    }

    /** Selbstregistrierung. Nur öffentliche Anwendungen ohne Geheimnis, abgesichert durch PKCE. */
    public function register(array $data): array
    {
        [$name, $uris] = $this->validate($data);
        $this->cleanUp();
        if ($this->modx->getCount(Client::class, ['createdon:>' => date('Y-m-d H:i:s', time() - 3600)]) >= self::MAX_PER_HOUR) {
            throw new OAuthException('temporarily_unavailable', 'Too many registrations, try again later', 429);
        }
        $client = $this->modx->newObject(Client::class);
        $client->fromArray(['client_id' => 'cac_' . bin2hex(random_bytes(16)), 'name' => $name, 'redirect_uris' => $uris, 'createdon' => time()]);
        if (!$client->save()) {
            throw new OAuthException('server_error', 'Registration failed', 500);
        }

        return [
            'client_id' => $client->get('client_id'),
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    /** Genauer Vergleich. Nur auf dem eigenen Rechner darf der Port abweichen (RFC 8252). */
    public function allowsRedirect(Client $client, string $uri): bool
    {
        foreach ((array) $client->get('redirect_uris') as $allowed) {
            if ($uri === $allowed) {
                return true;
            }
            $a = parse_url($allowed);
            $b = parse_url($uri);
            if ($a && $b && ($b['scheme'] ?? '') === 'http' && Urls::isLoopback($b['host'] ?? '') && !isset($b['user']) && !isset($b['fragment'])) {
                unset($a['port'], $b['port']);
                if ($a === $b) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string[]} Name und Rücksprungadressen */
    private function validate(array $data): array
    {
        $uris = $data['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 20) {
            throw new OAuthException('invalid_redirect_uri', 'redirect_uris is missing');
        }
        foreach ($uris as $uri) {
            $url = is_string($uri) && strlen($uri) <= 1000 && !preg_match('/[\s\x00-\x1f\\\\]/', $uri) ? parse_url($uri) : false;
            $host = strtolower($url['host'] ?? '');
            $scheme = strtolower($url['scheme'] ?? '');
            if (!$url || $host === '' || isset($url['user']) || isset($url['fragment']) || !($scheme === 'https' || ($scheme === 'http' && Urls::isLoopback($host)))) {
                throw new OAuthException('invalid_redirect_uri', 'redirect_uris must use https or a loopback address');
            }
        }
        $name = is_string($data['client_name'] ?? null) ? trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($data['client_name']))) : '';

        return [mb_substr($name, 0, 100) ?: 'Unbekannte Anwendung', array_values($uris)];
    }

    /** Darf eine Anwendung auf diesem Host Codes bekommen? Schützt vor fremden Links, die nach Claude aussehen. */
    public function hostAllowed(string $uri): bool
    {
        $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
        $allowed = array_map('trim', explode(',', strtolower((string) $this->modx->getOption('contentagent.redirect_hosts', null, 'claude.ai,claude.com', true))));

        return Urls::isLoopback($host) || in_array('*', $allowed, true) || in_array($host, $allowed, true);
    }

    /** Registrierungen ohne Verbindung nach 30 Tagen entfernen. */
    private function cleanUp(): void
    {
        $used = $this->modx->newQuery(Connection::class);
        $used->select('client_id');
        $used->prepare();
        $this->modx->removeCollection(Client::class, ['createdon:<' => date('Y-m-d H:i:s', time() - 30 * 86400), 'client_id NOT IN (' . $used->toSQL() . ')']);
    }

    /** Lädt ein Dokument aus dem Internet, nie aus dem internen Netz und ohne Weiterleitungen. */
    private static function download(string $url): string
    {
        $fail = static fn (string $why) => new OAuthException('invalid_client', 'Could not load the client metadata document: ' . $why, 401);
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (!function_exists('curl_init') || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443 || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            throw $fail('address not allowed');
        }
        $ips = gethostbynamel($host) ?: [];
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || str_starts_with($ip, '100.64.')) {
                throw $fail('address not allowed');
            }
        }
        if (!$ips) {
            throw $fail('host not found');
        }
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]], // genau die geprüfte Adresse verwenden
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'ContentAgent',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $part) use (&$body): int {
                $body .= $part;

                return strlen($body) > self::MAX_DOCUMENT ? 0 : strlen($part);
            },
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$ok || $status !== 200) {
            throw $fail('HTTP ' . $status);
        }

        return $body;
    }
}
