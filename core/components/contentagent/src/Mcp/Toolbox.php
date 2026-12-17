<?php

namespace ContentAgent\Mcp;

use ContentAgent\AgentException;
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
        Tools\RequestImageUpload::class,
        Tools\GetUploadResult::class,
        Tools\CreateResource::class,
        Tools\UpdateResource::class,
        Tools\EditBlocks::class,
        Tools\SetPublished::class,
    ];

    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(private Service $service)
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
        if ($this->service->limitReached()) {
            $message = ['error' => 'too_many_calls', 'message' => 'Zu viele Aufrufe in kurzer Zeit. Warte eine Minute, bevor du weitermachst.'];

            return ['content' => [['type' => 'text', 'text' => json_encode($message, JSON_UNESCAPED_UNICODE)]], 'isError' => true];
        }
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
        $images = $result['_images'] ?? [];
        unset($result['_images']);
        $id = $result['id'] ?? $arguments['id'] ?? 0;
        $this->service->log(
            $name,
            is_numeric($id) ? (int) $id : 0,
            $status,
            $status === 'ok' ? implode("\n", (array) ($result['changes'] ?? [])) : (string) ($result['message'] ?? ''),
            microtime(true) - $start
        );

        return [
            'content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)], ...array_map(static fn (string $jpeg) => ['type' => 'image', 'data' => base64_encode($jpeg), 'mimeType' => 'image/jpeg'], $images)],
            'isError' => $status !== 'ok',
        ];
    }
}
