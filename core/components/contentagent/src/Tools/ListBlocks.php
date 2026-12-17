<?php

namespace ContentAgent\Tools;

class ListBlocks extends Tool
{
    public function name(): string
    {
        return 'list_blocks';
    }

    public function title(): string
    {
        return 'Verfügbare Blöcke';
    }

    public function description(): string
    {
        return 'Zeigt, welche ContentBlocks-Layouts, Felder und Vorlagen auf einer Seite möglich sind: IDs, Spalten, Format der Werte, Einstellungen und Bildzuschnitte. Für eine vorhandene Seite id angeben, für eine neue template und parent. Die IDs unterscheiden sich je Website, nie raten.';
    }

    protected function properties(): array
    {
        return [
            'id' => self::id(),
            'template' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Template der geplanten neuen Seite'],
            'parent' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Elternseite der geplanten neuen Seite'],
        ];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->blocks($input['id'] ?? null, $input['template'] ?? null, $input['parent'] ?? null);
    }
}
