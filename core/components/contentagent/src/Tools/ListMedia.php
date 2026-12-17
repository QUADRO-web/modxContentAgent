<?php

namespace ContentAgent\Tools;

class ListMedia extends Tool
{
    public function name(): string
    {
        return 'list_media';
    }

    public function title(): string
    {
        return 'Bilder auflisten';
    }

    public function description(): string
    {
        return 'Listet Bilder und Unterordner eines Ordners im Medien-Browser. Die url eines Bildes kann direkt in ein Bildfeld gesetzt werden.';
    }

    protected function properties(): array
    {
        return [
            'folder' => ['type' => 'string', 'description' => 'Ordner, ohne Angabe die oberste Ebene'],
            'source' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Media Source, ohne Angabe die Standardquelle der Website'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Standard 50'],
            'offset' => ['type' => 'integer', 'minimum' => 0],
        ];
    }

    public function run(array $input): array
    {
        return $this->service->library()->images($input['folder'] ?? '', $input['source'] ?? null, $input['limit'] ?? 50, $input['offset'] ?? 0);
    }
}
