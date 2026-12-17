<?php

namespace ContentAgent\Media;

use ContentAgent\AgentException;
use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;

/**
 * Lesender Zugriff auf Dateien in Media Sources, mit den Rechten des Benutzers.
 */
class Library
{
    public const IMAGE_TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** @var array<int, modMediaSource> */
    private array $sources = [];

    public function __construct(private modX $modx, private ?\ContentBlocks $cb)
    {
    }

    /** Media Source eines ContentBlocks-Felds, sonst der Standard von ContentBlocks bzw. MODX. */
    public function sourceIdFor(?array $field = null): int
    {
        $id = (int) ($field['properties']['source'] ?? 0);
        $id = $id ?: (int) ($this->cb ? $this->cb->getOption('contentblocks.image.source', null, 0) : 0);

        return $id ?: (int) $this->modx->getOption('default_media_source', null, 1);
    }

    public function source(int $id): modMediaSource
    {
        if (isset($this->sources[$id])) {
            return $this->sources[$id];
        }
        /** @var modMediaSource|null $source */
        $source = $this->modx->getObject(modMediaSource::class, $id);
        if (!$source || !$source->checkPolicy('view')) {
            throw new AgentException(AgentException::DENIED, 'Kein Zugriff auf die Media Source ' . $id . '.');
        }
        $source->getWorkingContext();
        if (!$source->initialize()) {
            throw new AgentException(AgentException::FAILED, 'Die Media Source ' . $id . ' ist nicht erreichbar.');
        }

        return $this->sources[$id] = $source;
    }

    /** Sucht das Bild zu einer Adresse aus list_media, einem Upload oder einem vorhandenen Block. */
    public function image(string $url, int $sourceId): Image
    {
        $source = $this->source($sourceId);
        $path = $this->pathFromUrl($url, $source);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, self::IMAGE_TYPES, true)) {
            throw AgentException::invalid('Kein unterstütztes Bildformat: ' . basename($path));
        }
        $file = $source->getObjectContents($path);
        $source->errors = [];
        $content = is_array($file) ? (string) ($file['content'] ?? '') : '';
        $size = $content !== '' ? @getimagesizefromstring($content) : false;
        if (!$size) {
            throw new AgentException(AgentException::NOT_FOUND, 'Bild nicht gefunden: ' . $path . '. Nur Bilder aus der Media Source der Website sind möglich.');
        }

        return new Image($sourceId, $path, $this->cleanUrl($source->getObjectUrl($path)), $size[0], $size[1], strlen($content), $extension);
    }

    /** Bilder in einem Ordner, ohne Unterordner. */
    public function images(string $folder, ?int $sourceId, int $limit, int $offset): array
    {
        if (!$this->modx->hasPermission('file_list')) {
            throw new AgentException(AgentException::DENIED, 'Du darfst keine Dateien auflisten.');
        }
        $source = $this->source($sourceId ?? $this->sourceIdFor());
        $folder = self::cleanPath($folder);
        $base = $folder === '' ? '/' : $folder . '/';
        $files = [];
        foreach ((array) $source->getObjectsInContainer($base) as $file) {
            $name = (string) ($file['name'] ?? '');
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGE_TYPES, true)) {
                continue;
            }
            $path = ltrim($base . $name, '/');
            $files[] = ['name' => $name, 'url' => $this->cleanUrl($source->getObjectUrl($path)), 'width' => (int) ($file['image_width'] ?? 0), 'height' => (int) ($file['image_height'] ?? 0), 'size' => (int) ($file['size'] ?? 0)];
        }
        $folders = [];
        foreach ((array) $source->getContainerList($base) as $item) {
            if (($item['type'] ?? '') === 'dir') {
                $folders[] = trim($folder . '/' . trim((string) $item['text'], '/'), '/');
            }
        }
        $source->errors = [];

        return ['source' => (int) $source->get('id'), 'folder' => $folder, 'folders' => $folders, 'total' => count($files), 'images' => array_slice($files, $offset, $limit)];
    }

    public static function cleanPath(string $path): string
    {
        $path = trim(str_replace('\\', '/', rawurldecode($path)), '/ ');
        foreach (explode('/', $path) as $part) {
            if ($part === '..' || $part === '.' || str_contains($part, "\0")) {
                throw AgentException::invalid('Ungültiger Pfad.');
            }
        }

        return $path;
    }

    private function pathFromUrl(string $url, modMediaSource $source): string
    {
        $siteUrl = (string) $this->modx->getOption('site_url');
        if (str_starts_with($url, $siteUrl)) {
            $url = substr($url, strlen($siteUrl));
        }
        if (preg_match('~^([a-z][a-z0-9+.\-]*:|//)~i', $url)) {
            $base = (string) $source->getBaseUrl();
            if ($base === '' || !str_starts_with($url, $base)) {
                throw AgentException::invalid('Externe Bilder sind nicht möglich. Das Bild muss zuerst in die Website hochgeladen werden.');
            }
        }
        $url = ltrim((string) preg_replace('/[?#].*$/', '', $url), '/');
        $base = ltrim((string) $source->getBaseUrl(), '/');
        if ($base !== '' && str_starts_with($url, $base)) {
            $url = substr($url, strlen($base));
        }

        return self::cleanPath($url);
    }

    private function cleanUrl(string $url): string
    {
        return preg_replace('~(?<!:)/{2,}~', '/', $url);
    }
}
