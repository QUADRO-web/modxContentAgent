<?php

namespace ContentAgent\Resource;

use ContentAgent\AgentException;
use ContentAgent\ContentBlocks\Document;
use ContentAgent\ContentBlocks\FieldValue;
use ContentAgent\Service;
use ContentAgent\Support\Json;
use ContentAgent\Support\Lock;
use ContentAgent\Support\SeoSuite;
use MODX\Revolution\modContext;
use MODX\Revolution\modDocument;
use MODX\Revolution\modResource;
use MODX\Revolution\modTemplate;
use MODX\Revolution\modTemplateVar;
use MODX\Revolution\modTemplateVarResource;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Resource\Create;
use MODX\Revolution\Processors\Resource\Update;

/**
 * Ressourcen lesen und über die MODX-Prozessoren speichern.
 */
class Resources
{
    /** Seitenfelder, die ein Agent setzen darf: Name => enthält HTML */
    public const FIELDS = [
        'pagetitle' => false, 'longtitle' => false, 'menutitle' => false, 'description' => false,
        'introtext' => true, 'alias' => false, 'hidemenu' => false, 'menuindex' => false,
    ];

    public function __construct(private Service $service, private modX $modx)
    {
    }

    // --- Lesen --------------------------------------------------------------------------------

    public function search(string $query, array $filter = [], int $limit = 20, int $offset = 0): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $c = $this->modx->newQuery(modResource::class);
        $c->where(['deleted' => false]);
        if (trim($query) !== '') {
            $like = '%' . addcslashes(trim($query), '%_\\') . '%';
            $where = ['pagetitle:LIKE' => $like, 'OR:longtitle:LIKE' => $like, 'OR:menutitle:LIKE' => $like, 'OR:alias:LIKE' => $like, 'OR:introtext:LIKE' => $like, 'OR:content:LIKE' => $like];
            if (ctype_digit(trim($query))) {
                $where['OR:id:='] = (int) $query;
            }
            $c->where([$where]);
        }
        foreach (['parent' => 'parent', 'template' => 'template', 'context' => 'context_key', 'published' => 'published'] as $key => $column) {
            if (isset($filter[$key])) {
                $c->where([$column => $key === 'context' ? (string) $filter[$key] : (int) $filter[$key]]);
            }
        }
        $c->sortby('editedon', 'DESC');
        $c->sortby('id', 'DESC');

        // erst nach der Rechteprüfung blättern, sonst verrät die Anzahl gesperrte Ressourcen
        $items = [];
        $more = false;
        $seen = 0;
        foreach ($this->modx->getIterator(modResource::class, $c) as $resource) {
            if (!$this->canSee($resource)) {
                continue;
            }
            if ($seen++ < $offset) {
                continue;
            }
            if (count($items) === $limit) {
                $more = true;
                break;
            }
            $items[] = $this->summary($resource);
        }

