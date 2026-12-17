<?php

namespace ContentAgent\ContentBlocks;

use ContentAgent\Support\Json;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;

/**
 * Layouts, Felder und Vorlagen, wie sie in dieser Installation eingerichtet sind.
 */
class Catalog
{
    /** Diese Felder führen Code aus oder zeigen ihn an: nur lesen. */
    public const READ_ONLY = ['snippet', 'code', 'chunk_selector'];

    /** @var array<int, array> Felder nach ID, mit aufbereiteten Eigenschaften */
    private array $fields = [];
    /** @var array<int, array> */
    private array $layouts = [];
    private bool $loaded = false;

    public function __construct(private modX $modx, private \ContentBlocks $cb)
    {
    }

    public function field(int $id): ?array
    {
        $this->load();

        return $this->fields[$id] ?? null;
    }

    public function layout(int $id): ?array
    {
        $this->load();

        return $this->layouts[$id] ?? null;
    }

    /** Unterfelder eines Repeaters nach Schlüssel. @return array<string, array> */
    public function subfields(int $fieldId): array
    {
        $this->load();
        $result = [];
        foreach ($this->fields as $field) {
            if ($field['parent'] === $fieldId && $field['key'] !== '') {
                $result[$field['key']] = $field;
            }
        }

        return $result;
    }

    /** Layouts, die in dieser Ressource eingefügt werden dürfen: direkt oder über eine Vorlage. */
    public function allowedLayouts(modResource $resource): array
    {
        $this->load();
        $ids = [];
        foreach ($this->layouts as $id => $layout) {
            if ($this->cb->isAvailable($layout['availability'], $resource)) {
                $ids[$id] = true;
            }
        }
        foreach ($this->templates($resource) as $template) {
            foreach (is_array($template['content']) ? $template['content'] : [] as $layout) {
                $ids[(int) ($layout->layout ?? 0)] = true;
            }
        }
        unset($ids[0]);

        return array_keys($ids);
    }

    /** Vorlagen, die der Redakteur in dieser Ressource auswählen könnte. */
    public function templates(modResource $resource): array
    {
        $result = [];
        $query = $this->modx->newQuery('cbTemplate');
        $query->sortby('sortorder');
        foreach ($this->modx->getIterator('cbTemplate', $query) as $template) {
            if (!$this->cb->isAvailable($template->get('availability'), $resource)) {
                continue;
            }
            try {
                $content = Json::decode((string) $template->get('content') ?: '[]');
            } catch (\JsonException) {
                continue;
            }
            $result[] = [
                'id' => (int) $template->get('id'),
                'name' => $this->label((string) $template->get('name')),
                'description' => $this->label((string) $template->get('description')),
                'content' => $content,
            ];
        }

        return $result;
    }

    public function fieldAllowed(array $field, int $layoutId, modResource $resource): bool
    {
        return $field['parent'] === 0
            && (!$field['layouts'] || in_array($layoutId, $field['layouts'], true))
            && $this->cb->isAvailable($field['availability'], $resource);
    }

    /** Layouts dieser Ressource, in denen ein Feld stehen darf. @return array<int, array{layout: int, name: string}> */
    public function layoutsFor(array $field, modResource $resource): array
    {
        $ids = array_filter($this->allowedLayouts($resource), fn (int $id) => isset($this->layouts[$id]) && $this->fieldAllowed($field, $id, $resource));

        return array_values(array_map(fn (int $id) => ['layout' => $id, 'name' => $this->layouts[$id]['name']], $ids));
    }

