<?php

namespace ContentAgent\ContentBlocks;

use ContentAgent\AgentException;
use ContentAgent\Support\Json;
use MODX\Revolution\modResource;

/**
 * Die Blöcke einer Ressource als Baum. Jeder Knoten hat eine Referenz:
 *
 *   0                  erstes Layout
 *   0.main             Spalte „main“ darin
 *   0.main.2           drittes Feld der Spalte
 *   0.main.2#0         erste Zeile eines Repeaters
 *   0.main.2#0.image   Unterfeld „image“ dieser Zeile
 *   0.main.3/0         erstes Layout in einem Layout-Feld
 *
 * Referenzen gelten für den Stand, der gelesen wurde, auch wenn mehrere Operationen zusammen kommen.
 * Was keine Operation anfasst, wird unverändert zurückgeschrieben.
 */
class Document
{
    public const MAX_OPERATIONS = 100;

    private NodeList $root;
    /** @var array<string, Node|NodeList> */
    private array $refs = [];
    /** @var string[] */
    public array $changes = [];

    public function __construct(
        private Catalog $catalog,
        private FieldValue $values,
        private modResource $resource,
        string $json = '[]',
    ) {
        $data = Json::decode($json === '' ? '[]' : $json);
        if (!is_array($data)) {
            throw new AgentException(AgentException::FAILED, 'Die gespeicherten Blöcke dieser Ressource sind beschädigt.');
        }
        $this->root = $this->parseLayouts($data, null);
        $this->index($this->root, '');
        $this->initialCounts = $this->counts();
    }

    public function toJson(): string
    {
        return Json::encode($this->root->export());
    }

    public function isEmpty(): bool
    {
        return !$this->root->items;
    }

    /** Vereinfachte Darstellung für den Agenten. */
    public function describe(): array
    {
        return array_map(fn (Node $n) => $this->describeLayout($n), $this->root->items);
    }

