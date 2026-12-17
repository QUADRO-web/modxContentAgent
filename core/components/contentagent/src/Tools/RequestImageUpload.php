<?php

namespace ContentAgent\Tools;

class RequestImageUpload extends Tool
{
    public function name(): string
    {
        return 'request_image_upload';
    }

    public function title(): string
    {
        return 'Upload-Link anfordern';
    }

    public function description(): string
    {
        return 'Erzeugt einen Einmal-Link, über den der Redakteur Bilder von seinem Gerät hochlädt. Bilder aus dem Chat kann ContentAgent nicht übernehmen. Ist das Zielfeld bekannt, field angeben: Ordner, Dateitypen und Mindestgröße kommen dann aus diesem Feld.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    protected function properties(): array
    {
        return [
            'field' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Bildfeld aus list_blocks (id, bei Feldern in Repeatern upload_field)'],
            'resource' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Seite, für die die Bilder gedacht sind'],
            'folder' => ['type' => 'string', 'description' => 'Vorhandener Ordner aus list_media, nur ohne field'],
            'max_files' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Wie viele Bilder gebraucht werden'],
        ];
    }

    public function run(array $input): array
    {
        return $this->service->uploads()->request($input);
    }
}
