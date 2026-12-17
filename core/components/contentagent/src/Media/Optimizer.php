<?php

namespace ContentAgent\Media;

use MODX\Revolution\modPlugin;
use MODX\Revolution\modX;

/**
 * Verkleinert Zuschnitte über ImageOptim. Das Plugin ImageOptimOnUpload erreicht nur hochgeladene Dateien,
 * Zuschnitte lösen in MODX kein Upload-Event aus. Genutzt werden Zugang und Einstellungen des Plugins, und nur,
 * wenn es auf dieser Website aktiv ist. Geht etwas schief, bleibt die Datei, wie sie ist.
 */
class Optimizer
{
    private const URL = 'https://im2.io/';
    private const TIMEOUT = 25;
    /** Danach wird in diesem Aufruf nichts mehr optimiert, damit der Agent nicht zu lange wartet */
    private const BUDGET = 45;

    private float $spent = 0;
    private ?bool $active = null;

    /** @var callable(string, string[]): array<int, string> */
    private $send;

    public function __construct(private modX $modx, ?callable $send = null)
    {
        $this->send = $send ?? self::send(...);
    }

    public function active(): bool
    {
        return $this->active ??= (bool) $this->modx->getOption('contentagent.optimize_crops', null, true)
            && trim((string) $this->modx->getOption('imageoptimonupload.username', null, '')) !== ''
            && $this->modx->getCount(modPlugin::class, ['name' => 'imageOptimOnUpload', 'disabled' => false]) > 0;
    }

    /** @param string[] $files absolute Pfade */
    public function optimize(array $files): void
    {
        if (!$files || !$this->active() || $this->spent > self::BUDGET) {
            return;
        }
        $types = array_map('trim', explode(',', strtolower((string) $this->modx->getOption('imageoptimonupload.filetypes', null, ''))));
        $files = array_values(array_filter($files, static fn (string $file) => is_file($file) && is_writable($file)
            && in_array(str_replace('image/', '', (string) (@getimagesize($file)['mime'] ?? '')), $types, true)));
        $options = trim((string) $this->modx->getOption('imageoptimonupload.options', null, ''), '/ ') ?: 'full';
        $start = microtime(true);
        $results = $files ? ($this->send)(self::URL . rawurlencode(trim((string) $this->modx->getOption('imageoptimonupload.username'))) . '/' . $options, $files) : [];
        $this->spent += microtime(true) - $start;
        foreach ($files as $i => $file) {
            $before = getimagesize($file);
            $after = @getimagesizefromstring($results[$i] ?? '');
            // nur übernehmen, was dasselbe Bild in kleiner sein kann
            if (!$after || [$after[0], $after[1], $after[2]] !== [$before[0], $before[1], $before[2]]) {
                $this->modx->log(modX::LOG_LEVEL_WARN, '[ContentAgent] ImageOptim hat ' . basename($file) . ' nicht optimiert, das Bild bleibt unverändert.');
            } elseif (strlen($results[$i]) < filesize($file)) {
                $temp = $file . '.' . bin2hex(random_bytes(4));
                if (file_put_contents($temp, $results[$i]) === strlen($results[$i])) {
                    chmod($temp, fileperms($file) & 0777);
                    rename($temp, $file);
                } else {
                    @unlink($temp);
                }
                clearstatcache(true, $file);
            }
        }
    }

    /** Alle Dateien gleichzeitig senden. @return array<int, string> Antworten, leer bei einem Fehler */
    private static function send(string $url, array $files): array
    {
        if (!function_exists('curl_multi_init')) {
            return [];
        }
        $multi = curl_multi_init();
        $handles = [];
        foreach ($files as $i => $file) {
            $handles[$i] = curl_init($url);
            curl_setopt_array($handles[$i], [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_POSTFIELDS => ['file' => new \CURLFile($file)],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::TIMEOUT,
            ]);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi);
            }
        } while ($running && $status === CURLM_OK);

        return array_map(static fn ($handle) => curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 ? (string) curl_multi_getcontent($handle) : '', $handles);
    }
}
