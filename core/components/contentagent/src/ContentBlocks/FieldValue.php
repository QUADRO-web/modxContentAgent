<?php

namespace ContentAgent\ContentBlocks;

use ContentAgent\AgentException;
use ContentAgent\Media\Library;
use ContentAgent\Security\Html;

/**
 * Übersetzt einzelne Feldwerte zwischen dem Format für Agenten und dem, was ContentBlocks speichert.
 * Repeater und verschachtelte Layouts behandelt Document.
 */
class FieldValue
{
    /** @var string[] Hinweise für den Agenten, z. B. zu kleine Bilder */
    public array $warnings = [];

    public function __construct(
        private Catalog $catalog,
        private Html $html,
        private Library $library,
        private Crops $crops,
        private int $resourceId = 0,
    ) {
    }

    public function setResourceId(int $id): void
    {
        $this->resourceId = $id;
    }

    /** Gespeicherte Daten → vereinfachter Wert. */
    public function simplify(array $field, \stdClass $data): mixed
    {
        switch ($field['input']) {
            case 'link':
                return (string) ($data->link ?? '');
            case 'heading':
                return ['value' => $data->value ?? '', 'level' => $data->level ?? ''];
            case 'quote':
                return ['value' => $data->value ?? '', 'cite' => $data->cite ?? ''];
            case 'checkbox':
                return !empty($data->value);
            case 'image':
            case 'image_with_title':
                return array_filter([
                    'url' => $data->url ?? '',
                    'title' => $data->title ?? null,
                    'width' => (int) ($data->width ?? 0) ?: null,
                    'height' => (int) ($data->height ?? 0) ?: null,
                    'crops' => array_map(static fn ($c) => $c->url ?? '', (array) ($data->crops ?? [])) ?: null,
                ], static fn ($v) => $v !== null);
            case 'gallery':
                return ['images' => $data->images ?? []];
            case 'file':
                return ['files' => $data->files ?? []];
            case 'list':
            case 'ordered_list':
                return ['items' => $data->items ?? []];
            case 'table':
                return ['rows' => $data->value ?? []];
            case 'chunk':
                return $data->chunk_properties ?? new \stdClass();
            case 'hr':
                return null;
            case 'snippet':
            case 'code':
            case 'chunk_selector':
                $copy = clone $data;
                unset($copy->field, $copy->settings, $copy->fieldId);

                return $copy;
            default:
                return $data->value ?? '';
        }
    }