    /** Beschreibung für den Agenten. */
    public function describe(modResource $resource): array
    {
        $this->load();
        $allowed = $this->allowedLayouts($resource);
        $layouts = [];
        $used = [];
        foreach ($allowed as $id) {
            if (!$layout = $this->layouts[$id] ?? null) {
                continue;
            }
            $fieldIds = [];
            foreach ($this->fields as $fieldId => $field) {
                if ($this->fieldAllowed($field, $id, $resource)) {
                    $fieldIds[] = $fieldId;
                    $used[$fieldId] = true;
                }
            }
            $layouts[] = array_filter([
                'id' => $id,
                'name' => $layout['name'],
                'description' => $layout['description'],
                'columns' => $layout['columns'],
                'fields' => $fieldIds,
                'settings' => $this->describeSettings($layout['settings']),
                'times_per_page' => $layout['times_per_page'] ?: null,
                'only_nested' => $layout['only_nested'] ?: null,
            ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return [
            'layouts' => $layouts,
            'fields' => array_map(fn (int $id) => $this->describeField($this->fields[$id]), array_keys($used)),
            'templates' => array_map(static fn (array $t) => ['id' => $t['id'], 'name' => $t['name'], 'description' => $t['description'], 'content' => $t['content']], $this->templates($resource)),
        ];
    }

    public function describeField(array $field): array
    {
        $info = ['id' => $field['id'], 'name' => $field['name'], 'type' => $field['input'], 'value' => $this->valueHint($field)];
        if ($field['key'] !== '') {
            unset($info['id']);
            $info = ['key' => $field['key']] + $info;
        }
        if ($field['description'] !== '') {
            $info['description'] = $field['description'];
        }
        if (in_array($field['input'], self::READ_ONLY, true)) {
            $info['read_only'] = true;
        }
        if ($settings = $this->describeSettings($field['settings'])) {
            $info['settings'] = $settings;
        }
        if ($field['input'] === 'repeater') {
            $info['row'] = array_values(array_map(fn (array $sub) => $this->describeField($sub), $this->subfields($field['id'])));
            foreach (['min_items', 'max_items'] as $key) {
                if ((int) ($field['properties'][$key] ?? 0) > 0) {
                    $info[$key] = (int) $field['properties'][$key];
                }
            }
        }
        foreach (['times_per_layout', 'times_per_page'] as $key) {
            if ($field[$key] > 0) {
                $info[$key] = $field[$key];
            }
        }
        if ($crops = Crops::definitions($field)) {
            $info['crops'] = $crops;
        }
        if ($field['key'] !== '' && in_array($field['input'], Crops::INPUTS, true)) {
            $info['upload_field'] = $field['id'];
        }
        if ($missing = $this->undefinedCrops($field)) {
            $info['warning'] = 'Das Template nutzt Zuschnitte, die das Feld nicht definiert: ' . implode(', ', $missing)
                . '. Das Bild wird dort leer ausgegeben, bis ein Admin das Feld korrigiert.';
        }
        if ($options = $this->dropdownOptions($field)) {
            $info['options'] = (object) $options;
        }

        return $info;
    }

    /** Zuschnitte, die das Template ausgibt, aber nicht in den Feld-Eigenschaften stehen. */
    public function undefinedCrops(array $field): array
    {
        if (!in_array($field['input'], Crops::INPUTS, true)) {
            return [];
        }
        preg_match_all('/\[\[\+crops\.([a-z0-9_\-]+)\./i', $field['template'], $m);

        return array_values(array_diff(array_unique($m[1]), array_keys(Crops::definitions($field))));
    }

    /** Feste Auswahlwerte eines Dropdowns; leer, wenn sie dynamisch erzeugt werden. @return array<string, string> */
    public function dropdownOptions(array $field): array
    {
        if ($field['input'] !== 'dropdown' && $field['input'] !== 'multi_select') {
            return [];
        }

        return self::parseOptions((string) ($field['properties']['options'] ?? ''));
    }

    public static function parseOptions(string $raw): array
    {
        if (str_contains($raw, '[[') || preg_match('/^\s*@/', $raw)) {
            return [];
        }
        $options = [];
        foreach (preg_split('/\R|\|\|/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line === '-' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_contains($line, '==')) {
                [$value, $label] = explode('==', $line, 2);
            } elseif (str_contains($line, '=')) {
                [$label, $value] = explode('=', $line, 2); // alte Schreibweise von ContentBlocks
            } else {
                $value = $label = $line;
            }
            $options[$value] = $label;
        }

        return $options;
    }

    private function describeSettings(array $settings): array
    {
        $result = [];
        foreach ($settings as $setting) {
            $item = ['key' => $setting['reference'], 'title' => $this->label((string) ($setting['title'] ?? '')), 'type' => $setting['fieldtype'] ?? 'textfield', 'default' => $setting['default_value'] ?? ''];
            if ($options = self::parseOptions((string) ($setting['fieldoptions'] ?? ''))) {
                $item['options'] = (object) $options;
            }
            $result[] = $item;
        }

        return $result;
    }

    private function valueHint(array $field): string
    {
        return match ($field['input']) {
            'repeater' => 'Objekt {"rows": [{Schlüssel: Wert}]}',
            'layout' => 'Objekt {"layouts": [Layout]}',
            'image' => 'Objekt {"url", "focus": {"x": 0-1, "y": 0-1}}',
            'image_with_title' => 'Objekt {"url", "title" (Alt-Text), "focus": {"x": 0-1, "y": 0-1}}',
            'gallery' => 'Objekt {"images": [{"url", "title", "description", "link"}]}',
            'file' => 'Objekt {"files": [{"url", "title"}]}',
            'link' => 'Text: Ressourcen-ID, URL, E-Mail oder Anker',
            'list', 'ordered_list' => 'Objekt {"items": ["Text" oder {"value", "items"}]}',
            'table' => 'Objekt {"rows": [["Zelle"]]}',
            'heading' => 'Objekt {"value", "level"}',
            'quote' => 'Objekt {"value", "cite"}',
            'checkbox' => 'true oder false',
            'multi_select' => 'Liste von Werten',
            'chunk' => 'Objekt mit den Eigenschaften des Chunks',
            'hr' => 'kein Wert nötig',
            'video' => 'Text: Adresse oder ID eines YouTube-Videos',
            'textarea', 'textfield', 'dropdown', 'color_picker' => 'Text',
            'snippet', 'code', 'chunk_selector' => 'nur lesbar',
            default => 'HTML',
        };
    }

    private function label(string $text): string
    {
        $translated = $text !== '' ? $this->modx->lexicon($text) : '';

        return $translated ?: $text;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        $this->cb->loadInputs();
        $query = $this->modx->newQuery('cbField');
        $query->sortby('sortorder');
        foreach ($this->modx->getCollection('cbField', $query) as $field) {
            $id = (int) $field->get('id');
            $this->fields[$id] = [
                'id' => $id,
                'parent' => (int) $field->get('parent'),
                'key' => (string) (Json::config($field->_fields['parent_properties'] ?? '')['key'] ?? ''),
                'input' => (string) $field->_fields['input'],
                'name' => $this->label((string) $field->_fields['name']),
                'description' => $this->label((string) ($field->_fields['description'] ?? '')),
                'template' => (string) ($field->_fields['template'] ?? ''),
                'properties' => Json::config($field->_fields['properties'] ?? ''),
                'settings' => self::withReference(Json::config($field->_fields['settings'] ?? '')),
                'availability' => (string) ($field->_fields['availability'] ?? ''),
                'times_per_layout' => (int) ($field->_fields['times_per_layout'] ?? 0),
                'times_per_page' => (int) ($field->_fields['times_per_page'] ?? 0),
                'layouts' => array_values(array_filter(array_map('intval', explode(',', (string) ($field->_fields['layouts'] ?? ''))))),
            ];
        }
        $query = $this->modx->newQuery('cbLayout');
        $query->sortby('sortorder');
        foreach ($this->modx->getCollection('cbLayout', $query) as $layout) {
            $this->layouts[(int) $layout->get('id')] = [
                'id' => (int) $layout->get('id'),
                'name' => $this->label((string) $layout->_fields['name']),
                'description' => $this->label((string) ($layout->_fields['description'] ?? '')),
                'columns' => array_column(Json::config($layout->_fields['columns'] ?? ''), 'reference'),
                'settings' => self::withReference(Json::config($layout->_fields['settings'] ?? '')),
                'availability' => (string) ($layout->_fields['availability'] ?? ''),
                'times_per_page' => (int) ($layout->_fields['times_per_page'] ?? 0),
                'only_nested' => (bool) ($layout->_fields['layout_only_nested'] ?? false),
            ];
        }
    }

    private static function withReference(array $settings): array
    {
        return array_values(array_filter($settings, static fn ($s) => is_array($s) && ($s['reference'] ?? '') !== ''));
    }
}
