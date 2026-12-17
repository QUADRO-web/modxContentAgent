<?php

namespace ContentAgent\Http;

use ContentAgent\OAuth\Authorization;
use ContentAgent\OAuth\Clients;
use ContentAgent\OAuth\OAuthException;
use ContentAgent\Security\AgentModX;
use ContentAgent\Security\Tokens;
use ContentAgent\Support\Urls;
use MODX\Revolution\modX;

/**
 * Alles unter oauth.php/…: Angaben für Agenten, Weiterleitung zur Anmeldung, Tokens, Registrierung, Widerruf.
 */
class OAuthEndpoint
{
    /** Felder der Anmeldung, die an die Manager-Seite gehen */
    public const PARAMS = ['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource'];
    private const MAX_REQUEST = 6000;

    public function __construct(private AgentModX $modx)
    {
    }

    /** @param array $form Felder der POST-Anfrage */
    public function handle(string $method, string $path, array $query, array $form, callable $body): Reply
    {
        try {
            return match ($method . ' ' . $path) {
                'GET .well-known/openid-configuration', 'GET .well-known/oauth-authorization-server' => new Reply(200, $this->metadata()),
                'GET resource' => new Reply(200, [
                    'resource' => Urls::mcp($this->modx),
                    'authorization_servers' => [Urls::issuer($this->modx)],
                    'scopes_supported' => [Urls::SCOPE],
                    'bearer_methods_supported' => ['header'],
                    'resource_name' => 'ContentAgent – ' . $this->modx->getOption('site_name'),
                ]),
                'GET jwks' => new Reply(200, ['keys' => []]),
                'GET authorize' => $this->authorize($query),
                'POST token' => new Reply(200, (new Authorization($this->modx))->token($form)),
                'POST register' => $this->register((string) $body(65536)),
                'POST revoke' => $this->revoke($form),
                default => new Reply(404, ['error' => 'not_found']),
            };
        } catch (OAuthException $e) {
            return new Reply($e->status, ['error' => $e->error, 'error_description' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] OAuth ' . $path . ': ' . $e->getMessage());

            return new Reply(500, ['error' => 'server_error']);
        }
    }

    /** Pfad hinter oauth.php, unabhängig davon, ob der Server PATH_INFO setzt. */
    public static function path(array $server): string
    {
        $path = (string) parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        return ltrim(substr((string) strstr($path, '/oauth.php'), strlen('/oauth.php')), '/');
    }

    private function metadata(): array
    {
        $issuer = Urls::issuer($this->modx);

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'registration_endpoint' => $issuer . '/register',
            'revocation_endpoint' => $issuer . '/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [Urls::SCOPE, 'offline_access'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => function_exists('curl_init'),
            // Pflichtfelder von OpenID Connect, das ContentAgent sonst nicht nutzt: es gibt keine ID-Tokens
            'jwks_uri' => $issuer . '/jwks',
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
    }

    /** Weiter zur Manager-Seite. Geprüft wird erst dort, nach dem Login. */
    private function authorize(array $query): Reply
    {
        $request = json_encode(array_filter(array_intersect_key($query, array_flip(self::PARAMS)), 'is_string'), JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($request) > self::MAX_REQUEST) {
            throw new OAuthException('invalid_request', 'Request too long');
        }
        $url = Urls::origin($this->modx) . $this->modx->getOption('manager_url') . '?a=authorize&namespace=contentagent&request=' . rtrim(strtr(base64_encode($request), '+/', '-_'), '=');

        return new Reply(302, null, ['Location' => $url, 'Referrer-Policy' => 'no-referrer']);
    }

    private function register(string $json): Reply
    {
        $data = json_decode($json, true);

        return new Reply(201, (new Clients($this->modx))->register(is_array($data) ? $data : throw new OAuthException('invalid_client_metadata', 'JSON expected')));
    }

    private function revoke(array $form): Reply
    {
        (new Tokens($this->modx))->revokeBySecret(is_string($form['token'] ?? null) ? $form['token'] : '');

        return new Reply(200, []);
    }
}
