<?php

namespace ContentAgent\Tools;

class GetResourceTree extends Tool
{
    public function name(): string
    {
        return 'get_resource_tree';
    }

    public function title(): string
    {
        return 'Seitenbaum lesen';
    }

    public function description(): string
    {
        return 'Zeigt den Seitenbaum, ganz oben beginnend oder unter einer Seite.';
    }

    protected function properties(): array
    {
        return [
            'parent' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Unterseiten dieser Seite, ohne Angabe die oberste Ebene'],
            'context' => ['type' => 'string', 'description' => 'Nur dieser Kontext'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'description' => 'Anzahl der Ebenen, Standard 1'],
        ];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->tree($input['parent'] ?? 0, $input['context'] ?? null, $input['depth'] ?? 1);
    }
}
