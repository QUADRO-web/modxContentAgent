<?php

namespace ContentAgent\Security;

use ContentAgent\Model\Token;
use MODX\Revolution\modX;

/**
 * Zugriffs-Tokens ausstellen und prüfen. Gespeichert wird nur der Hash.
 */
class Tokens
{
    public const PREFIX = 'cat_';

    public function __construct(private modX $modx)
    {
    }

    /** @return string das Token, es ist nur hier einmal im Klartext zu sehen */
    public function issue(int $userId, string $name, int $seconds): string
    {
        $secret = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token = $this->modx->newObject(Token::class);
        $token->fromArray([
            'hash' => hash('sha256', $secret),
            'user_id' => $userId,
            'name' => $name,
            'createdon' => time(),
            'expireson' => time() + $seconds,
        ]);
        if (!$token->save()) {
            throw new \RuntimeException('Das Token konnte nicht gespeichert werden.');
        }

        return $secret;
    }

    /** Gültiges Token oder null: unbekannt, abgelaufen oder widerrufen. */
    public function find(string $secret): ?Token
    {
        if (!preg_match('/^' . self::PREFIX . '[A-Za-z0-9_-]{43}$/', $secret)) {
            return null;
        }
        /** @var Token|null $token */
        $token = $this->modx->getObject(Token::class, ['hash' => hash('sha256', $secret)], false);
        if (!$token || $token->get('revokedon') || strtotime((string) $token->get('expireson')) <= time()) {
            return null;
        }
        if (strtotime((string) $token->get('usedon')) < time() - 60) {
            $token->set('usedon', time());
            $token->save();
        }

        return $token;
    }
}