    /** Kurze Gliederung mit den aktuellen Referenzen. @return string[] z. B. "0.main.1 Text: Willkommen bei …" */
    public function outline(): array
    {
        $lines = [];
        $walk = function (array $layouts) use (&$walk, &$lines): void {
            foreach ($layouts as $layout) {
                $lines[] = $layout['ref'] . ' ' . $layout['name'];
                foreach ((array) $layout['columns'] as $fields) {
                    foreach ($fields as $field) {
                        $value = $field['value'];
                        if (is_array($value) && isset($value['layouts'])) {
                            $lines[] = $field['ref'] . ' ' . $field['name'];
                            $walk($value['layouts']);
                            continue;
                        }
                        $texts = [];
                        $data = FieldValue::toArrays($value);
                        is_array($data) ? array_walk_recursive($data, static function ($v, $k) use (&$texts) { $k === 'ref' || $texts[] = (string) $v; }) : $texts[] = (string) $data;
                        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(implode(' ', $texts))));
                        $lines[] = $field['ref'] . ' ' . $field['name'] . ($text !== '' ? ': ' . mb_strimwidth($text, 0, 60, '…') : '');
                    }
                }
            }
        };
        $walk($this->describe());

        return $lines;
    }

    /** Ersetzt alle Blöcke, für neue Ressourcen. */
    public function build(array $layouts): void
    {
        foreach ($layouts as $layout) {
            $node = $this->newLayout(FieldValue::toArrays($layout));
            $this->root->add($node);
            $this->changes[] = 'Layout „' . $this->name($node) . '“ angelegt';
        }
        $this->validate();
    }

    /** @param array<int, array> $operations */
    public function apply(array $operations): void
    {
        if (!$operations || count($operations) > self::MAX_OPERATIONS) {
            throw AgentException::invalid('Es sind 1 bis ' . self::MAX_OPERATIONS . ' Operationen je Aufruf möglich.');
        }
        foreach (array_values($operations) as $i => $operation) {
            $operation = FieldValue::toArrays($operation);
            try {
                match ($operation['op'] ?? '') {
                    'insert' => $this->insert($operation),
                    'update' => $this->update($operation),
                    'move' => $this->move($operation),
                    'remove' => $this->remove($operation),
                    default => throw AgentException::invalid('Unbekannte Operation. Möglich sind insert, update, move und remove.'),
                };
            } catch (AgentException $e) {
                throw new AgentException($e->reason, 'Operation ' . ($i + 1) . ': ' . $e->getMessage() . ' Es wurde nichts gespeichert.', $e->details);
            }
        }
        $this->validate();
    }

    private function insert(array $op): void
    {
        $kinds = array_values(array_intersect(['layout', 'field', 'row'], array_keys($op)));
        if (count($kinds) !== 1) {
            throw AgentException::invalid('insert braucht genau eines von layout, field oder row.');
        }
        [$list, $index] = $this->target($op, $kinds[0]);
        $node = match ($kinds[0]) {
            'layout' => $this->newLayout((array) $op['layout'], (int) ($list->owner?->data->field ?? 0)),
            'field' => $this->newField((array) $op['field'], $list->owner),
            'row' => $this->newRow($list->owner, (array) $op['row']),
        };
        $list->insert($node, $index);
        $this->changes[] = $this->kindLabel($node) . ' „' . $this->name($node) . '“ eingefügt';
    }

    private function update(array $op): void
    {
        $node = $this->node($op['ref'] ?? null);
        $changed = false;
        if (array_key_exists('title', $op)) {
            if ($node->type !== Node::LAYOUT) {
                throw AgentException::invalid('Nur Layouts haben einen Titel. Werte von Feldern stehen in value.');
            }
            $node->data->title = trim(strip_tags((string) $op['title']));
            $changed = true;
        }
        if (array_key_exists('settings', $op)) {
            $definitions = $this->settingDefinitions($node);
            $node->data->settings = $this->values->settings($definitions, $op['settings'], $node->data->settings ?? [], $this->name($node));
            $changed = true;
        }
        if (array_key_exists('value', $op)) {
            $this->setValue($node, $op['value']);
            $changed = true;
        }
        if (!$changed) {
            throw AgentException::invalid('update braucht value, settings oder title.');
        }
        $this->changes[] = $this->kindLabel($node) . ' „' . $this->name($node) . '“ geändert';
    }

    private function move(array $op): void
    {
        $node = $this->node($op['ref'] ?? null);
        if ($node->type === Node::CELL) {
            throw AgentException::invalid('Unterfelder einer Zeile lassen sich nicht verschieben.');
        }
        $kind = $node->type;
        [$list, $index] = $this->target($op, $kind);
        for ($owner = $list->owner; $owner; $owner = $owner->up()) {
            if ($owner === $node) {
                throw AgentException::invalid('Ein Block kann nicht in sich selbst verschoben werden.');
            }
        }
        if ($kind === Node::ROW && $list !== $node->parent) {
            throw AgentException::invalid('Zeilen lassen sich nur innerhalb ihres Repeaters verschieben.');
        }
        if ($kind === Node::FIELD && $list->owner !== $node->parent->owner) {
            $this->checkFieldAllowed($this->fieldDefinition($node), $list->owner);
        }
        if ($list === $node->parent && $list->indexOf($node) < $index) {
            $index--;
        }
        $node->parent->remove($node);
        $list->insert($node, $index);
        $this->changes[] = $this->kindLabel($node) . ' „' . $this->name($node) . '“ verschoben';
    }

    private function remove(array $op): void
    {
        $node = $this->node($op['ref'] ?? null);
        if ($node->type === Node::CELL) {
            throw AgentException::invalid('Unterfelder lassen sich nicht entfernen. Setze stattdessen einen leeren Wert.');
        }
        $this->changes[] = $this->kindLabel($node) . ' „' . $this->name($node) . '“ entfernt';
        $node->parent->remove($node);
    }

    /** Ziel einer Operation: before/after einer Referenz oder into einer Liste. @return array{0: NodeList, 1: int} */
    private function target(array $op, string $kind): array
    {
        $given = array_values(array_intersect(['before', 'after', 'into'], array_keys(array_filter($op, static fn ($v) => $v !== null))));
        if (count($given) > 1) {
            throw AgentException::invalid('Nur eines von before, after und into angeben.');
        }
        if ($given && $given[0] !== 'into') {
            $sibling = $this->node($op[$given[0]]);
            $list = $sibling->parent;
            if ($sibling->type !== $kind || !$list) {
                throw AgentException::invalid('„' . $op[$given[0]] . '“ ist kein passendes Ziel.');
            }

            return [$list, $list->indexOf($sibling) + ($given[0] === 'after' ? 1 : 0)];
        }
        if ($given) {
            $target = $this->refs[(string) $op['into']] ?? null;
            if ($target instanceof Node) {
                $target = $target->children ?? (count($target->columns) === 1 ? reset($target->columns) : null);
            }
        } else {
            $target = $kind === Node::LAYOUT ? $this->root : null;
        }
        if (!$target || $target->kind !== $kind) {
            throw AgentException::invalid('Das Ziel fehlt oder passt nicht. Felder brauchen eine Spalte wie „0.main“, Zeilen einen Repeater wie „0.main.2“.');
        }

        return [$target, ($op['position'] ?? 'end') === 'start' ? 0 : count($target->items)];
    }

    private function node(mixed $ref): Node
    {
        $node = is_scalar($ref) ? ($this->refs[(string) $ref] ?? null) : null;
        for ($top = $node instanceof Node ? $node : null; $top && $top->up(); $top = $top->up()) {
            if ($top->type !== Node::CELL && !$top->parent) {
                break;
            }
        }
        if (!$top || $top->parent !== $this->root) {
            throw new AgentException(AgentException::NOT_FOUND, 'Den Block „' . (is_scalar($ref) ? $ref : '') . '“ gibt es nicht (mehr). Lies die Ressource neu.');
        }

        return $node;
    }

    private function setValue(Node $node, mixed $value): void
    {
        if ($node->type === Node::LAYOUT) {
            throw AgentException::invalid('Layouts haben keinen Wert. Ändere die Felder darin oder nutze settings.');
        }
        if ($node->type === Node::ROW) {
            if (!is_array($value) || !$value) {
                throw AgentException::invalid('Eine Zeile braucht ein Objekt mit den Schlüsseln der Unterfelder.');
            }
            foreach ($value as $key => $item) {
                $this->setValue($this->cell($node, (string) $key), $item);
            }

            return;
        }
        $field = $this->fieldDefinition($node);
        if ($field['input'] === 'repeater') {
            $previous = $node->children;
            $node->children = new NodeList(Node::ROW, $node);
            $rows = $value['rows'] ?? $value;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw AgentException::invalid('„' . $field['name'] . '“ erwartet {"rows": [...]}.');
            }
            $node->data->rows = [];
            foreach ($rows as $row) {
                $node->children->add($this->newRow($node, (array) $row, $previous));
            }

            return;
        }
        if ($field['input'] === 'layout') {
            $layouts = $value['layouts'] ?? $value;
            if (!is_array($layouts) || !array_is_list($layouts)) {
                throw AgentException::invalid('„' . $field['name'] . '“ erwartet {"layouts": [...]}.');
            }
            $node->children = new NodeList(Node::LAYOUT, $node);
            $node->data->child_layouts = [];
            foreach ($layouts as $layout) {
                $node->children->add($this->newLayout((array) $layout, $field['id']));
            }

            return;
        }
        $node->data = $this->values->build($field, $value, $node->data);
    }

    private function newLayout(array $given, int $parentField = 0): Node
    {
        $id = (int) ($given['layout'] ?? $given['id'] ?? 0);
        $layout = $this->catalog->layout($id);
        $allowed = $this->catalog->allowedLayouts($this->resource);
        if (!$layout || !in_array($id, $allowed, true)) {
            throw AgentException::invalid('Das Layout ' . $id . ' ist auf dieser Seite nicht verfügbar.', ['allowed' => $allowed]);
        }
        if ($layout['only_nested'] && !$parentField) {
            throw AgentException::invalid('„' . $layout['name'] . '“ ist nur innerhalb eines Layout-Felds möglich.');
        }
        $node = new Node(Node::LAYOUT, (object) [
            'layout' => $id,
            'content' => new \stdClass(),
            'settings' => $this->values->settings($layout['settings'], $given['settings'] ?? [], [], $layout['name']),
            'parent' => $parentField,
            'title' => trim(strip_tags((string) ($given['title'] ?? ''))),
        ]);
        foreach ($layout['columns'] as $column) {
            $node->columns[$column] = new NodeList(Node::FIELD, $node, $column);
        }
        foreach ((array) ($given['columns'] ?? $given['content'] ?? []) as $column => $fields) {
            if (!isset($node->columns[$column])) {
                throw AgentException::invalid('„' . $layout['name'] . '“ hat keine Spalte „' . $column . '“.', ['allowed' => $layout['columns']]);
            }
            foreach ((array) $fields as $field) {
                $node->columns[$column]->add($this->newField((array) $field, $node));
            }
        }

        return $node;
    }

    private function newField(array $given, ?Node $layout): Node
    {
        $id = (int) ($given['field'] ?? $given['id'] ?? 0);
        $field = $this->catalog->field($id);
        if (!$field) {
            throw AgentException::invalid('Das Feld ' . $id . ' gibt es nicht. list_blocks zeigt die verfügbaren Felder.');
        }
        $this->checkFieldAllowed($field, $layout);
        $node = new Node(Node::FIELD, new \stdClass());
        $this->emptyValue($node, $field);
        $node->data->field = $id;
        $node->data->settings = $this->values->settings($field['settings'], $given['settings'] ?? [], [], $field['name']);
        $this->fill($node, $field, $given);

        return $node;
    }

    private function newRow(?Node $repeater, array $given, ?NodeList $previous = null): Node
    {
        $subfields = $repeater ? $this->catalog->subfields($this->fieldDefinition($repeater)['id']) : [];
        if (!$subfields) {
            throw AgentException::invalid('Dieser Repeater hat keine Unterfelder.');
        }
        if (is_array($given['values'] ?? null) && !isset($subfields['values'])) {
            $given = $given['values']; // so liefert get_resource die Zeilen
        }
        if ($unknown = array_diff(array_keys($given), array_keys($subfields))) {
            throw AgentException::invalid('Unbekannte Unterfelder: ' . implode(', ', $unknown) . '.', ['allowed' => array_keys($subfields)]);
        }
        $row = new Node(Node::ROW, new \stdClass());
        foreach ($subfields as $key => $field) {
            $cell = new Node(Node::CELL, new \stdClass());
            $cell->row = $row;
            $row->cells[$key] = $cell;
            $this->cellFields[spl_object_id($cell)] = $field;
            $this->cells[] = $cell;
            $old = $previous ? $this->sameImage($previous, $key, $given[$key] ?? null) : null;
            if ($old) {
                $cell->data = clone $old;
            } else {
                $this->emptyValue($cell, $field);
            }
            $this->fill($cell, $field, array_key_exists($key, $given) ? ['value' => $given[$key]] : []);
            $row->data->{$key} = null; // Platz halten, export() setzt den Wert ein
        }

        return $row;
    }

    /** @var array<int, array> Felddefinition je Unterfeld-Knoten */
    private array $cellFields = [];
    /** @var Node[] hält die Knoten fest, damit spl_object_id eindeutig bleibt */
    private array $cells = [];

    /** Wird ein Repeater ersetzt, behalten Bilder mit gleicher Adresse ihre Zuschnitte. */
    private function sameImage(NodeList $rows, string $key, mixed $value): ?\stdClass
    {
        $url = is_array($value) ? ($value['url'] ?? '') : $value;
        foreach (is_string($url) && $url !== '' ? $rows->items : [] as $row) {
            $data = ($row->cells[$key] ?? null)?->data;
            if ($data && isset($data->crops) && ($data->url ?? '') === $url) {
                return $data;
            }
        }

        return null;
    }

    private function emptyValue(Node $node, array $field): void
    {
        if ($field['input'] === 'repeater') {
            $node->data->rows = [];
            $node->children = new NodeList(Node::ROW, $node);
        } elseif ($field['input'] === 'layout') {
            $node->data->child_layouts = [];
            $node->children = new NodeList(Node::LAYOUT, $node);
        }
    }

    private function fill(Node $node, array $field, array $given): void
    {
        if (array_key_exists('value', $given)) {
            $this->setValue($node, $given['value']);
        } elseif (!$node->children && !in_array($field['input'], Catalog::READ_ONLY, true)) {
            $default = (string) ($field['properties']['default_value'] ?? '');
            $options = $this->catalog->dropdownOptions($field);
            $empty = match ($field['input']) {
                'gallery' => ['images' => []], 'file' => ['files' => []], 'list', 'ordered_list' => ['items' => []],
                'table' => ['rows' => []], 'chunk', 'multi_select' => [], 'checkbox' => false, 'image', 'image_with_title' => ['url' => ''],
                'dropdown' => $options ? (isset($options[$default]) ? $default : (string) array_key_first($options)) : $default,
                default => '',
            };
            $node->data = $this->values->build($field, $empty, $node->data);
        } elseif (in_array($field['input'], Catalog::READ_ONLY, true) && $node->type === Node::FIELD) {
            $this->values->build($field, null);
        }
    }

    private function checkFieldAllowed(array $field, ?Node $layout): void
    {
        $layoutId = (int) ($layout?->data->layout ?? 0);
        if (!$this->catalog->fieldAllowed($field, $layoutId, $this->resource)) {
            throw AgentException::invalid('Das Feld „' . $field['name'] . '“ (' . $field['id'] . ') ist in diesem Layout nicht erlaubt.', ['allowed_layouts' => $this->catalog->layoutsFor($field, $this->resource)]);
        }
    }

    private function cell(Node $row, string $key): Node
    {
        if (!isset($row->cells[$key])) {
            $field = $this->catalog->subfields($this->fieldDefinition($row->parent->owner)['id'])[$key] ?? null;
            if (!$field) {
                throw AgentException::invalid('Das Unterfeld „' . $key . '“ gibt es nicht.');
            }
            // später ergänztes Unterfeld, das in älteren Zeilen noch fehlt
            $cell = new Node(Node::CELL, new \stdClass());
            $cell->row = $row;
            $this->emptyValue($cell, $field);
            $row->cells[$key] = $cell;
            $row->data->{$key} = null;
            $this->cellFields[spl_object_id($cell)] = $field;
            $this->cells[] = $cell;
        }

        return $row->cells[$key];
    }

    private function fieldDefinition(Node $node): array
    {
        $field = $node->type === Node::CELL
            ? ($this->cellFields[spl_object_id($node)] ?? null)
            : $this->catalog->field((int) ($node->data->field ?? 0));
        if (!$field) {
            throw new AgentException(AgentException::DENIED, 'Dieses Feld ist in ContentBlocks nicht mehr eingerichtet und bleibt unverändert.');
        }

        return $field;
    }

    private function settingDefinitions(Node $node): array
    {
        $definitions = match ($node->type) {
            Node::LAYOUT => $this->catalog->layout((int) ($node->data->layout ?? 0))['settings'] ?? [],
            Node::FIELD => $this->fieldDefinition($node)['settings'],
            default => [],
        };
        if (!$definitions) {
            throw AgentException::invalid('„' . $this->name($node) . '“ hat keine Einstellungen.');
        }

        return $definitions;
    }

    /** Regeln, die erst am fertigen Stand geprüft werden können. Altbestand zählt nur, wenn er verändert wurde. */
    private function validate(): void
    {
        foreach ($this->counts() as $key => $count) {
            [$kind, $id] = explode(':', $key);
            $definition = $kind === 'layout' ? $this->catalog->layout((int) $id) : $this->catalog->field((int) $id);
            $perLayout = $kind === 'perLayout';
            $max = $definition[$perLayout ? 'times_per_layout' : 'times_per_page'] ?? 0;
            if ($max > 0 && $count > $max && $count > ($this->initialCounts[$key] ?? 0)) {
                throw AgentException::invalid('„' . $definition['name'] . '“ darf höchstens ' . $max . '-mal ' . ($perLayout ? 'in einem Layout' : 'auf einer Seite') . ' stehen. Es wurde nichts gespeichert.');
            }
        }
        $this->validateRows($this->root);
    }

    /** Wie oft Layouts und Felder vorkommen. @return array<string, int> */
    private function counts(): array
    {
        $counts = [];
        $walk = static function (NodeList $list) use (&$walk, &$counts): void {
            foreach ($list->items as $node) {
                if ($node->type === Node::LAYOUT) {
                    $key = 'layout:' . (int) ($node->data->layout ?? 0);
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $inLayout = [];
                    foreach ($node->columns as $column) {
                        foreach ($column->items as $field) {
                            $id = (int) ($field->data->field ?? 0);
                            $counts['field:' . $id] = ($counts['field:' . $id] ?? 0) + 1;
                            $inLayout[$id] = ($inLayout[$id] ?? 0) + 1;
                        }
                        $walk($column);
                    }
                    foreach ($inLayout as $id => $count) {
                        $counts['perLayout:' . $id] = max($counts['perLayout:' . $id] ?? 0, $count);
                    }
                } elseif ($node->children?->kind === Node::LAYOUT) {
                    $walk($node->children);
                }
            }
        };
        $walk($this->root);

        return $counts;
    }

    /** @var array<string, int> */
    private array $initialCounts = [];
    /** @var array<int, int> Zeilenzahl beim Einlesen */
    private array $initialRows = [];

    private function validateRows(NodeList $list): void
    {
        foreach ($list->items as $node) {
            foreach ([...array_values($node->columns), ...array_filter([$node->children])] as $sub) {
                $this->validateRows($sub);
            }
            foreach ($node->cells as $cell) {
                if ($cell->children) {
                    $this->checkRowCount($cell);
                    $this->validateRows($cell->children);
                }
            }
            if ($node->type === Node::FIELD && $node->children) {
                $this->checkRowCount($node);
            }
        }
    }

    private function checkRowCount(Node $node): void
    {
        if ($node->children->kind !== Node::ROW) {
            return;
        }
        $count = count($node->children->items);
        if ($count === ($this->initialRows[spl_object_id($node)] ?? -1)) {
            return;
        }
        $field = $this->fieldDefinition($node);
        $min = (int) ($field['properties']['min_items'] ?? 0);
        $max = (int) ($field['properties']['max_items'] ?? 0);
        if (($max > 0 && $count > $max) || ($min > 0 && $count < $min)) {
            throw AgentException::invalid('„' . $field['name'] . '“ hat ' . $count . ' Einträge, erlaubt sind ' . ($min ?: 0) . ' bis ' . ($max ?: 'beliebig viele') . '. Es wurde nichts gespeichert.');
        }
    }

    // --- Einlesen -----------------------------------------------------------------------------

    private function parseLayouts(array $items, ?Node $owner): NodeList
    {
        $list = new NodeList(Node::LAYOUT, $owner);
        foreach ($items as $item) {
            if (!$item instanceof \stdClass) {
                throw new AgentException(AgentException::FAILED, 'Die gespeicherten Blöcke dieser Ressource sind beschädigt.');
            }
            $node = new Node(Node::LAYOUT, $item);
            foreach ((array) ($item->content ?? []) as $column => $fields) {
                $columnList = new NodeList(Node::FIELD, $node, (string) $column);
                foreach ((array) $fields as $field) {
                    $child = new Node(Node::FIELD, $field);
                    $this->parseChildren($child, $this->catalog->field((int) ($field->field ?? 0)));
                    $columnList->add($child);
                }
                $node->columns[$column] = $columnList;
            }
            $list->add($node);
        }

        return $list;
    }

    private function parseChildren(Node $node, ?array $field): void
    {
        $input = $field['input'] ?? '';
        if ($input === 'layout' && is_array($node->data->child_layouts ?? null)) {
            $node->children = $this->parseLayouts($node->data->child_layouts, $node);
        }
        if ($input !== 'repeater' || !is_array($node->data->rows ?? null)) {
            if ($input === 'repeater' || $input === 'layout') {
                $node->children ??= new NodeList($input === 'repeater' ? Node::ROW : Node::LAYOUT, $node);
            }

            return;
        }
        $node->children = new NodeList(Node::ROW, $node);
        $subfields = $this->catalog->subfields($field['id']);
        foreach ($node->data->rows as $data) {
            $row = new Node(Node::ROW, is_object($data) ? $data : new \stdClass());
            foreach (get_object_vars($row->data) as $key => $value) {
                if (isset($subfields[$key]) && $value instanceof \stdClass) {
                    $cell = new Node(Node::CELL, $value);
                    $cell->row = $row;
                    $this->cellFields[spl_object_id($cell)] = $subfields[$key];
                    $this->cells[] = $cell;
                    $this->parseChildren($cell, $subfields[$key]);
                    $row->cells[$key] = $cell;
                }
            }
            $node->children->add($row);
        }
        $this->initialRows[spl_object_id($node)] = count($node->children->items);
    }

    private function index(NodeList $list, string $prefix): void
    {
        foreach ($list->items as $i => $node) {
            $this->indexNode($node, $prefix . $i);
        }
    }

    private function indexNode(Node $node, string $ref): void
    {
        $node->ref = $ref;
        $this->refs[$ref] = $node;
        foreach ($node->columns as $name => $column) {
            $column->ref = $ref . '.' . $name;
            $this->refs[$column->ref] = $column;
            $this->index($column, $column->ref . '.');
        }
        foreach ($node->cells as $key => $cell) {
            $this->indexNode($cell, $ref . '.' . $key);
        }
        if ($node->children) {
            $this->index($node->children, $ref . ($node->children->kind === Node::ROW ? '#' : '/'));
        }
    }

    // --- Ausgabe ------------------------------------------------------------------------------

    private function describeLayout(Node $node): array
    {
        $result = ['ref' => $node->ref, 'layout' => (int) ($node->data->layout ?? 0), 'name' => $this->name($node)];
        if (!empty($node->data->title)) {
            $result['title'] = $node->data->title;
        }
        if ((array) ($node->data->settings ?? [])) {
            $result['settings'] = $node->data->settings;
        }
        $result['columns'] = new \stdClass();
        foreach ($node->columns as $name => $list) {
            $result['columns']->{$name} = array_map(function (Node $field) {
                $definition = $this->catalog->field((int) ($field->data->field ?? 0));
                $item = ['ref' => $field->ref, 'field' => (int) ($field->data->field ?? 0), 'name' => $definition['name'] ?? 'unbekannt', 'type' => $definition['input'] ?? 'unbekannt'];
                if ((array) ($field->data->settings ?? [])) {
                    $item['settings'] = $field->data->settings;
                }
                $item['value'] = $definition ? $this->describeValue($field, $definition) : $field->data;

                return $item;
            }, $list->items);
        }

        return $result;
    }

    private function describeValue(Node $node, array $field): mixed
    {
        if ($node->children && $node->children->kind === Node::LAYOUT) {
            return ['layouts' => array_map(fn (Node $n) => $this->describeLayout($n), $node->children->items)];
        }
        if ($node->children) {
            return ['rows' => array_map(function (Node $row) {
                $result = ['ref' => $row->ref];
                foreach ($row->cells as $key => $cell) {
                    $result['values'][$key] = $this->describeValue($cell, $this->fieldDefinition($cell));
                }

                return $result;
            }, $node->children->items)];
        }

        return $this->values->simplify($field, $node->data);
    }

    private function name(Node $node): string
    {
        return match ($node->type) {
            Node::LAYOUT => $this->catalog->layout((int) ($node->data->layout ?? 0))['name'] ?? 'unbekannt',
            Node::FIELD => $this->catalog->field((int) ($node->data->field ?? 0))['name'] ?? 'unbekannt',
            Node::CELL => $this->fieldDefinition($node)['name'],
            Node::ROW => $node->parent?->owner ? $this->name($node->parent->owner) : 'Zeile',
        };
    }

    private function kindLabel(Node $node): string
    {
        return [Node::LAYOUT => 'Layout', Node::FIELD => 'Feld', Node::ROW => 'Zeile in', Node::CELL => 'Unterfeld'][$node->type];
    }
}
