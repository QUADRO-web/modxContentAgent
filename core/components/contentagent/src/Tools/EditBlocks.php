<?php

namespace ContentAgent\Tools;

use ContentAgent\ContentBlocks\Document;

class EditBlocks extends Tool
{
    public function name(): string
    {
        return 'edit_blocks';
    }

    public function title(): string
    {
        return 'Blöcke ändern';
    }

    public function description(): string
    {
        return 'Fügt ContentBlocks-Blöcke ein, ändert, verschiebt oder entfernt sie. Alles andere auf der Seite bleibt unverändert. Alle Operationen eines Aufrufs beziehen sich auf die Referenzen aus dem letzten Lesen oder Speichern und werden zusammen gespeichert oder gar nicht. Das Ergebnis enthält unter refs die neuen Referenzen. Soll ein Block in ein Layout, das es noch nicht gibt: in einem Aufruf das neue Layout mit dem Block einfügen und den alten Block entfernen.';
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
            'operations' => [
                'type' => 'array',
                'maxItems' => Document::MAX_OPERATIONS,
                'description' => 'Beispiele: {"op": "update", "ref": "0.main.1", "value": "<p>Neu</p>"} · {"op": "update", "ref": "0.main.2#0.image", "value": {"url": "/assets/…", "focus": {"x": 0.5, "y": 0.3}}} · {"op": "insert", "field": {"field": 39, "value": "<p>Text</p>"}, "after": "0.main.1"} · {"op": "insert", "row": {"text": "Neu"}, "into": "0.main.2"} · {"op": "move", "ref": "1", "before": "0"} · {"op": "remove", "ref": "0.main.3"}',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'op' => ['type' => 'string', 'enum' => ['insert', 'update', 'move', 'remove']],
                        'ref' => ['type' => 'string', 'description' => 'Block für update, move und remove'],
                        'value' => ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'boolean'], ['type' => 'array'], ['type' => 'object']], 'description' => 'update: neuer Wert im Format aus list_blocks'],
                        'settings' => ['type' => 'object', 'description' => 'update: Einstellungen, nur die zu ändernden'],
                        'title' => ['type' => 'string', 'description' => 'update: Titel eines Layouts'],
                        'layout' => ['type' => 'object', 'description' => 'insert: {"layout": ID, "settings": {…}, "columns": {"main": [Felder]}}'],
                        'field' => ['type' => 'object', 'description' => 'insert: {"field": ID, "value": …, "settings": {…}}'],
                        'row' => ['type' => 'object', 'description' => 'insert: Repeater-Zeile {"Schlüssel": Wert}'],
                        'before' => ['type' => 'string', 'description' => 'insert, move: vor diesen Block'],
                        'after' => ['type' => 'string', 'description' => 'insert, move: nach diesem Block'],
                        'into' => ['type' => 'string', 'description' => 'insert, move: in diese Spalte (0.main), diesen Repeater (0.main.2) oder dieses Layout-Feld'],
                        'position' => ['type' => 'string', 'enum' => ['start', 'end'], 'description' => 'mit into, Standard end'],
                    ],
                    'required' => ['op'],
                    'additionalProperties' => false,
                ],
            ],
            'confirm_live' => self::confirmLive(),
        ];
    }

    protected function required(): array
    {
        return ['id', 'revision', 'operations'];
    }

    public function run(array $input): array
    {
        return $this->service->resources()->editBlocks($input['id'], $input['operations'], $input['revision'], $input['confirm_live'] ?? false);
    }
}