    /**
     * Wert vom Agenten → Daten für ContentBlocks. Angaben, die der Agent nicht kennt, bleiben aus $old erhalten.
     */
    public function build(array $field, mixed $value, ?\stdClass $old = null): \stdClass
    {
        $name = $field['name'];
        if (in_array($field['input'], Catalog::READ_ONLY, true)) {
            throw new AgentException(AgentException::DENIED, 'Das Feld „' . $name . '“ (' . $field['input'] . ') ist nur im Manager änderbar.');
        }
        $data = $old ? clone $old : new \stdClass();
        $value = self::toArrays($value);

        switch ($field['input']) {
            case 'link':
                $link = $this->html->link(self::string($value['link'] ?? $value, $name), (string) ($old->link ?? ''));
                $data->link = $link;
                $data->linkType = is_numeric($link) ? 'resource' : (filter_var($link, FILTER_VALIDATE_EMAIL) ? 'email' : 'link');
                break;
            case 'heading':
                $given = is_array($value) ? $value : ['value' => $value];
                $data->value = $this->html->text(self::string($given['value'] ?? $old->value ?? '', $name), (string) ($old->value ?? ''));
                $level = self::string($given['level'] ?? $old->level ?? $field['properties']['default_level'] ?? 'h2', $name);
                if (!preg_match('/^[a-z][a-z0-9]{0,9}$/', $level)) {
                    throw AgentException::invalid('Ungültige Überschriften-Ebene in „' . $name . '“.');
                }
                $data->level = $level;
                break;
            case 'quote':
                $given = is_array($value) ? $value : ['value' => $value];
                foreach (['value', 'cite'] as $key) {
                    $data->{$key} = $this->html->text(self::string($given[$key] ?? $old->{$key} ?? '', $name), (string) ($old->{$key} ?? ''));
                }
                break;
            case 'textfield':
            case 'textarea':
            case 'color_picker':
                $data->value = $this->html->text(self::string($value['value'] ?? $value, $name), (string) ($old->value ?? ''));
                break;
            case 'video':
                $video = trim(self::string($value['value'] ?? $value, $name));
                $data->value = $video === ($old->value ?? null) ? $video : self::videoId($video, $name);
                break;
            case 'dropdown':
                $selected = self::string($value['value'] ?? $value, $name);
                $options = $this->catalog->dropdownOptions($field);
                if ($options && !array_key_exists($selected, $options)) {
                    throw AgentException::invalid('„' . $selected . '“ ist in „' . $name . '“ nicht möglich.', ['allowed' => array_map('strval', array_keys($options))]);
                }
                $data->value = $this->html->text($selected, (string) ($old->value ?? ''));
                $data->display = $options[$selected] ?? $selected;
                break;
            case 'multi_select':
                $list = array_values(array_map(fn ($v) => self::string($v, $name), is_array($value['value'] ?? $value) ? ($value['value'] ?? $value) : [$value]));
                $options = $this->catalog->dropdownOptions($field);
                foreach ($list as $item) {
                    if ($options && !array_key_exists($item, $options)) {
                        throw AgentException::invalid('„' . $item . '“ ist in „' . $name . '“ nicht möglich.', ['allowed' => array_map('strval', array_keys($options))]);
                    }
                    $this->html->text($item);
                }
                $data->value = $list;
                break;
            case 'checkbox':
                $checked = filter_var(is_array($value) ? ($value['value'] ?? false) : $value, FILTER_VALIDATE_BOOL);
                $data->value = $checked ? '1' : '';
                $data->checked = $checked ? 'checked="checked"' : '';
                break;
            case 'hr':
                $data->value = 1;
                break;
            case 'list':
            case 'ordered_list':
                $data->items = $this->listItems($value['items'] ?? $value, $name, self::flatText($old->items ?? []));
                break;
            case 'table':
                $data->value = $this->tableRows($value['rows'] ?? $value['value'] ?? $value, $name, self::flatText($old->value ?? []));
                break;
            case 'image':
            case 'image_with_title':
                $this->image($field, $data, is_array($value) ? $value : ['url' => self::string($value, $name)], $old);
                break;
            case 'gallery':
                $this->gallery($field, $data, $value['images'] ?? $value, $old);
                break;
            case 'file':
                $this->files($field, $data, $value['files'] ?? $value, $old);
                break;
            case 'chunk':
                $properties = new \stdClass();
                foreach ((array) ($old->chunk_properties ?? []) as $key => $item) {
                    $properties->{$key} = $item;
                }
                foreach (is_array($value) ? $value : [] as $key => $item) {
                    $properties->{$key} = $this->html->text(self::string($item, $name), (string) ($old->chunk_properties->{$key} ?? ''));
                }
                $data->chunk_properties = $properties;
                break;
            default: // richtext, redactor und Rich-Text-Felder anderer Editoren
                if ($old && !is_string($old->value ?? '')) {
                    throw new AgentException(AgentException::DENIED, 'Das Feld „' . $name . '“ (' . $field['input'] . ') ist nur im Manager änderbar.');
                }
                $before = (string) ($old->value ?? '');
                $given = self::string($value['value'] ?? $value, $name);
                $data->value = $given === $before ? $before : $this->html->rich($given, $before);
                if (mb_strlen(strip_tags($given)) > 0 && trim(strip_tags($data->value)) === '' && trim(strip_tags($given)) !== '') {
                    $this->warnings[] = 'Der Inhalt von „' . $name . '“ wurde beim Bereinigen vollständig entfernt.';
                }
        }

        return $data;
    }

