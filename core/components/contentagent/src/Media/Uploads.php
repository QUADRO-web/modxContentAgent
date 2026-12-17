<?php

namespace ContentAgent\Media;

use ContentAgent\AgentException;
use ContentAgent\ContentBlocks\Crops;
use ContentAgent\Model\Upload;
use ContentAgent\Service;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modFileMediaSource;

/**
 * Einmal-Links zum Hochladen von Bildern.
 *
 * Der Link gilt 10 Minuten und gehört dem ersten Browser, der ihn benutzt. Benutzer, Ziel und Grenzen
 * stehen in der Datenbank. Jede Datei läuft einzeln durch den Upload von ContentBlocks, weil
 * Plugins wie ImageOptimOnUpload je Aufruf nur die erste Datei verarbeiten.
 */
class Uploads
{
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    public function __construct(private Service $service, private modX $modx)
    {
    }

    // --- Für den Agenten ----------------------------------------------------------------------

    /** @param array{field?: int, resource?: int, folder?: string, max_files?: int} $input */
    public function request(array $input): array
    {
        $fieldId = $input['field'] ?? 0;
        $folder = Library::cleanPath($input['folder'] ?? '');
        if ($fieldId && $folder !== '') {
            throw AgentException::invalid('Bitte nur field oder folder angeben. Ein Bildfeld bringt seinen Ordner selbst mit.');
        }
        $field = $this->field($fieldId);
        $this->checkAccess($field);
        if (!empty($input['resource'])) {
            $this->service->resources()->find($input['resource']);
        }
        if ($folder !== '') {
            $parent = dirname($folder) === '.' ? '' : dirname($folder);
            if (str_contains($folder, '[') || !in_array($folder, $this->service->library()->images($parent, null, 1, 0)['folders'], true)) {
                throw new AgentException(AgentException::NOT_FOUND, 'Den Ordner „' . $folder . '“ gibt es nicht. list_media zeigt die vorhandenen Ordner.');
            }
        }
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $minutes = max(1, (int) $this->modx->getOption('contentagent.upload_minutes', null, 10, true));
        /** @var Upload $upload */
        $upload = $this->modx->newObject(Upload::class);
        $upload->fromArray([
            'hash' => hash('sha256', $secret),
            'user_id' => (int) $this->modx->user->get('id'),
            'token_id' => $this->service->tokenId,
            'field_id' => $fieldId,
            'resource_id' => $input['resource'] ?? 0,
            'folder' => $folder,
            'max_files' => min($input['max_files'] ?? $this->maxFiles(), $this->maxFiles()),
            'files' => [],
            'createdon' => time(),
            'expireson' => time() + $minutes * 60,
        ]);
        if (!$upload->save()) {
            throw new AgentException(AgentException::FAILED, 'Der Upload-Link konnte nicht angelegt werden.');
        }
        $site = parse_url((string) $this->modx->getOption('site_url'));

        return [
            'upload_id' => (int) $upload->get('id'),
            // nach dem #: so steht das Token weder in Server-Logs noch im Referer
            'link' => $site['scheme'] . '://' . $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '') . MODX_ASSETS_URL . 'components/contentagent/upload.php#' . $secret,
            'valid_minutes' => $minutes,
        ] + $this->limits($upload) + [
            'next' => 'Zeig dem Redakteur den Link vollständig und klickbar. Ruf get_upload_result auf, sobald er fertig ist.',
            'changes' => ['Upload-Link angelegt' . ($field ? ' für „' . $field['name'] . '“' : '')],
        ];
    }

    public function result(int $id, bool $previews): array
    {
        /** @var Upload|null $upload */
        $upload = $this->modx->getObject(Upload::class, ['id' => $id, 'user_id' => (int) $this->modx->user->get('id')]);
        if (!$upload) {
            throw new AgentException(AgentException::NOT_FOUND, 'Diesen Upload gibt es nicht.');
        }
        $files = (array) $upload->get('files');
        $result = ['upload_id' => $id, 'status' => $this->status($upload), 'files' => $files];
        if (!$files) {
            $result['message'] = $result['status'] === 'expired'
                ? 'Der Link ist abgelaufen, ohne dass ein Bild hochgeladen wurde. Bei Bedarf einen neuen anfordern.'
                : 'Es ist noch kein Bild angekommen. Warte, bis der Redakteur fertig ist.';
        }
        if ($previews && $files) {
            $result += ['_images' => $this->previews($files, $result['files'])];
        }

        return $result;
    }

    /**
     * Vorschauen zu einer Liste von Bildern. Einträge bekommen die Nummer ihrer Vorschau.
     *
     * @return string[]
     */
    public function previews(array $files, array &$described): array
    {
        $images = [];
        foreach ($files as $i => $file) {
            try {
                $jpeg = $this->service->library()->preview($this->service->library()->image($file['url'], (int) ($file['source'] ?? 0) ?: $this->service->library()->sourceIdFor()));
            } catch (AgentException) {
                continue; // inzwischen gelöscht oder verschoben
            }
            if ($jpeg !== null) {
                $images[] = $jpeg;
                $described[$i]['preview'] = count($images);
            }
        }

        return $images;
    }

    // --- Für die Upload-Seite -----------------------------------------------------------------

    /** Upload zu einem Link, nur solange er gilt. @throws AgentException mit einem Text für den Redakteur */
    public static function find(modX $modx, string $secret, string $browser): Upload
    {
        /** @var Upload|null $upload */
        $upload = preg_match('/^[A-Za-z0-9_-]{43}$/', $secret) ? $modx->getObject(Upload::class, ['hash' => hash('sha256', $secret)], false) : null;
        if (!$upload) {
            throw new AgentException(AgentException::NOT_FOUND, 'Dieser Link ist ungültig. Bitte prüfe, ob er vollständig kopiert wurde.');
        }
        if ($upload->get('doneon')) {
            throw new AgentException(AgentException::DENIED, 'Dieser Link wurde schon verwendet. Bitte deinen KI-Assistenten um einen neuen.');
        }
        if (strtotime((string) $upload->get('expireson')) <= time()) {
            throw new AgentException(AgentException::DENIED, 'Dieser Link ist abgelaufen. Bitte deinen KI-Assistenten um einen neuen.');
        }
        if ($upload->get('browser') !== '' && !hash_equals((string) $upload->get('browser'), hash('sha256', $browser))) {
            throw new AgentException(AgentException::DENIED, 'Dieser Link wurde schon in einem anderen Browser geöffnet. Bitte deinen KI-Assistenten um einen neuen.');
        }

        return $upload;
    }

    /**
     * Bindet den Link an diesen Browser. Ab jetzt läuft die Zeit neu, damit ein begonnener Upload zu Ende gehen kann.
     *
     * @return string|null Geheimnis für den Browser, null wenn er es schon hat
     */
    public function claim(Upload $upload): ?string
    {
        if ($upload->get('browser') !== '') {
            return null;
        }
        $browser = bin2hex(random_bytes(32));
        $life = strtotime((string) $upload->get('expireson')) - strtotime((string) $upload->get('createdon'));
        $upload->fromArray(['browser' => hash('sha256', $browser), 'expireson' => time() + $life]);
        $upload->save();

        return $browser;
    }

    /** @return array Angaben für die Upload-Seite */
    public function describe(Upload $upload): array
    {
        $field = $this->field((int) $upload->get('field_id'));

        return [
            'site' => (string) $this->modx->getOption('site_name'),
            'user' => (string) $this->modx->user->get('username'),
            'field' => $field['name'] ?? null,
            'files' => (array) $upload->get('files'),
            'expires_in' => max(0, strtotime((string) $upload->get('expireson')) - time()),
        ] + $this->limits($upload);
    }

    /** @param array $file Eintrag aus $_FILES */
    public function add(Upload $upload, array $file): array
    {
        $field = $this->field((int) $upload->get('field_id'));
        $this->checkAccess($field);
        $limits = $this->limits($upload);
        $files = (array) $upload->get('files');
        if (count($files) >= $limits['max_files']) {
            throw AgentException::invalid('Es sind höchstens ' . $limits['max_files'] . ' Bilder möglich.');
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $path = (string) ($file['tmp_name'] ?? '');
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (is_file($path) && filesize($path) > $limits['max_bytes'])) {
            throw AgentException::invalid('Das Bild ist zu groß, erlaubt sind ' . self::megabytes($limits['max_bytes']) . '.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_file($path)) {
            throw AgentException::invalid('Das Bild ist nicht vollständig angekommen. Bitte noch einmal versuchen.');
        }

        // der Inhalt entscheidet, nicht Name oder Angabe des Browsers
        $size = @getimagesize($path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $type = self::TYPES[$size[2] ?? 0] ?? null;
        if (!$type || $mime !== $size['mime'] || !in_array($type, $limits['types'], true)) {
            throw AgentException::invalid('Dieses Dateiformat ist nicht möglich. Erlaubt sind ' . strtoupper(implode(', ', $limits['types'])) . '.');
        }
        $max = $limits['max_side'];
        if ($type === 'webp' && max($size[0], $size[1]) > $max) {
            // ContentBlocks verkleinert WebP nicht
            throw AgentException::invalid(sprintf('WebP-Bilder dürfen höchstens %d px breit und hoch sein, dieses hat %d × %d px.', $max, $size[0], $size[1]));
        }
        $this->service->library()->reserveMemory($size[0], $size[1]);
        foreach (['width', 'height'] as $side) {
            $key = 'contentblocks.image.max_upload_' . $side;
            $this->modx->setOption($key, min((int) $this->modx->getOption($key) ?: $max, $max));
        }

        $image = $this->store($upload, $field, $path, $this->fileName((string) ($file['name'] ?? ''), $type, $field), $mime);
        $entry = ['name' => basename($image->path), 'url' => $image->url, 'source' => $image->sourceId, 'width' => $image->width, 'height' => $image->height, 'size' => $image->size];
        $minimum = $limits['minimum'];
        if ($minimum && ($image->width < $minimum[0] || $image->height < $minimum[1])) {
            $entry['warning'] = sprintf('Kleiner als empfohlen (%d × %d px), Zuschnitte können unscharf wirken.', ...$minimum);
        }
        $files[] = $entry;
        $upload->set('files', $files);
        $upload->save();

        return $entry;
    }

    public function finish(Upload $upload): void
    {
        $upload->set('doneon', time());
        $upload->save();
    }

    // --- Hilfen -------------------------------------------------------------------------------

    private function store(Upload $upload, ?array $field, string $path, string $name, string $mime): Image
    {
        if ((string) $upload->get('folder') !== '') {
            $this->modx->setOption('contentblocks.image.upload_path', $upload->get('folder') . '/');
        }
        $before = $_FILES;
        $_FILES = ['file' => ['name' => $name, 'type' => $mime, 'tmp_name' => $path, 'error' => 0, 'size' => filesize($path)]];
        ob_start();
        try {
            $this->modx->error->reset();
            $response = $this->modx->runProcessor('content/image/upload', [
                'field' => (int) $upload->get('field_id'),
                'resource' => (int) $upload->get('resource_id'),
            ], ['processors_path' => $this->service->contentBlocks()->config['corePath'] . 'processors/']);
        } finally {
            $_FILES = $before;
            $output = trim((string) ob_get_clean());
        }
        if ($output !== '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, '[ContentAgent] Ausgabe beim Hochladen: ' . mb_substr($output, 0, 500));
        }
        $url = $response && !$response->isError() ? (string) ($response->getObject()['url'] ?? '') : '';
        if ($url === '') {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Upload von ' . $name . ': ' . ($response ? $response->getMessage() : 'keine Antwort'));
            throw new AgentException(AgentException::FAILED, 'MODX konnte das Bild nicht speichern. ' . trim(strip_tags((string) $response?->getMessage())));
        }

        return $this->service->library()->image($url, $this->service->library()->sourceIdFor($field));
    }

    /** Sprechender Name ohne Umlaute und Sonderzeichen, Endung passend zum echten Dateityp. */
    private function fileName(string $name, string $type, ?array $field): string
    {
        $name = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name) ?: $name; // macOS schickt „ü“ als zwei Zeichen
        }
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $name = (string) $this->modx->filterPathSegment($name, ['friendly_alias_lowercase_only' => false]);
        $name = substr(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '-', $name), '-_'), 0, 80) ?: 'bild';
        $source = $this->service->library()->source($this->service->library()->sourceIdFor($field));
        if (!$source instanceof modFileMediaSource) {
            $name .= '-' . dechex(time()); // ContentBlocks zählt gleiche Namen nur im Dateisystem hoch
        }

        return $name . '.' . $type;
    }

    private function field(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $field = $this->service->catalog()->field($id);
        if (!$field || !in_array($field['input'], Crops::INPUTS, true)) {
            throw AgentException::invalid('Das Feld ' . $id . ' ist kein Bildfeld.');
        }

        return $field;
    }

    private function checkAccess(?array $field): void
    {
        if (!$this->service->contentBlocks()) {
            throw AgentException::invalid('Hochladen ist nur mit ContentBlocks möglich.');
        }
        $source = $this->service->library()->source($this->service->library()->sourceIdFor($field));
        if (!$this->modx->hasPermission('file_upload') || !$source->checkPolicy('create')) {
            throw new AgentException(AgentException::DENIED, 'Du darfst auf dieser Website keine Dateien hochladen.');
        }
    }

    private function maxFiles(): int
    {
        return max(1, (int) $this->modx->getOption('contentagent.upload_max_files', null, 10, true));
    }

    /** Es gilt immer die strengste Grenze aus ContentAgent, MODX, PHP und dem Feld. */
    private function limits(Upload $upload): array
    {
        $bytes = [
            (int) round((float) $this->modx->getOption('contentagent.upload_max_mb', null, 10, true) * 1024 * 1024),
            (int) $this->modx->getOption('upload_maxsize', null, 1048576, true),
            Library::bytes((string) ini_get('upload_max_filesize')),
            Library::bytes((string) ini_get('post_max_size')) - 10240, // Platz für den Rest der Anfrage
        ];
        $field = $this->field((int) $upload->get('field_id'));
        $list = static fn (string $types) => array_filter(array_map('trim', explode(',', strtolower(str_replace('jpeg', 'jpg', $types)))));
        $types = array_values(self::TYPES);
        foreach ([(string) ($field['properties']['file_types'] ?? ''), (string) $this->modx->getOption('upload_files')] as $allowed) {
            $types = $list($allowed) ? array_values(array_intersect($types, $list($allowed))) : $types;
        }

        return [
            'max_files' => (int) $upload->get('max_files'),
            'max_bytes' => min(array_filter($bytes, static fn (int $b) => $b > 0)),
            'max_side' => max(100, (int) $this->modx->getOption('contentagent.upload_max_side', null, 5000, true)),
            'types' => $types,
            'minimum' => $field ? Crops::minimumSize($field) : null,
        ];
    }

    private function status(Upload $upload): string
    {
        return match (true) {
            (bool) $upload->get('doneon') => 'done',
            strtotime((string) $upload->get('expireson')) <= time() => 'expired',
            $upload->get('browser') !== '' => 'in_progress',
            default => 'waiting',
        };
    }

    private static function megabytes(int $bytes): string
    {
        return str_replace('.', ',', (string) round($bytes / 1024 / 1024, 1)) . ' MB';
    }
}
