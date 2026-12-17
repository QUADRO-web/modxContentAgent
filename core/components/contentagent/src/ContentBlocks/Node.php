<?php

namespace ContentAgent\ContentBlocks;

/**
 * Ein Layout, Feld, eine Repeater-Zeile oder ein Unterfeld. $data enthält die gespeicherten Rohdaten,
 * die Unterlisten hängen als NodeList daran und werden beim Export wieder eingesetzt.
 */
final class Node
{
    public const LAYOUT = 'layout';
    public const FIELD = 'field';
    public const ROW = 'row';
    public const CELL = 'cell';

    public string $ref = '';
    public ?NodeList $parent = null;
    /** Zeile, zu der ein Unterfeld gehört */
    public ?Node $row = null;
    /** @var array<string, NodeList> Spalten eines Layouts */
    public array $columns = [];
    /** @var array<string, Node> Unterfelder einer Zeile */
    public array $cells = [];
    /** Zeilen eines Repeaters oder Layouts in einem Layout-Feld */
    public ?NodeList $children = null;

    public function __construct(public readonly string $type, public \stdClass $data)
    {
    }

    /** Der Knoten eine Ebene darüber. */
    public function up(): ?Node
    {
        return $this->type === self::CELL ? $this->row : $this->parent?->owner;
    }

    public function export(): \stdClass
    {
        $data = clone $this->data;
        if ($this->type === self::LAYOUT && $this->columns) {
            $content = new \stdClass();
            foreach ($this->columns as $name => $list) {
                $content->{$name} = $list->export();
            }
            $data->content = $content;
        }
        foreach ($this->cells as $key => $cell) {
            $data->{$key} = $cell->export();
        }
        if ($this->children) {
            $key = $this->children->kind === self::ROW ? 'rows' : 'child_layouts';
            if ($this->children->items || property_exists($data, $key)) {
                $data->{$key} = $this->children->export();
            }
        }

        return $data;
    }
}
