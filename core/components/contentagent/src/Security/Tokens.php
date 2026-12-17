<?php

namespace ContentAgent\Security;

use ContentAgent\Model\Connection;
use ContentAgent\Model\Token;
use ContentAgent\Support\Lock;
use MODX\Revolution\modX;

/**
 * Verbindungen und ihre Tokens. Gespeichert wird nur der Hash.
 */
class Tokens
{
    public const ACCESS_LIFE = 3600;
    public const REFRESH_LIFE = 30 * 86400;
    /** So lange darf ein Agent die Erneuerung wiederholen, wenn die Antwort verloren ging */
    private const ROTATION_GRACE = 60;
    private const PREFIX = ['access' => 'cat_', 'refresh' => 'car_'];

    public function __construct(private modX $modx)
    {
    }

    /** Neue Verbindung eines Benutzers mit einer Anwendung. */
    public function connect(int $userId, string $clientId, string $name, string $host, int $life = self::REFRESH_LIFE): Connection
    {
        /** @var Connection $connection */
        $connection = $this->modx->newObject(Connection::class);
        $connection->fromArray(['user_id' => $userId, 'client_id' => $clientId, 'client_name' => $name, 'host' => $host, 'createdon' => time(), 'expireson' => time() + $life]);
        self::save($connection);

        return $connection;
    }

    /** @return string das Token, es ist nur hier einmal im Klartext zu sehen */
    public function issue(Connection $connection, string $kind, int $life): string
    {
        $secret = self::PREFIX[$kind] . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token = $this->modx->newObject(Token::class);
        $token->fromArray(['hash' => hash('sha256', $secret), 'connection_id' => $connection->get('id'), 'kind' => $kind, 'createdon' => time(), 'expireson' => time() + $life]);
        self::save($token);

        return $secret;
    }

    /** Antwort des Token-Endpunkts: Zugriff und Erneuerung */
    public function pair(Connection $connection): array
    {
        $connection->set('expireson', time() + self::REFRESH_LIFE);
        self::save($connection);

        return [
            'access_token' => $this->issue($connection, 'access', self::ACCESS_LIFE),
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_LIFE,
            'refresh_token' => $this->issue($connection, 'refresh', self::REFRESH_LIFE),
        ];
    }

    /** Gültiges Zugriffs-Token oder null: unbekannt, abgelaufen oder Verbindung getrennt. */
    public function find(string $secret): ?Token
    {
        $token = $this->load($secret, 'access');
        $connection = $token ? $this->connection((int) $token->get('connection_id')) : null;
        if (!$connection) {
            return null;
        }
        if (strtotime((string) $connection->get('usedon')) < time() - 60) {
            $connection->set('usedon', time());
            $connection->save();
        }

        return $token;
    }

    public function userId(Token $token): int
    {
        return (int) $this->connection((int) $token->get('connection_id'))?->get('user_id');
    }

    /**
     * Tauscht ein Erneuerungs-Token gegen ein neues Paar. Taucht ein schon getauschtes Token später noch einmal
     * auf, wurde es vermutlich kopiert: Dann wird die Verbindung getrennt.
     */
    public function refresh(string $secret, string $clientId): ?array
    {
        if (!Lock::acquire($this->modx, 'refresh_' . $secret, 20)) {
            return null;
        }
        $token = $this->load($secret, 'refresh');
        $connection = $token ? $this->connection((int) $token->get('connection_id')) : null;
        if (!$connection || $connection->get('client_id') !== $clientId) {
            return null;
        }
        $user = $this->modx->getObject(\MODX\Revolution\modUser::class, ['id' => $connection->get('user_id'), 'active' => true]);
        if (!$user) {
            return null;
        }
        $rotated = $token->get('rotatedon') ? strtotime((string) $token->get('rotatedon')) : 0;
        if ($rotated && $rotated < time() - self::ROTATION_GRACE) {
            $this->revoke($connection);

            return null;
        }
        if (!$rotated) {
            $token->set('rotatedon', time());
            self::save($token);
        }
        $this->modx->removeCollection(Token::class, ['connection_id' => $connection->get('id'), 'expireson:<' => date('Y-m-d H:i:s')]);

        return $this->pair($connection);
    }

    /** Trennt die Verbindung zu einem Token, egal welcher Art. Unbekannte Tokens sind kein Fehler (RFC 7009). */
    public function revokeBySecret(string $secret): void
    {
        $token = $this->load($secret, 'access') ?? $this->load($secret, 'refresh');
        if ($token && $connection = $this->connection((int) $token->get('connection_id'))) {
            $this->revoke($connection);
        }
    }

    public function revoke(Connection $connection): void
    {
        $connection->set('revokedon', time());
        self::save($connection);
        $this->modx->removeCollection(Token::class, ['connection_id' => $connection->get('id')]);
    }

    public function isRevoked(int $connectionId): bool
    {
        return $connectionId > 0 && !$this->connection($connectionId);
    }

    private function connection(int $id): ?Connection
    {
        /** @var Connection|null $connection */
        $connection = $this->modx->getObject(Connection::class, $id, false);

        return $connection && !$connection->get('revokedon') ? $connection : null;
    }

    private function load(string $secret, string $kind): ?Token
    {
        if (!preg_match('/^' . self::PREFIX[$kind] . '[A-Za-z0-9_-]{43}$/', $secret)) {
            return null;
        }
        /** @var Token|null $token */
        $token = $this->modx->getObject(Token::class, ['hash' => hash('sha256', $secret), 'kind' => $kind], false);

        return $token && strtotime((string) $token->get('expireson')) > time() ? $token : null;
    }

    private static function save(Connection|Token $object): void
    {
        if (!$object->save()) {
            throw new \RuntimeException('ContentAgent konnte die Verbindung nicht speichern.');
        }
    }
}
