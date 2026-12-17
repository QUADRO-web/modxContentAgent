<?php

namespace ContentAgent\ContentBlocks;

use ContentAgent\AgentException;
use ContentAgent\Media\Image;
use ContentAgent\Media\Library;
use ContentAgent\Media\Optimizer;
use MODX\Revolution\modX;

/**
 * Erzeugt die Zuschnitte, die ein Bildfeld in ContentBlocks verlangt. Im Manager passiert das erst
 * im Zuschnitt-Fenster; Format und Prozessor sind dieselben.
 */
class Crops
{
    public const INPUTS = ['image', 'image_with_title', 'gallery'];

    public function __construct(private modX $modx, private \ContentBlocks $cb, private Library $library, private Optimizer $optimizer)
    {
    }

    /**
     * Zuschnitte eines Felds, z. B. "standard:width=2500,aspect=1|mobile:width=1000,aspect=2".
     *
     * @return array<string, array<string, float>>
     */
    public static function definitions(array $field): array
    {
        $result = [];
        if (!in_array($field['input'], self::INPUTS, true)) {
            return $result;
        }
        foreach (explode('|', (string) ($field['properties']['crops'] ?? '')) as $definition) {
            [$key, $options] = explode(':', trim($definition), 2) + [1 => ''];
            if (trim($key) === '') {
                continue;
            }
            $result[trim($key)] = [];
            foreach (explode(',', $options) as $option) {
                [$name, $value] = explode('=', $option, 2) + [1 => ''];
                if (trim($name) !== '' && is_numeric(trim($value))) {
                    $result[trim($key)][trim($name)] = (float) $value;
                }
            }
        }

        return $result;
    }

    /**
     * Ausschnitt und Zielgröße. Zielbreite und -höhe werden immer beide berechnet: Fehlt eine, nimmt
     * ContentBlocks das Seitenverhältnis des Originals und verzerrt das Bild.
     *
     * @param array{x: float, y: float} $focus wichtigster Punkt im Bild, 0 bis 1
     * @return array{x: int, y: int, width: int, height: int, targetWidth: int, targetHeight: int}
     */
    public static function rectangle(array $definition, int $imageWidth, int $imageHeight, array $focus = ['x' => 0.5, 'y' => 0.5]): array
    {
        $width = (float) ($definition['width'] ?? 0);
        $height = (float) ($definition['height'] ?? 0);
        $aspect = (float) ($definition['aspect'] ?? 0);
        if ($aspect <= 0 && $width > 0 && $height > 0) {
            $aspect = $width / $height;
        }
        if ($aspect <= 0) {
            $aspect = (float) ($definition['default_aspect'] ?? 0);
        }
        if ($aspect <= 0) {
            $aspect = $imageWidth / $imageHeight;
        }

        $cropWidth = $imageWidth;
        $cropHeight = (int) round($imageWidth / $aspect);
        if ($cropHeight > $imageHeight) {
            $cropHeight = $imageHeight;
            $cropWidth = min($imageWidth, (int) round($imageHeight * $aspect));
        }
        $cropWidth = max(1, $cropWidth);
        $cropHeight = max(1, $cropHeight);
        $x = (int) round($focus['x'] * $imageWidth - $cropWidth / 2);
        $y = (int) round($focus['y'] * $imageHeight - $cropHeight / 2);

        if ($width > 0 && $height <= 0) {
            $height = $width / $aspect;
        } elseif ($height > 0 && $width <= 0) {
            $width = $height * $aspect;
        }

        return [
            'x' => max(0, min($x, $imageWidth - $cropWidth)),
            'y' => max(0, min($y, $imageHeight - $cropHeight)),
            'width' => $cropWidth,
            'height' => $cropHeight,
            'targetWidth' => max(1, (int) round($width > 0 ? $width : $cropWidth)),
            'targetHeight' => max(1, (int) round($height > 0 ? $height : $cropHeight)),
        ];
    }

    /** Wie groß ein Bild mindestens sein muss, damit kein Zuschnitt unscharf wird. @return array{0: int, 1: int}|null */
    public static function minimumSize(array $field): ?array
    {
        $size = [0, 0];
        foreach (self::definitions($field) as $definition) {
            $width = $definition['width'] ?? 0;
            $height = $definition['height'] ?? 0;
            if ($aspect = $definition['aspect'] ?? 0) {
                $width = $width ?: $height * $aspect;
                $height = $height ?: $width / $aspect;
            }
            $size = [max($size[0], (int) round($width)), max($size[1], (int) round($height))];
        }

        return array_filter($size) ? $size : null;
    }

    /**
     * Erzeugt alle Zuschnitte für ein Bild in diesem Feld.
     *
     * @param string[] $warnings
     */
    public function create(array $field, Image $image, array $focus, int $resourceId, array &$warnings): \stdClass
    {
        $crops = new \stdClass();
        $files = [];
        foreach (self::definitions($field) as $key => $definition) {
            $rect = self::rectangle($definition, $image->width, $image->height, $focus);
            if ($rect['targetWidth'] > $rect['width'] || $rect['targetHeight'] > $rect['height']) {
                $warnings[] = sprintf(
                    'Bild %s ist für den Zuschnitt „%s“ zu klein (%d × %d px, gebraucht %d × %d px) und wirkt dort unscharf.',
                    basename($image->path), $key, $rect['width'], $rect['height'], $rect['targetWidth'], $rect['targetHeight']
                );
            }
            $this->library->reserveMemory($image->width, $image->height);
            $response = $this->modx->runProcessor('content/image/crop', [
                'file' => $image->url,
                'field' => $field['id'],
                'source' => $image->sourceId,
                'resource' => $resourceId,
                'crop' => $key,
                'x' => $rect['x'],
                'y' => $rect['y'],
                'width' => $rect['width'],
                'height' => $rect['height'],
                'target_width' => $rect['targetWidth'],
                'target_height' => $rect['targetHeight'],
            ], ['processors_path' => $this->cb->config['corePath'] . 'processors/']);
            $url = $response && !$response->isError() ? (string) ($response->getObject()['url'] ?? '') : '';
            if ($url === '') {
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Zuschnitt ' . $key . ' für ' . $image->path . ': ' . ($response ? $response->getMessage() : 'keine Antwort'));
                throw new AgentException(AgentException::FAILED, 'Der Zuschnitt „' . $key . '“ für ' . basename($image->path) . ' konnte nicht erzeugt werden. Es wurde nichts gespeichert.');
            }
            $crops->{$key} = (object) [
                'height' => $rect['height'],
                'rotate' => 0,
                'width' => $rect['width'],
                'x' => $rect['x'],
                'y' => $rect['y'],
                'targetWidth' => $rect['targetWidth'],
                'targetHeight' => $rect['targetHeight'],
                'url' => $url,
            ];
            $files[] = $this->library->localPath($url, $image->sourceId);
        }
        $this->optimizer->optimize(array_filter($files));

        return $crops;
    }

    /** Sind alle verlangten Zuschnitte schon da? */
    public static function complete(array $field, mixed $crops): bool
    {
        $crops = (array) $crops;
        foreach (array_keys(self::definitions($field)) as $key) {
            if (empty($crops[$key]->url)) {
                return false;
            }
        }

        return true;
    }
}
