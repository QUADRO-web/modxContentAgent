<?php

namespace ContentAgent;

use ContentAgent\ContentBlocks\Catalog;
use ContentAgent\ContentBlocks\Crops;
use ContentAgent\ContentBlocks\FieldValue;
use ContentAgent\Media\Library;
use ContentAgent\Media\Optimizer;
use ContentAgent\Media\Uploads;
use ContentAgent\Model\LogEntry;
use ContentAgent\Resource\Resources;
use ContentAgent\Security\Html;
use ContentAgent\Support\Cleanup;
use ContentAgent\Support\Json;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;

/**
 * Einstiegspunkt: hält die Teile des Extras für einen Aufruf zusammen.
 */
class Service
{
    public const VERSION = '1.0.0';

    private ?\ContentBlocks $cb = null;
    private bool $cbLoaded = false;
    private array $parts = [];

    public function __construct(public readonly modX $modx, public readonly int $connectionId = 0)
    {
        $modx->getService('lexicon', \MODX\Revolution\modLexicon::class);
        $modx->getService('error', \MODX\Revolution\Error\modError::class);
        $modx->lexicon->load('core:default', 'core:resource', 'core:file', 'contentblocks:default');
    }

    /** null, wenn ContentBlocks nicht installiert ist */
    public function contentBlocks(): ?\ContentBlocks
    {
        if (!$this->cbLoaded) {
            $this->cbLoaded = true;
            $path = $this->modx->getOption('contentblocks.core_path', null, MODX_CORE_PATH . 'components/contentblocks/') . 'model/contentblocks/';
            $service = is_file($path . 'contentblocks.class.php') ? $this->modx->getService('contentblocks', 'ContentBlocks', $path) : null;
            $this->cb = $service instanceof \ContentBlocks ? $service : null;
        }

        return $this->cb;
    }

    public function catalog(): Catalog
    {
        return $this->parts['catalog'] ??= new Catalog($this->modx, $this->contentBlocks());
    }

    public function html(): Html
    {
        return $this->parts['html'] ??= new Html();
    }

    public function library(): Library
    {
        return $this->parts['library'] ??= new Library($this->modx, $this->contentBlocks());
    }

    public function optimizer(): Optimizer
    {
        return $this->parts['optimizer'] ??= new Optimizer($this->modx);
    }

    public function values(): FieldValue
    {
        return $this->parts['values'] ??= new FieldValue($this->catalog(), $this->html(), $this->library(), new Crops($this->modx, $this->contentBlocks(), $this->library(), $this->optimizer()));
    }

    public function uploads(): Uploads
    {
        return $this->parts['uploads'] ??= new Uploads($this, $this->modx);
    }

    public function resources(): Resources
    {
        return $this->parts['resources'] ??= new Resources($this, $this->modx);
    }

    /** Eintrag im Protokoll, im Namen des aktuellen Benutzers. */
    public function log(string $action, int $resourceId, string $status, string $summary, float $seconds = 0): void
    {
        $entry = $this->modx->newObject(LogEntry::class);
        $entry->fromArray([
            'createdon' => time(),
            'user_id' => (int) $this->modx->user->get('id'),
            'connection_id' => $this->connectionId,
            'tool' => $action,
            'resource_id' => max(0, $resourceId),
            'status' => $status,
            'summary' => mb_substr($summary, 0, 5000),
            'duration' => (int) round($seconds * 1000),
        ]);
        if (!$entry->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Protokolleintrag für ' . $action . ' konnte nicht gespeichert werden.');
        }
        Cleanup::daily($this->modx);
    }

    /** Hat der aktuelle Benutzer in der letzten Minute zu viele Aufrufe gestellt? Schützt vor Endlosschleifen eines Agenten. */
    public function limitReached(): bool
    {
        $limit = (int) $this->modx->getOption('contentagent.calls_per_minute', null, 120);

        return $limit > 0 && $this->modx->getCount(LogEntry::class, [
            'user_id' => (int) $this->modx->user->get('id'),
            'createdon:>' => date('Y-m-d H:i:s', time() - 60),
        ]) >= $limit;
    }

    /** Hinweise aus der letzten Änderung. @return string[] */
    public function warnings(): array
    {
        return isset($this->parts['values']) ? array_values(array_unique($this->parts['values']->warnings)) : [];
    }

    /** Startblöcke, die ContentBlocks einer neuen Seite mit diesem Template gibt. */
    public function defaultBlocks(modResource $resource): string
    {
        $canvas = $this->contentBlocks()?->getDefaultCanvas($resource, '');

        return is_array($canvas) && $canvas ? Json::encode($canvas) : '';
    }
}
