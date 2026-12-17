<?php

namespace ContentAgent\Tools;

class SetPublished extends Tool
{
    public function name(): string
    {
        return 'set_published';
    }

    public function title(): string
    {
        return 'Veröffentlichen oder zurückziehen';
    }

    public function description(): string
    {
        return 'Veröffentlicht eine Seite oder zieht sie zurück. Nur aufrufen, wenn der Redakteur das ausdrücklich verlangt hat.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'id' => self::id(),
            'revision' => self::revision(),
            'published' => ['type' => 'boolean', 'description' => 'true: veröffentlichen, false: zurückziehen'],
        ];
    }

    protected function required(): array
    {
        return ['id', 'revision', 'published'];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->setPublished($input['id'], $input['published'], $input['revision']);
    }
}