    /** Einstellungen eines Layouts oder Felds: nur bekannte Schlüssel und erlaubte Werte. */
    public function settings(array $definitions, mixed $given, mixed $old, string $name): \stdClass
    {
        $result = new \stdClass();
        foreach ((array) $old as $key => $value) {
            $result->{$key} = $value;
        }
        $known = array_column($definitions, null, 'reference');
        foreach ($definitions as $definition) {
            if (!property_exists($result, $definition['reference'])) {
                $result->{$definition['reference']} = $definition['default_value'] ?? '';
            }
        }
        foreach (self::toArrays($given) ?: [] as $key => $value) {
            if (!isset($known[$key])) {
                throw AgentException::invalid('„' . $name . '“ hat keine Einstellung „' . $key . '“.', ['allowed' => array_keys($known)]);
            }
            $value = self::string($value, $name . '.' . $key);
            $before = (string) ($result->{$key} ?? '');
            $type = $known[$key]['fieldtype'] ?? 'textfield';
            $options = in_array($type, ['select', 'radio'], true) ? Catalog::parseOptions((string) ($known[$key]['fieldoptions'] ?? '')) : [];
            if ($options && !array_key_exists($value, $options)) {
                throw AgentException::invalid('„' . $value . '“ ist für „' . $name . '.' . $key . '“ nicht möglich.', ['allowed' => array_map('strval', array_keys($options))]);
            }
            $result->{$key} = $type === 'link' ? $this->html->link($value, $before) : $this->html->text($value, $before);
        }

        return $result;
    }

    private function image(array $field, \stdClass $data, array $given, ?\stdClass $old): void
    {
        $url = self::string($given['url'] ?? $old->url ?? '', $field['name']);
        if (array_key_exists('title', $given) || $field['input'] === 'image_with_title') {
            $title = self::string($given['title'] ?? $old->title ?? '', $field['name']);
            $data->title = $this->html->text($title, (string) ($old->title ?? ''));
        }
        if ($url === '') {
            foreach (['url', 'size', 'width', 'height', 'extension', 'source'] as $key) {
                $data->{$key} = '';
            }
            $data->crops = new \stdClass();

            return;
        }
        $sameImage = $old && ($old->url ?? '') === $url;
        if ($sameImage && !isset($given['focus']) && Crops::complete($field, $old->crops ?? [])) {
            return; // Bild und Zuschnitte unverändert, auch von Hand gesetzte bleiben
        }
        $allowed = array_filter(array_map('trim', explode(',', strtolower((string) ($field['properties']['file_types'] ?? '')))));
        $sourceId = (int) ($given['source'] ?? ($sameImage ? ($old->source ?? 0) : 0)) ?: $this->library->sourceIdFor($field);
        $image = $this->library->image($url, $sourceId);
        if ($allowed && !in_array($image->extension, $allowed, true)) {
            throw AgentException::invalid('„' . $field['name'] . '“ erlaubt nur ' . implode(', ', $allowed) . '.');
        }
        $data->url = $image->url;
        $data->size = (string) $image->size;
        $data->width = (string) $image->width;
        $data->height = (string) $image->height;
        $data->extension = $image->extension;
        $data->source = (string) $image->sourceId;
        $data->crops = $this->crops->create($field, $image, self::focus($given['focus'] ?? null), $this->resourceId, $this->warnings);
        if ($missing = $this->catalog->undefinedCrops($field)) {
            $this->warnings[] = 'Das Feld „' . $field['name'] . '“ (ID ' . $field['id'] . ') gibt den Zuschnitt ' . implode(', ', $missing) . ' aus, definiert ihn aber nicht. Das Bild bleibt auf der Website leer, bis ein Admin das Feld korrigiert.';
        }
    }

    private function gallery(array $field, \stdClass $data, mixed $images, ?\stdClass $old): void
    {
        $before = [];
        foreach ((array) ($old->images ?? []) as $item) {
            $before[$item->url ?? ''] = $item;
        }
        $data->images = [];
        foreach (self::list($images, $field['name']) as $given) {
            $given = is_array($given) ? $given : ['url' => $given];
            $previous = $before[$given['url'] ?? ''] ?? null;
            $item = $previous ? clone $previous : new \stdClass();
            if (!$previous || isset($given['focus'])) {
                $image = $this->library->image(self::string($given['url'] ?? '', $field['name']), $this->library->sourceIdFor($field));
                $item->url = $image->url;
                $item->size = (string) $image->size;
                $item->width = (string) $image->width;
                $item->height = (string) $image->height;
                $item->extension = $image->extension;
                if (Crops::definitions($field)) {
                    $item->crops = $this->crops->create($field, $image, self::focus($given['focus'] ?? null), $this->resourceId, $this->warnings);
                }
            }
            foreach (['title', 'description'] as $key) {
                $item->{$key} = $this->html->text(self::string($given[$key] ?? $previous->{$key} ?? '', $field['name']), (string) ($previous->{$key} ?? ''));
            }
            $item->link = $this->html->link(self::string($given['link'] ?? $previous->link ?? '', $field['name']), (string) ($previous->link ?? ''));
            $item->linkType = is_numeric($item->link) ? 'resource' : (filter_var($item->link, FILTER_VALIDATE_EMAIL) ? 'email' : 'link');
            $data->images[] = $item;
        }
    }

