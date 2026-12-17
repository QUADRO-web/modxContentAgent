<?php

namespace ContentAgent\Mcp;

use ContentAgent\Http\Reply;
use ContentAgent\Security\AgentModX;
use ContentAgent\Security\Tokens;
use ContentAgent\Service;
use ContentAgent\Support\Urls;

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
        $tokens = new Tokens($this->modx);
        $token = preg_match('/^Bearer\s+(\S+)$/i', $headers['authorization'] ?? '', $match) ? $tokens->find($match[1]) : null;
        if (!$token) {
            return $this->unauthorized(isset($match[1]));
        }
        try {
            $this->modx->actAs($tokens->userId($token));
        } catch (\RuntimeException) {
            return $this->unauthorized(true);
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
        $service = new Service($this->modx, (int) $token->get('connection_id'));

        return (new Server($service, new Toolbox($service)))->handle($raw, $headers);
    }

    private function unauthorized(bool $invalid): Reply
    {
        $challenge = 'Bearer ' . ($invalid ? 'error="invalid_token", ' : '')
            . 'resource_metadata="' . Urls::assets($this->modx) . 'oauth.php/resource", scope="' . Urls::SCOPE . '"';

        return Reply::error(401, -32600, 'Unauthorized', headers: ['WWW-Authenticate' => $challenge]);
    }

    /** Programme senden keinen Origin. Browser nur von der Website selbst oder einer freigegebenen Adresse. */
    private function originAllowed(?string $origin): bool
    {
        if ($origin === null) {
            return true;
        }
        $extra = array_map('trim', explode(',', (string) $this->modx->getOption('contentagent.allowed_origins', null, '')));

        return in_array($origin, array_filter([Urls::origin($this->modx), ...self::ORIGINS, ...$extra]), true);
    }
}
