<?php

namespace ContentAgent\Tools;

class GetResource extends Tool
{
    public function name(): string
    {
        return 'get_resource';
    }

    public function title(): string
    {
        return 'Seite lesen';
    }

    public function description(): string
    {
        return 'Liest eine Seite vollständig: Felder, TVs, Blöcke mit Referenzen (ref) und die revision, die jede Änderung braucht. Immer direkt vor einer Änderung aufrufen.';
    }

    protected function properties(): array
    {
        return ['id' => self::id()];
    }

    protected function required(): array
    {
        return ['id'];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->get($input['id']);
    }
}
