<?php

namespace ContentAgent\Tools;

class GetUploadResult extends Tool
{
    public function name(): string
    {
        return 'get_upload_result';
    }

    public function title(): string
    {
        return 'Hochgeladene Bilder';
    }

    public function description(): string
    {
        return 'Liefert die Bilder eines Upload-Links mit Adresse, Maßen und Vorschau. Aufrufen, wenn der Redakteur fertig ist, nicht in einer Schleife abfragen. Die url direkt in ein Bildfeld setzen; aus der Vorschau Alt-Text und Fokuspunkt ableiten.';
    }

    protected function properties(): array
    {
        return [
            'upload_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'upload_id aus request_image_upload'],
            'previews' => ['type' => 'boolean', 'description' => 'false: ohne Vorschaubilder'],
        ];
    }

    protected function required(): array
    {
        return ['upload_id'];
    }

    public function run(array $input): array
    {
        return $this->service->uploads()->result($input['upload_id'], $input['previews'] ?? true);
    }
}