        return ['resources' => $items, 'more' => $more];
    }

    public function tree(int $parent = 0, ?string $context = null, int $depth = 1): array
    {
        $depth = max(1, min(5, $depth));
        if ($parent > 0) {
            return ['parent' => $this->summary($this->find($parent)), 'children' => $this->children($parent, null, $depth)];
        }
        $result = [];
        foreach ($this->contexts() as $key => $name) {
            if ($context === null || $context === $key) {
                $result[] = ['context' => $key, 'name' => $name, 'children' => $this->children(0, $key, $depth)];
            }
        }
        if ($context !== null && !$result) {
            throw new AgentException(AgentException::NOT_FOUND, 'Den Kontext „' . $context . '“ gibt es nicht oder du hast keinen Zugriff.');
        }

        return ['contexts' => $result];
    }

    /** Kontexte, die der Benutzer im Ressourcenbaum sieht. @return array<string, string> */
    public function contexts(): array
    {
        $result = [];
        foreach ($this->modx->getCollection(modContext::class, ['key:!=' => 'mgr']) as $context) {
            if ($context->checkPolicy('list')) {
                $result[$context->get('key')] = (string) ($context->get('name') ?: $context->get('key'));
            }
        }

        return $result;
    }

    public function get(int $id): array
    {
        $resource = $this->find($id);
        $result = $this->summary($resource);
        foreach (['longtitle', 'menutitle', 'description', 'introtext'] as $field) {
            $result[$field] = (string) $resource->get($field);
        }
        $result['hidemenu'] = (bool) $resource->get('hidemenu');
        $result['menuindex'] = (int) $resource->get('menuindex');
        $result['url'] = $this->modx->makeUrl($id, $resource->get('context_key'), '', 'full');
        $result['tvs'] = $this->describeTvs($resource);
        if ($this->usesBlocks($resource)) {
            $document = $this->document($resource);
            $result['editor'] = 'contentblocks';
            $result['blocks'] = $document->describe();
            if ($document->isEmpty() && trim((string) $resource->get('content')) !== '') {
                $result['note'] = 'Diese Seite hat Inhalt, der noch nicht in ContentBlocks liegt. Bitte einmal im Manager öffnen und speichern, bevor Blöcke geändert werden.';
            }
        } else {
            $result['editor'] = 'content';
            $result['content'] = (string) $resource->get('content');
        }
        if ($lock = $this->lockedBy($resource)) {
            $result['locked_by'] = $lock;
        }
        $result['revision'] = $this->revision($resource);

        return $result;
    }

    public function templates(): array
    {
        $result = [];
        $c = $this->modx->newQuery(modTemplate::class);
        $c->sortby('templatename');
        foreach ($this->modx->getIterator(modTemplate::class, $c) as $template) {
            if (!$template->checkPolicy('list')) {
                continue;
            }
            $tvs = [];
            foreach ($template->getTemplateVars() as $tv) {
                if ($tv->checkResourceGroupAccess()) {
                    $tvs[] = $this->describeTv($tv);
                }
            }
            $result[] = ['id' => (int) $template->get('id'), 'name' => $template->get('templatename'), 'description' => (string) $template->get('description'), 'tvs' => $tvs];
        }

        return ['templates' => $result, 'default_template' => (int) $this->modx->getOption('default_template')];
    }

    /** ContentBlocks-Katalog für eine Ressource oder eine geplante neue Seite. */
    public function blocks(?int $id, ?int $template = null, ?int $parent = null): array
    {
        $resource = $id ? $this->find($id) : $this->draft($template ?? (int) $this->modx->getOption('default_template'), $parent ?? 0);
        if (!$this->usesBlocks($resource)) {
            throw AgentException::invalid('Diese Seite nutzt kein ContentBlocks. Der Inhalt steht in content.');
        }
        $catalog = $this->service->catalog();
        $result = $catalog->describe($resource);
        foreach ($result['templates'] as &$item) {
            $item['blocks'] = (new Document($catalog, $this->service->values(), $resource, Json::encode($item['content'] ?: [])))->describe();
            unset($item['content']);
        }

        return $result;
    }

    // --- Schreiben ----------------------------------------------------------------------------

    /** Neue Ressource, immer unveröffentlicht. */
    public function create(array $input): array
    {
        $parent = (int) ($input['parent'] ?? 0);
        $template = (int) ($input['template'] ?? $this->modx->getOption('default_template'));
        $context = (string) ($input['context'] ?? '');
        if ($parent > 0) {
            $parentResource = $this->find($parent);
            $context = (string) $parentResource->get('context_key');
            $parentClass = (string) $parentResource->get('class_key');
        } else {
            $context = $context ?: (string) $this->modx->getOption('default_context', null, 'web');
        }
        if (!isset($this->contexts()[$context])) {
            throw new AgentException(AgentException::DENIED, 'Kein Zugriff auf den Kontext „' . $context . '“.');
        }
        $templateObject = $template > 0 ? $this->modx->getObject(modTemplate::class, $template) : null;
        if ($template > 0 && !$templateObject) {
            throw AgentException::invalid('Das Template ' . $template . ' gibt es nicht oder du hast keinen Zugriff.');
        }
        $properties = $this->pageFields($input, null);
        if (($properties['pagetitle'] ?? '') === '') {
            throw AgentException::invalid('Eine neue Seite braucht einen Titel (pagetitle).');
        }
        $properties += ['class_key' => modDocument::class, 'context_key' => $context, 'parent' => $parent, 'template' => $template, 'published' => 0, 'syncsite' => 1];

        $draft = $this->draft($template, $parent, $context);
        if (!empty($input['tvs'])) {
            $properties += $this->tvProperties($templateObject ? $templateObject->getTemplateVars() : [], (array) $input['tvs'], null);
        }
        $changes = ['Seite „' . $properties['pagetitle'] . '“ angelegt'];
        if ($this->usesBlocks($draft)) {
            if (isset($input['content'])) {
                throw AgentException::invalid('Diese Seite nutzt ContentBlocks. Inhalte bitte als blocks übergeben, nicht als content.');
            }
            $document = new Document($this->service->catalog(), $this->service->values(), $draft);
            if (!empty($input['blocks'])) {
                $document->build((array) $input['blocks']);
            } elseif ($default = $this->service->defaultBlocks($draft)) {
                $document = new Document($this->service->catalog(), $this->service->values(), $draft, $default);
            }
            if (!$document->isEmpty()) {
                $properties['contentblocks'] = $document->toJson();
            }
            $changes = array_merge($changes, $document->changes);
        } elseif (isset($input['content'])) {
            $properties['content'] = $this->service->html()->rich((string) $input['content']);
        }

        $response = $this->run(Create::class, $properties);
        $id = (int) ($response['id'] ?? 0);
        $resource = $this->modx->getObject(modResource::class, $id, false);
        if (!$resource) {
            throw new AgentException(AgentException::FAILED, 'Die Seite wurde angelegt, kann aber nicht gelesen werden.');
        }

        return $this->result($resource, $changes) + ($this->usesBlocks($resource) ? ['refs' => $this->document($resource)->outline()] : []);
    }

    /** Seitenfelder und TVs ändern. */
    public function update(int $id, array $input, string $revision, bool $confirmLive = false): array
    {
        $resource = $this->editable($id, $revision, $confirmLive);
        $fields = $this->pageFields($input, $resource);
        $properties = $fields;
        $changes = [];
        foreach ($fields as $key => $value) {
            if ((string) $resource->get($key) !== (string) (is_bool($value) ? (int) $value : $value)) {
                $changes[] = $key . ': „' . self::short((string) $resource->get($key)) . '“ → „' . self::short((string) $value) . '“';
            }
        }
        if (!empty($input['tvs'])) {
            $tvs = $resource->getTemplateVars();
            $properties += $this->tvProperties($tvs, (array) $input['tvs'], $resource);
            foreach (array_keys((array) $input['tvs']) as $name) {
                $changes[] = 'TV ' . $name . ' geändert';
            }
        }
        if (isset($input['content'])) {
            if ($this->usesBlocks($resource)) {
                throw AgentException::invalid('Diese Seite nutzt ContentBlocks. Inhalte bitte mit edit_blocks ändern.');
            }
            $properties['content'] = $this->service->html()->rich((string) $input['content'], (string) $resource->get('content'));
            $changes[] = 'Inhalt geändert';
        }
        if (!$changes) {
            return $this->result($resource, ['Keine Änderung, die Werte standen schon so auf der Seite.']);
        }

        return $this->save($resource, $properties, $changes);
    }

    /** @param array<int, array> $operations */
    public function editBlocks(int $id, array $operations, string $revision, bool $confirmLive = false): array
    {
        $resource = $this->editable($id, $revision, $confirmLive);
        if (!$this->usesBlocks($resource)) {
            throw AgentException::invalid('Diese Seite nutzt kein ContentBlocks. Ändere content mit update_resource.');
        }
        $document = $this->document($resource);
        if ($document->isEmpty() && trim((string) $resource->get('content')) !== '') {
            throw new AgentException(AgentException::CONFLICT, 'Diese Seite hat Inhalt, der noch nicht in ContentBlocks liegt. Er würde überschrieben. Bitte die Seite einmal im Manager öffnen und speichern.');
        }
        $document->apply($operations);

        $result = $this->save($resource, ['contentblocks' => $document->toJson()], $document->changes);

        return $result + ['refs' => $this->document($this->find($id))->outline()];
    }

    public function setPublished(int $id, bool $published, string $revision): array
    {
        $resource = $this->editable($id, $revision, true);
        if (!$this->modx->hasPermission($published ? 'publish_document' : 'unpublish_document') || !$resource->checkPolicy('publish')) {
            throw new AgentException(AgentException::DENIED, 'Du darfst diese Seite nicht ' . ($published ? 'veröffentlichen' : 'zurückziehen') . '.');
        }
        if ((bool) $resource->get('published') === $published) {
            return $this->result($resource, ['Keine Änderung, die Seite ist bereits ' . ($published ? 'veröffentlicht' : 'unveröffentlicht') . '.']);
        }

        return $this->save($resource, ['published' => (int) $published], [$published ? 'Seite veröffentlicht' : 'Seite zurückgezogen']);
    }

    // --- Hilfen -------------------------------------------------------------------------------

    public function find(int $id): modResource
    {
        /** @var modResource|null $resource */
        $resource = $id > 0 ? $this->modx->getObject(modResource::class, ['id' => $id, 'deleted' => false]) : null;
        if (!$resource || !$this->canSee($resource)) {
            // gleiche Antwort für „gibt es nicht“ und „gesperrt“
            throw new AgentException(AgentException::NOT_FOUND, 'Die Seite ' . $id . ' gibt es nicht oder du hast keinen Zugriff.');
        }

        return $resource;
    }

    /** @var array<string, bool> */
    private array $contextAccess = [];

    private function canSee(modResource $resource): bool
    {
        $key = (string) $resource->get('context_key');
        $this->contextAccess[$key] ??= isset($this->contexts()[$key]);

        return $this->contextAccess[$key] && $resource->checkPolicy(['view' => true]);
    }

    private function editable(int $id, string $revision, bool $confirmLive): modResource
    {
        $this->serialize($id);
        $resource = $this->find($id);
        if (!$this->modx->hasPermission('edit_document') || !$this->modx->hasPermission('save_document') || !$resource->checkPolicy(['save' => true])) {
            throw new AgentException(AgentException::DENIED, 'Du darfst diese Seite nicht bearbeiten.');
        }
        if ($lock = $this->lockedBy($resource)) {
            throw new AgentException(AgentException::LOCKED, $lock['self']
                ? 'Du hast diese Seite gerade im Manager geöffnet. Bitte dort schließen, sonst überschreibt das nächste Speichern im Manager diese Änderung.'
                : 'Die Seite wird gerade von ' . $lock['user'] . ' bearbeitet.');
        }
        if ($revision === '' || !hash_equals($this->revision($resource), $revision)) {
            throw new AgentException(AgentException::CONFLICT, 'Die Seite wurde seit dem letzten Lesen geändert. Bitte neu lesen und die Änderung auf dem aktuellen Stand wiederholen.');
        }
        if ($resource->get('published') && !$confirmLive) {
            throw new AgentException(AgentException::CONFIRM, 'Die Seite ist veröffentlicht, Änderungen sind sofort sichtbar. Frag den Redakteur und wiederhole den Aufruf mit confirm_live: true.');
        }

        return $resource;
    }

    /**
     * Agenten rufen Werkzeuge auch gleichzeitig auf. Änderungen an derselben Seite laufen deshalb
     * nacheinander, sonst bestünden zwei Aufrufe die Prüfung der revision. Frei wird die Sperre
     * am Ende der Anfrage mit der Datenbankverbindung.
     */
    private function serialize(int $id): void
    {
        if (!Lock::acquire($this->modx, 'resource_' . $id, 15)) {
            throw new AgentException(AgentException::LOCKED, 'Die Seite wird gerade von einem anderen Aufruf geändert. Bitte gleich noch einmal versuchen.');
        }
    }

    /** Wer die Seite im Manager offen hat. MODX selbst würde Sperren mit dem Recht steal_locks übernehmen. */
    private function lockedBy(modResource $resource): ?array
    {
        $userId = $resource->getLock();
        if (!$userId) {
            return null;
        }
        $user = $this->modx->getObject(\MODX\Revolution\modUser::class, $userId);

        return ['user' => $user ? (string) $user->get('username') : 'Benutzer ' . $userId, 'self' => $userId === (int) $this->modx->user->get('id')];
    }

    public function revision(modResource $resource): string
    {
        $data = $resource->toArray('', true);
        ksort($data);
        $tvs = [];
        $c = $this->modx->newQuery(modTemplateVarResource::class, ['contentid' => $resource->get('id')]);
        $c->sortby('tmplvarid');
        foreach ($this->modx->getIterator(modTemplateVarResource::class, $c) as $value) {
            $tvs[$value->get('tmplvarid')] = $value->get('value');
        }

        return substr(hash('sha256', serialize([$data, $tvs])), 0, 20);
    }

    public function usesBlocks(modResource $resource): bool
    {
        $cb = $this->service->contentBlocks();
        if (!$cb) {
            return false;
        }
        $cb->setResource($resource);

        return $cb->useContentBlocks($resource) && $resource->getProperty('_isContentBlocks', 'contentblocks', null) !== false;
    }

    private function document(modResource $resource): Document
    {
        $this->service->values()->setResourceId((int) $resource->get('id'));

        return new Document($this->service->catalog(), $this->service->values(), $resource, (string) $resource->getProperty('content', 'contentblocks', ''));
    }

    private function draft(int $template, int $parent, string $context = ''): modResource
    {
        $resource = $this->modx->newObject(modDocument::class);
        $parentResource = $parent > 0 ? $this->find($parent) : null;
        $resource->fromArray([
            'template' => $template,
            'parent' => $parent,
            'context_key' => $parentResource ? $parentResource->get('context_key') : ($context ?: 'web'),
            'class_key' => modDocument::class,
        ]);

        return $resource;
    }

    private function pageFields(array $input, ?modResource $resource): array
    {
        $result = [];
        foreach (self::FIELDS as $field => $isHtml) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if (!is_scalar($value) && $value !== null) {
                throw AgentException::invalid($field . ' erwartet einen einfachen Wert.');
            }
            if ($field === 'hidemenu') {
                $result[$field] = (int) filter_var($value, FILTER_VALIDATE_BOOL);
            } elseif ($field === 'menuindex') {
                $result[$field] = max(0, (int) $value);
            } else {
                $old = $resource ? (string) $resource->get($field) : '';
                $html = $this->service->html();
                $result[$field] = $isHtml ? $html->text((string) $value, $old) : $html->plain((string) $value, $old);
            }
        }
        if ($resource && array_key_exists('pagetitle', $result) && $result['pagetitle'] === '') {
            throw AgentException::invalid('Der Seitentitel darf nicht leer sein.');
        }

        return $result;
    }

    /**
     * TV-Werte für den Prozessor. Er schreibt immer alle TVs und setzt fehlende auf ihren Standardwert
     * zurück, deshalb gehen die unveränderten mit.
     *
     * @param modTemplateVar[] $tvs
     */
    private function tvProperties(iterable $tvs, array $given, ?modResource $resource): array
    {
        $result = ['tvs' => 1];
        $known = [];
        foreach ($tvs as $tv) {
            if (!$tv->checkResourceGroupAccess()) {
                continue;
            }
            $id = (int) $tv->get('id');
            $name = (string) $tv->get('name');
            $known[] = $name;
            $record = $resource ? $this->modx->getObject(modTemplateVarResource::class, ['tmplvarid' => $id, 'contentid' => $resource->get('id')]) : null;
            $current = $record ? (string) $record->get('value') : (string) $tv->get('default_text');
            if (array_key_exists($name, $given)) {
                $value = $given[$name];
                $value = is_array($value) ? (in_array($tv->get('type'), ['checkbox', 'listbox-multiple'], true) ? implode('||', array_filter($value, 'is_scalar')) : Json::encode($value)) : (string) $value;
                $html = $this->service->html();
                $html->checkBinding($value);
                $isJson = preg_match('/^\s*[\[{]/', $value) && json_decode($value) !== null;
                $current = $isJson ? $this->checkJsonTv($value, $current) : ($tv->get('type') === 'richtext' ? $html->rich($value, $current) : $html->text($value, $current));
                unset($given[$name]);
            }
            $result['tv' . $id] = $current;
            $result['tv' . $id . '_prefix'] = '--'; // url-TVs: Wert unverändert übernehmen
        }
        if ($given) {
            throw AgentException::invalid('Diese TVs gibt es für das Template nicht: ' . implode(', ', array_keys($given)) . '.', ['allowed' => $known]);
        }

        return $result;
    }

    /** MIGX und ähnliche TVs speichern JSON: jeden Text darin einzeln prüfen. */
    private function checkJsonTv(string $value, string $old): string
    {
        $data = Json::decode($value);
        $walk = function (mixed $item) use (&$walk, $old): mixed {
            if (is_string($item)) {
                return $this->service->html()->text($item, str_contains($item, '[[') ? stripslashes($old) : '');
            }
            if (is_array($item)) {
                return array_map($walk, $item);
            }
            if ($item instanceof \stdClass) {
                foreach (get_object_vars($item) as $key => $sub) {
                    $item->{$key} = $walk($sub);
                }
            }

            return $item;
        };

        return Json::encode($walk($data));
    }

    private function describeTvs(modResource $resource): array
    {
        $result = [];
        foreach ($resource->getTemplateVars() as $tv) {
            if ($tv->checkResourceGroupAccess()) {
                $result[] = $this->describeTv($tv) + ['value' => (string) $tv->get('value')];
            }
        }

        return $result;
    }

    private function describeTv(modTemplateVar $tv): array
    {
        $item = ['name' => $tv->get('name'), 'caption' => (string) $tv->get('caption'), 'type' => $tv->get('type')];
        if ($description = trim((string) $tv->get('description'))) {
            $item['description'] = $description;
        }
        $elements = (string) $tv->get('elements');
        if ($elements !== '' && !preg_match('/^\s*@|\[\[/', $elements)) {
            $options = [];
            foreach (explode('||', $elements) as $option) {
                [$label, $value] = explode('==', $option, 2) + [1 => $option];
                $options[$value] = $label;
            }
            $item['options'] = (object) $options;
        }

        return $item;
    }

    private function children(int $parent, ?string $context, int $depth): array
    {
        $c = $this->modx->newQuery(modResource::class, ['parent' => $parent, 'deleted' => false]);
        if ($context !== null) {
            $c->where(['context_key' => $context]);
        }
        $c->sortby('menuindex');
        $c->sortby('id');
        $c->limit(200);
        $result = [];
        foreach ($this->modx->getIterator(modResource::class, $c) as $resource) {
            if (!$this->canSee($resource)) {
                continue;
            }
            $item = $this->summary($resource);
            if ($depth > 1 && ($children = $this->children((int) $resource->get('id'), null, $depth - 1))) {
                $item['children'] = $children;
            } else {
                $item['has_children'] = $this->modx->getCount(modResource::class, ['parent' => $resource->get('id'), 'deleted' => false]) > 0;
            }
            $result[] = $item;
        }

        return $result;
    }

    private function summary(modResource $resource): array
    {
        return [
            'id' => (int) $resource->get('id'),
            'pagetitle' => (string) $resource->get('pagetitle'),
            'alias' => (string) $resource->get('alias'),
            'parent' => (int) $resource->get('parent'),
            'context' => (string) $resource->get('context_key'),
            'template' => (int) $resource->get('template'),
            'published' => (bool) $resource->get('published'),
            'editedon' => (string) ($resource->get('editedon') ?: $resource->get('createdon')),
        ];
    }

    private function save(modResource $resource, array $properties, array $changes): array
    {
        $id = (int) $resource->get('id');
        // Pflichtangaben des Prozessors mit den bisherigen Werten, damit sich sonst nichts ändert
        $base = ['id' => $id, 'syncsite' => 1];
        foreach (['class_key', 'context_key', 'parent', 'pagetitle', 'alias', 'template', 'content_type', 'uri', 'uri_override', 'isfolder', 'published', 'deleted'] as $field) {
            $base[$field] = $resource->get($field);
        }
        foreach (['uri_override', 'isfolder', 'published', 'deleted'] as $field) {
            $base[$field] = (int) $base[$field];
        }
        // die URI berechnet MODX neu, außer sie ist fest eingestellt
        if (!$base['uri_override']) {
            unset($base['uri']);
        }
        $locked = true;
        try {
            SeoSuite::preserve($this->modx, $id, fn () => $this->run(Update::class, array_merge($base, $properties)));
            $locked = false; // der Prozessor gibt die Sperre nach dem Speichern frei
        } finally {
            if ($locked) {
                $resource->removeLock();
            }
        }

        return $this->result($this->modx->getObject(modResource::class, $id, false), $changes);
    }

    private function run(string $processor, array $properties): array
    {
        // Plugins anderer Extras geben manchmal Text aus, das darf nicht in die Antwort geraten
        ob_start();
        try {
            $this->modx->error->reset();
            $response = $this->modx->runProcessor($processor, $properties);
        } finally {
            $output = trim((string) ob_get_clean());
        }
        if ($output !== '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, '[ContentAgent] Ausgabe beim Speichern: ' . mb_substr($output, 0, 500));
        }
        if (!$response || $response->isError()) {
            $messages = $response ? array_filter([trim(strip_tags((string) $response->getMessage()))]) : [];
            foreach ($response ? (array) $response->getFieldErrors() : [] as $error) {
                $messages[] = $error->getField() . ': ' . strip_tags((string) $error->getMessage());
            }
            throw new AgentException(AgentException::FAILED, 'MODX hat das Speichern abgelehnt: ' . (implode(' ', array_unique($messages)) ?: 'ohne Begründung.'));
        }

        return (array) $response->getObject();
    }

    private function result(modResource $resource, array $changes): array
    {
        $result = $this->summary($resource) + [
            'changes' => $changes,
            'revision' => $this->revision($resource),
            'url' => $this->modx->makeUrl($resource->get('id'), $resource->get('context_key'), '', 'full'),
            'edit_url' => rtrim((string) $this->modx->getOption('site_url'), '/') . $this->modx->getOption('manager_url') . '?a=resource/update&id=' . $resource->get('id'),
        ];
        if ($warnings = $this->service->warnings()) {
            $result['warnings'] = $warnings;
        }

        return $result;
    }

    private static function short(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)));

        return mb_strlen($text) > 80 ? mb_substr($text, 0, 80) . '…' : $text;
    }
}
