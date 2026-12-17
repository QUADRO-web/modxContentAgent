<?php

namespace ContentAgent\Tools;

use ContentAgent\Service;

/**
 * Ein MCP-Werkzeug. Die Beschreibungen liest das Sprachmodell, sie sind Teil der Funktion.
 */
abstract class Tool
{
    public function __construct(protected Service $service)
    {
    }

    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** @param array $input nach schema() geprüft */
    abstract public function run(array $input): array;

    /** Eigenschaften der Eingabe als JSON Schema. @return array<string, array> */
    protected function properties(): array
    {
        return [];
    }

    /** @return string[] */
    protected function required(): array
    {
        return [];
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** Überschreibt oder entfernt vorhandene Inhalte */
    public function destructive(): bool
    {
        return false;
    }

    final public function schema(): array
    {
        $schema = ['type' => 'object', 'properties' => $this->properties(), 'additionalProperties' => false];
        if ($this->required()) {
            $schema['required'] = $this->required();
        }

        return $schema;
    }

    protected static function id(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => 'ID der Seite'];
    }

    protected static function revision(): array
    {
        return ['type' => 'string', 'description' => 'revision aus get_resource oder der letzten Änderung'];
    }

    protected static function confirmLive(): array
    {
        return ['type' => 'boolean', 'description' => 'Nur für veröffentlichte Seiten: true, nachdem der Redakteur dieser Änderung zugestimmt hat'];
    }

    /** Seitenfelder für create_resource und update_resource */
    protected static function pageFields(): array
    {
        return [
            'pagetitle' => ['type' => 'string', 'description' => 'Seitentitel'],
            'longtitle' => ['type' => 'string', 'description' => 'Langer Titel'],
            'menutitle' => ['type' => 'string', 'description' => 'Titel im Menü'],
            'description' => ['type' => 'string', 'description' => 'Beschreibung, oft für Suchmaschinen'],
            'introtext' => ['type' => 'string', 'description' => 'Teaser'],
            'alias' => ['type' => 'string', 'description' => 'Teil der Adresse. Eine Änderung ändert die URL der Seite.'],
            'hidemenu' => ['type' => 'boolean', 'description' => 'true: nicht im Menü zeigen'],
            'menuindex' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Position im Menü'],
            'tvs' => ['type' => 'object', 'description' => 'Template-Variablen: {"Name": Wert}. Mehrfachauswahl als Liste, MIGX als Liste von Objekten.'],
            'content' => ['type' => 'string', 'description' => 'HTML-Inhalt, nur für Seiten ohne ContentBlocks'],
        ];
    }
}
