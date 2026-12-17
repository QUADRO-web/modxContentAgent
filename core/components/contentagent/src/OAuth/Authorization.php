<?php

namespace ContentAgent\OAuth;

use ContentAgent\Model\Client;
use ContentAgent\Model\Code;
use ContentAgent\Model\Connection;
use ContentAgent\Security\Tokens;
use ContentAgent\Support\Lock;
use ContentAgent\Support\Urls;
use MODX\Revolution\modX;

/**
 * Anmeldung nach OAuth 2.1 mit PKCE. Die Zustimmung holt die Manager-Seite „authorize“ ein, damit
 * der normale MODX-Login gilt.
 */
class Authorization
{
    private const CODE_LIFE = 60;

    private Clients $clients;

    public function __construct(private modX $modx, ?Clients $clients = null)
    {
        $this->clients = $clients ?? new Clients($modx);
    }

    /**
     * Prüft Anwendung und Rücksprungadresse. Schlägt das fehl, darf nicht dorthin umgeleitet werden.
     */
    public function client(array $query): Client
    {
        $client = $this->clients->find(self::text($query, 'client_id'));
        $redirect = self::text($query, 'redirect_uri');
        if (!$this->clients->allowsRedirect($client, $redirect)) {
            throw new OAuthException('invalid_request', 'redirect_uri is not registered for this client');
        }
        if (!$this->clients->hostAllowed($redirect)) {
            throw new OAuthException('host_not_allowed', (string) parse_url($redirect, PHP_URL_HOST));
        }

        return $client;
    }

    /** Prüft den Rest der Anfrage. Fehler gehen an die Anwendung zurück. */
    public function validate(array $query): void
    {
        if (self::text($query, 'response_type') !== 'code') {
            throw new OAuthException('unsupported_response_type', 'Only response_type=code is supported');
        }
        if (self::text($query, 'code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/', self::text($query, 'code_challenge'))) {
            throw new OAuthException('invalid_request', 'PKCE with S256 is required');
        }
        $this->checkResource($query);
    }

    /** Der Benutzer hat zugestimmt. @return string Adresse, zu der der Browser weitergeht */
    public function approve(array $query, Client $client, int $userId): string
    {
        $this->modx->removeCollection(Code::class, ['createdon:<' => date('Y-m-d H:i:s', time() - 86400)]);
        $secret = bin2hex(random_bytes(32));
        $code = $this->modx->newObject(Code::class);
        $code->fromArray([
            'hash' => hash('sha256', $secret),
            'user_id' => $userId,
            'client_id' => $client->get('client_id'),
            'client_name' => $client->get('name'),
            'redirect_uri' => self::text($query, 'redirect_uri'),
            'challenge' => self::text($query, 'code_challenge'),
            'createdon' => time(),
            'expireson' => time() + self::CODE_LIFE,
        ]);
        if (!$code->save()) {
            throw new OAuthException('server_error', 'Could not create the code', 500);
        }

        return $this->redirect($query, ['code' => $secret]);
    }

    public function reject(array $query, string $error, string $description = ''): string
    {
        return $this->redirect($query, array_filter(['error' => $error, 'error_description' => $description]));
    }

    /** Token-Endpunkt. @return array Antwort nach RFC 6749 */
    public function token(array $form): array
    {
        $this->checkResource($form);
        $tokens = new Tokens($this->modx);
        $pair = match (self::text($form, 'grant_type')) {
            'authorization_code' => $this->exchange($form, $tokens),
            'refresh_token' => $tokens->refresh(self::text($form, 'refresh_token'), self::text($form, 'client_id')),
            default => throw new OAuthException('unsupported_grant_type', 'Use authorization_code or refresh_token'),
        };

        return $pair ? $pair + ['scope' => Urls::SCOPE] : throw new OAuthException('invalid_grant', 'The grant is invalid, expired or revoked');
    }

    private function exchange(array $form, Tokens $tokens): ?array
    {
        $secret = self::text($form, 'code');
        // nacheinander, damit ein Code auch bei gleichzeitigen Anfragen nur einmal gilt
        if (!preg_match('/^[0-9a-f]{64}$/', $secret) || !Lock::acquire($this->modx, 'code_' . $secret, 20)) {
            return null;
        }
        /** @var Code|null $code */
        $code = $this->modx->getObject(Code::class, ['hash' => hash('sha256', $secret)], false);
        if (!$code) {
            return null;
        }
        if ($code->get('usedon')) {
            // zweimal verwendet: vermutlich abgefangen, deshalb auch die erste Verbindung trennen
            $connection = $this->modx->getObject(Connection::class, $code->get('connection_id'));
            if ($connection && !$connection->get('revokedon')) {
                $tokens->revoke($connection);
            }

            return null;
        }
        $verifier = self::text($form, 'code_verifier');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (strtotime((string) $code->get('expireson')) <= time()
            || $code->get('client_id') !== self::text($form, 'client_id')
            || $code->get('redirect_uri') !== self::text($form, 'redirect_uri')
            || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)
            || !hash_equals((string) $code->get('challenge'), $challenge)
        ) {
            return null;
        }
        $connection = $tokens->connect((int) $code->get('user_id'), (string) $code->get('client_id'), (string) $code->get('client_name'), (string) parse_url((string) $code->get('redirect_uri'), PHP_URL_HOST));
        $code->fromArray(['usedon' => time(), 'connection_id' => $connection->get('id')]);
        $code->save();

        return $tokens->pair($connection);
    }

    /** resource muss dieser MCP-Server sein (RFC 8707). Ältere Agenten senden es nicht. */
    private function checkResource(array $data): void
    {
        $resource = self::text($data, 'resource');
        $normal = static function (string $url): string {
            $parts = parse_url($url) ?: [];

            return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim($parts['path'] ?? '', '/');
        };
        if ($resource !== '' && $normal($resource) !== $normal(Urls::mcp($this->modx))) {
            throw new OAuthException('invalid_target', 'resource does not match this MCP server');
        }
    }

    private function redirect(array $query, array $params): string
    {
        $uri = self::text($query, 'redirect_uri');
        if (self::text($query, 'state') !== '') {
            $params['state'] = self::text($query, 'state');
        }
        $params['iss'] = Urls::issuer($this->modx);

        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }
}
