<?php

namespace ContentAgent\Tools;

class SearchResources extends Tool
{
    public function name(): string
    {
        return 'search_resources';
    }

    public function title(): string
    {
        return 'Seiten suchen';
    }

    public function description(): string
    {
        return 'Sucht Seiten nach Titel, Alias, Teaser, Inhalt oder ID, zuletzt bearbeitete zuerst. Ohne query: alle Seiten, die zum Filter passen.';
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'description' => 'Suchtext oder ID'],
            'context' => ['type' => 'string', 'description' => 'Nur dieser Kontext, z. B. web'],
            'parent' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Nur direkte Unterseiten dieser Seite'],
            'template' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Nur Seiten mit diesem Template'],
            'published' => ['type' => 'boolean'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Standard 20'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Zum Weiterblättern, wenn more true ist'],
        ];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->search($input['query'] ?? '', $input, $input['limit'] ?? 20, $input['offset'] ?? 0);
    }
}
