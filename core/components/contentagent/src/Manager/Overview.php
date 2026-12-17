<?php

namespace ContentAgent\Manager;

use ContentAgent\AgentException;
use ContentAgent\Model\Connection;
use ContentAgent\Model\LogEntry;
use ContentAgent\Resource\Resources;
use ContentAgent\Security\Tokens;
use ContentAgent\Service;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

/**
 * Daten der Übersicht. Ohne contentagent_manage sieht jeder nur die eigenen Verbindungen und Einträge.
 */
class Overview
{
    private const PAGE = 50;
    private const CHANGES = ['create_resource', 'update_resource', 'edit_blocks', 'set_published', 'upload'];

    private ?Resources $resources = null;

    public function __construct(private modX $modx)
    {
    }

    public function seesAll(): bool
    {
        return (bool) $this->modx->hasPermission('contentagent_manage');
    }

    /** Verbindungen, die noch gelten. */
    public function connections(): array
    {
        $query = $this->modx->newQuery(Connection::class, ['revokedon' => null, 'expireson:>' => date('Y-m-d H:i:s')] + $this->own());
        $query->sortby('usedon', 'DESC');
        $query->sortby('id', 'DESC');
        $query->limit(500);
        $rows = [];
        foreach ($this->modx->getIterator(Connection::class, $query) as $connection) {
            $rows[] = [
                'id' => (int) $connection->get('id'),
                'app' => $connection->get('client_name'),
                'host' => $connection->get('host'),
                'user' => $this->username((int) $connection->get('user_id')),
                'created' => self::time($connection->get('createdon')),
                'used' => self::time($connection->get('usedon')),
            ];
        }

        return $rows;
    }

    public function revoke(int $id): bool
    {
        $connection = $this->modx->getObject(Connection::class, ['id' => $id, 'revokedon' => null] + $this->own());
        if (!$connection) {
            return false;
        }
        (new Tokens($this->modx))->revoke($connection);

        return true;
    }

    /**
     * @param array{show?: string, user?: int, before?: int} $filter show: all, changes oder errors; before: ältere als dieser Eintrag
     * @return array{entries: array[], more: bool}
     */
    public function log(array $filter): array
    {
        $where = $this->own();
        if (!$where && ($filter['user'] ?? 0) > 0) {
            $where['user_id'] = (int) $filter['user'];
        }
        if (($filter['before'] ?? 0) > 0) {
            $where['id:<'] = (int) $filter['before'];
        }
        $where += match ($filter['show'] ?? 'all') {
            'changes' => ['tool:IN' => self::CHANGES, 'status' => 'ok'],
            'errors' => ['status:!=' => 'ok'],
            default => [],
        };
        $query = $this->modx->newQuery(LogEntry::class, $where);
        $query->sortby('id', 'DESC');
        $query->limit(self::PAGE + 1);
        $entries = [];
        foreach ($this->modx->getIterator(LogEntry::class, $query) as $entry) {
            $resource = (int) $entry->get('resource_id');
            $entries[] = [
                'id' => (int) $entry->get('id'),
                'time' => self::time($entry->get('createdon')),
                'user' => $this->username((int) $entry->get('user_id')),
                'app' => $this->app((int) $entry->get('connection_id')),
                'tool' => $entry->get('tool'),
                'status' => $entry->get('status'),
                'summary' => $entry->get('summary'),
                'page' => $resource,
                'title' => $resource ? $this->title($resource) : '',
            ];
        }

        return ['entries' => array_slice($entries, 0, self::PAGE), 'more' => count($entries) > self::PAGE];
    }

    /** Benutzer mit Einträgen, für den Filter. @return array<int, string> */
    public function users(): array
    {
        if (!$this->seesAll()) {
            return [];
        }
        $query = $this->modx->newQuery(modUser::class);
        $query->innerJoin(LogEntry::class, 'Entry', 'Entry.user_id = modUser.id');
        $query->select('modUser.id, modUser.username');
        $query->distinct();
        $query->sortby('modUser.username');

        return $query->prepare() && $query->stmt->execute() ? $query->stmt->fetchAll(\PDO::FETCH_KEY_PAIR) : [];
    }

    private function own(): array
    {
        return $this->seesAll() ? [] : ['user_id' => (int) $this->modx->user->get('id')];
    }

    private function username(int $id): string
    {
        static $names = [];

        return $names[$id] ??= (string) ($this->modx->getObject(modUser::class, $id)?->get('username') ?? '#' . $id);
    }

    private function app(int $connectionId): string
    {
        static $apps = [];

        return $apps[$connectionId] ??= (string) $this->modx->getObject(Connection::class, $connectionId)?->get('client_name');
    }

    private function resources(): Resources
    {
        return $this->resources ??= (new Service($this->modx))->resources();
    }

    /** Leer, wenn es die Seite nicht mehr gibt oder der Benutzer sie nicht sehen darf. */
    private function title(int $id): string
    {
        static $titles = [];

        if (!isset($titles[$id])) {
            try {
                $titles[$id] = (string) $this->resources()->find($id)->get('pagetitle');
            } catch (AgentException) {
                $titles[$id] = '';
            }
        }

        return $titles[$id];
    }

    private static function time(mixed $value): ?int
    {
        return $value ? (strtotime((string) $value) ?: null) : null;
    }
}