    private function files(array $field, \stdClass $data, mixed $files, ?\stdClass $old): void
    {
        $before = [];
        foreach ((array) ($old->files ?? []) as $item) {
            $before[$item->url ?? ''] = $item;
        }
        $data->files = [];
        foreach (self::list($files, $field['name']) as $given) {
            $given = is_array($given) ? $given : ['url' => $given];
            if (!$previous = $before[$given['url'] ?? ''] ?? null) {
                throw AgentException::invalid('In „' . $field['name'] . '“ lassen sich nur vorhandene Dateien umbenennen, sortieren oder entfernen. Neue Dateien bitte im Manager hochladen.');
            }
            $item = clone $previous;
            $item->title = $this->html->text(self::string($given['title'] ?? $previous->title ?? '', $field['name']), (string) ($previous->title ?? ''));
            $data->files[] = $item;
        }
    }

    private function listItems(mixed $items, string $name, string $old, int $depth = 0): array
    {
        if ($depth > 5) {
            throw AgentException::invalid('Die Liste in „' . $name . '“ ist zu tief verschachtelt.');
        }
        $result = [];
        foreach (self::list($items, $name) as $item) {
            $item = is_array($item) ? $item : ['value' => $item];
            $result[] = (object) [
                'value' => $this->html->text(self::string($item['value'] ?? '', $name), str_contains($item['value'] ?? '', '[[') ? $old : ''),
                'items' => $this->listItems($item['items'] ?? [], $name, $old, $depth + 1),
            ];
        }

        return $result;
    }

    private function tableRows(mixed $rows, string $name, string $old): array
    {
        $result = [];
        foreach (self::list($rows, $name) as $row) {
            $result[] = array_map(fn ($cell) => $this->html->text(self::string($cell ?? '', $name), str_contains((string) $cell, '[[') ? $old : ''), self::list($row, $name));
        }
        $columns = $result ? max(array_map('count', $result)) : 0;

        return array_map(static fn (array $row) => array_pad($row, $columns, ''), $result);
    }

    /** ContentBlocks speichert nur die ID. Agenten übergeben meist die ganze Adresse. */
    private static function videoId(string $video, string $name): string
    {
        if ($video === '' || preg_match('/^[A-Za-z0-9_-]{11}$/', $video)) {
            return $video;
        }
        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:\S*&)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~', $video, $match)) {
            return $match[1];
        }
        throw AgentException::invalid('„' . $name . '“ erwartet die Adresse oder ID eines YouTube-Videos.');
    }

    private static function focus(mixed $focus): array
    {
        $result = ['x' => 0.5, 'y' => 0.5];
        foreach ($result as $axis => $default) {
            $value = is_array($focus) ? ($focus[$axis] ?? $default) : $default;
            if (!is_numeric($value) || $value < 0 || $value > 1) {
                throw AgentException::invalid('Der Fokuspunkt braucht x und y zwischen 0 und 1.');
            }
            $result[$axis] = (float) $value;
        }

        return $result;
    }

    /** Alle Texte eines alten Werts, um darin schon vorhandene MODX-Tags wiederzuerkennen. */
    private static function flatText(mixed $data): string
    {
        $text = '';
        $data = self::toArrays($data);
        if (is_array($data)) {
            array_walk_recursive($data, static function ($v) use (&$text) { $text .= is_scalar($v) ? $v . "\n" : ''; });
        }

        return $text;
    }

    private static function list(mixed $value, string $name): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw AgentException::invalid('„' . $name . '“ erwartet eine Liste.');
        }
        if (count($value) > 500) {
            throw AgentException::invalid('„' . $name . '“ hat zu viele Einträge.');
        }

        return $value;
    }

    private static function string(mixed $value, string $name): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value !== null && !is_scalar($value)) {
            throw AgentException::invalid('„' . $name . '“ erwartet einen Text.');
        }

        return (string) $value;
    }

    public static function toArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map([self::class, 'toArrays'], $value) : $value;
    }
}
