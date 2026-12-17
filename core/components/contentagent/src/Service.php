<?php

namespace ContentAgent;

use ContentAgent\ContentBlocks\Catalog;
use ContentAgent\ContentBlocks\Crops;
use ContentAgent\ContentBlocks\FieldValue;
use ContentAgent\Media\Library;
use ContentAgent\Resource\Resources;
use ContentAgent\Security\Html;
use ContentAgent\Support\Json;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;

/**
 * Einstiegspunkt: hält die Teile des Extras für einen Aufruf zusammen.
 */
class Service
{
    public const VERSION = '0.1.0';

    private ?\ContentBlocks $cb = null;
    private bool $cbLoaded = false;
    private array $parts = [];

    public function __construct(public readonly modX $modx)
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

    public function values(): FieldValue
    {
        return $this->parts['values'] ??= new FieldValue($this->catalog(), $this->html(), $this->library(), new Crops($this->modx, $this->contentBlocks()));
    }

    public function resources(): Resources
    {
        return $this->parts['resources'] ??= new Resources($this, $this->modx);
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
