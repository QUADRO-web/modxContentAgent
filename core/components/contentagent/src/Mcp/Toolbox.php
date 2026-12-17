<?php

namespace ContentAgent\Mcp;

use ContentAgent\AgentException;
use ContentAgent\Model\LogEntry;
use ContentAgent\Service;
use ContentAgent\Tools;
use ContentAgent\Tools\Tool;
use MODX\Revolution\modX;

/**
 * Alle Werkzeuge: beschreiben, Eingaben prüfen, ausführen, protokollieren.
 */
class Toolbox
{
    private const TOOLS = [
        Tools\GetSiteInfo::class,
        Tools\SearchResources::class,
        Tools\GetResourceTree::class,
        Tools\GetResource::class,
        Tools\ListTemplates::class,
        Tools\ListBlocks::class,
        Tools\ListMedia::class,
        Tools\CreateResource::class,
        Tools\UpdateResource::class,
        Tools\EditBlocks::class,
        Tools\SetPublished::class,
    ];

    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(private Service $service, private int $tokenId = 0)
    {
        foreach (self::TOOLS as $class) {
            $tool = new $class($service);
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function describe(): array
    {
        return array_values(array_map(static function (Tool $tool): array {
            $schema = $tool->schema();
            $schema['properties'] = (object) ($schema['properties'] ?? []);

            return [
                'name' => $tool->name(),
                'title' => $tool->title(),
                'description' => $tool->description(),
                'inputSchema' => $schema,
                'annotations' => ['readOnlyHint' => $tool->readOnly(), 'destructiveHint' => $tool->destructive(), 'openWorldHint' => false],
            ];
        }, $this->tools));
    }

    /** Ergebnis für tools/call. Fehler gehen als Text an den Agenten, damit er reagieren kann. */
    public function call(string $name, array $arguments): array
    {
        $tool = $this->tools[$name];
        $start = microtime(true);
        $result = [];
        try {
            $arguments = Schema::check($tool->schema(), $arguments);
            $result = $tool->run($arguments);
            $status = 'ok';
        } catch (AgentException $e) {
            $status = $e->reason;
            $result = ['error' => $e->reason, 'message' => $e->getMessage()] + ($e->details ? ['details' => $e->details] : []);
        } catch (\Throwable $e) {
            $status = 'error';
            $this->service->modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] ' . $name . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $result = ['error' => 'internal_error', 'message' => 'Im ContentAgent ist ein Fehler aufgetreten. Einzelheiten stehen im MODX-Fehlerprotokoll.'];
        }
        $this->log($name, $arguments, $result, $status, $start);

        return [
            'content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'isError' => $status !== 'ok',
        ];
    }

    private function log(string $name, array $arguments, array $result, string $status, float $start): void
    {
        $modx = $this->service->modx;
        $id = $result['id'] ?? $arguments['id'] ?? 0;
        $summary = $status === 'ok' ? implode("\n", (array) ($result['changes'] ?? [])) : (string) ($result['message'] ?? '');
        $entry = $modx->newObject(LogEntry::class);
        $entry->fromArray([
            'createdon' => time(),
            'user_id' => (int) $modx->user->get('id'),
            'token_id' => $this->tokenId,
            'tool' => $name,
            'resource_id' => is_numeric($id) ? max(0, (int) $id) : 0,
            'status' => $status,
            'summary' => mb_substr($summary, 0, 5000),
            'duration' => (int) round((microtime(true) - $start) * 1000),
        ]);
        if (!$entry->save()) {
            $modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Protokolleintrag für ' . $name . ' konnte nicht gespeichert werden.');
        }
    }
}
