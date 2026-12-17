<?php

namespace ContentAgent\Mcp;

use ContentAgent\Security\AgentModX;
use ContentAgent\Security\Tokens;
use ContentAgent\Service;

/**
 * HTTP-Seite des MCP-Servers: Methode, Origin, Token und Rechte, danach übernimmt Server.
 */
class Endpoint
{
    public const PERMISSION = 'contentagent_use';
    private const MAX_BODY = 2 * 1024 * 1024;
    private const ORIGINS = ['https://claude.ai', 'https://claude.com'];

    public function __construct(private AgentModX $modx)
    {
    }

    /** @param array<string, string> $headers Namen in Kleinbuchstaben */
    public function handle(string $method, array $headers, callable $body): Reply
    {
        if ($method !== 'POST') {
            return Reply::error(405, -32600, 'Method not allowed', headers: ['Allow' => 'POST']);
        }
        if (!$this->originAllowed($headers['origin'] ?? null)) {
            return Reply::error(403, -32600, 'Origin not allowed');
        }
        $token = preg_match('/^Bearer\s+(\S+)$/i', $headers['authorization'] ?? '', $match) ? (new Tokens($this->modx))->find($match[1]) : null;
        if (!$token) {
            $challenge = isset($match[1]) ? 'Bearer error="invalid_token"' : 'Bearer';

            return Reply::error(401, -32600, 'Unauthorized', headers: ['WWW-Authenticate' => $challenge]);
        }
        try {
            $this->modx->actAs((int) $token->get('user_id'));
        } catch (\RuntimeException) {
            return Reply::error(401, -32600, 'Unauthorized', headers: ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
        }
        if (!$this->modx->hasPermission('frames') || !$this->modx->hasPermission(self::PERMISSION)) {
            return Reply::error(403, -32600, 'Dieser Benutzer darf ContentAgent nicht verwenden (Recht ' . self::PERMISSION . ').');
        }
        if (!preg_match('~^application/json\s*(;|$)~i', $headers['content-type'] ?? '')) {
            return Reply::error(415, -32600, 'Content-Type must be application/json');
        }
        $raw = (string) $body(self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            return Reply::error(413, -32600, 'Request too large');
        }
        $service = new Service($this->modx);

        return (new Server($service, new Toolbox($service, (int) $token->get('id'))))->handle($raw, $headers);
    }

    /** Programme senden keinen Origin. Browser nur von der Website selbst oder einer freigegebenen Adresse. */
    private function originAllowed(?string $origin): bool
    {
        if ($origin === null) {
            return true;
        }
        $site = parse_url((string) $this->modx->getOption('site_url'));
        $own = ($site['scheme'] ?? '') . '://' . ($site['host'] ?? '') . (isset($site['port']) ? ':' . $site['port'] : '');
        $extra = array_map('trim', explode(',', (string) $this->modx->getOption('contentagent.allowed_origins', null, '')));

        return in_array($origin, array_filter([$own, ...self::ORIGINS, ...$extra]), true);
    }

    /** Header der laufenden Anfrage, Namen in Kleinbuchstaben. @return array<string, string> */
    public static function requestHeaders(array $server): array
    {
        $headers = ['content-type' => (string) ($server['CONTENT_TYPE'] ?? '')];
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $headers[strtolower(strtr(substr($key, 5), '_', '-'))] = trim($value);
            }
        }
        // je nach Server kommt der Header nur über eine Umleitung an
        $headers['authorization'] = trim((string) (($headers['authorization'] ?? '') ?: ($server['REDIRECT_HTTP_AUTHORIZATION'] ?? '')));

        return $headers;
    }
}
