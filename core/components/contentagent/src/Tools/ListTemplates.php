<?php

namespace ContentAgent\Tools;

class ListTemplates extends Tool
{
    public function name(): string
    {
        return 'list_templates';
    }

    public function title(): string
    {
        return 'Templates auflisten';
    }

    public function description(): string
    {
        return 'Listet die Templates mit ihren TVs und erlaubten Werten. Vor create_resource aufrufen, um das passende Template zu wählen.';
    }

    public function run(array $input): array
    {
        return $this->service->resources()->templates();
    }
}
