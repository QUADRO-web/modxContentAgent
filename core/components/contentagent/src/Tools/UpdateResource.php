<?php

namespace ContentAgent\Tools;

class UpdateResource extends Tool
{
    public function name(): string
    {
        return 'update_resource';
    }

    public function title(): string
    {
        return 'Seitenfelder ändern';
    }

    public function description(): string
    {
        return 'Ändert Titel, Teaser, Menüangaben und TVs einer Seite. Nur übergebene Felder ändern sich. Blöcke ändert edit_blocks.';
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
        return ['id' => self::id(), 'revision' => self::revision()] + self::pageFields() + ['confirm_live' => self::confirmLive()];
    }

    protected function required(): array
    {
        return ['id', 'revision'];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->update($input['id'], $input, $input['revision'], $input['confirm_live'] ?? false);
    }
}
