<?php

namespace ContentAgent\Tools;

class CreateResource extends Tool
{
    public function name(): string
    {
        return 'create_resource';
    }

    public function title(): string
    {
        return 'Seite anlegen';
    }

    public function description(): string
    {
        return 'Legt eine neue, unveröffentlichte Seite an. Bei Seiten mit ContentBlocks den Inhalt als blocks übergeben, aufgebaut nach list_blocks. Ohne blocks bekommt die Seite die Standardblöcke der Website.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    protected function properties(): array
    {
        return [
            'parent' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Elternseite, 0 für die oberste Ebene'],
            'template' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Template-ID aus list_templates'],
            'context' => ['type' => 'string', 'description' => 'Nur nötig, wenn parent 0 ist und es mehrere Kontexte gibt'],
        ] + self::pageFields() + [
            'blocks' => ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'object'], 'description' => 'Layouts: [{"layout": ID, "settings": {…}, "columns": {"main": [{"field": ID, "value": …, "settings": {…}}]}}]'],
        ];
    }

    protected function required(): array
    {
        return ['pagetitle', 'parent'];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->create($input);
    }
}
