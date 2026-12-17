<?php

namespace ContentAgent\Manager;

use ContentAgent\Http\OAuthEndpoint;
use ContentAgent\OAuth\Authorization;
use ContentAgent\OAuth\Clients;
use ContentAgent\OAuth\OAuthException;
use ContentAgent\Support\Urls;
use MODX\Revolution\modX;

/**
 * Zustimmungsseite. Läuft im Manager mit dem angemeldeten Benutzer und prüft die Anfrage bei jedem Schritt neu.
 */
class Consent
{
    private string $content = '';

    public function __construct(private modX $modx, private ?Clients $clients = null)
    {
    }

    /**
     * @param array|null $form Felder des Formulars oder null beim ersten Aufruf
     * @return string|null Adresse der Anwendung, zu der es weitergeht, oder null: dann html() anzeigen
     */
    public function handle(string $request, ?array $form): ?string
    {
        $query = json_decode((string) base64_decode(strtr($request, '-_', '+/')), true);
        $query = array_filter(array_intersect_key(is_array($query) ? $query : [], array_flip(OAuthEndpoint::PARAMS)), 'is_string');
        $authorization = new Authorization($this->modx, $this->clients);
        try {
            $client = $authorization->client($query);
        } catch (OAuthException $e) {
            // Rücksprungadresse ungeprüft: Meldung hier zeigen, nicht weiterleiten
            $key = $e->error === 'host_not_allowed' ? 'host' : 'request';
            $this->content = $this->notice($this->text('error_' . $key, ['host' => $e->getMessage()]), $key === 'host' ? '' : $e->getMessage());

            return null;
        }
        try {
            $authorization->validate($query);
        } catch (OAuthException $e) {
            return $authorization->reject($query, $e->error, $e->getMessage());
        }
        if (!$this->modx->hasPermission('contentagent_use')) {
            $this->content = $this->notice($this->text('error_permission', ['user' => $this->modx->user->get('username')]));

            return null;
        }
        $token = (string) $this->modx->user->getUserToken('mgr');
        $expired = false;
        if ($form !== null) {
            if ($token !== '' && is_string($form['token'] ?? null) && hash_equals($token, $form['token'])) {
                return ($form['decision'] ?? '') === 'allow'
                    ? $authorization->approve($query, $client, (int) $this->modx->user->get('id'))
                    : $authorization->reject($query, 'access_denied');
            }
            $expired = true;
        }

        $host = (string) parse_url($query['redirect_uri'], PHP_URL_HOST);
        $local = Urls::isLoopback($host);
        $rows = [
            'app' => $client->get('name'),
            'host' => $local ? $this->text('local') : $host,
            'user' => $this->modx->user->get('username'),
        ];
        $list = '';
        foreach ($rows as $label => $value) {
            $list .= '<dt>' . self::escape($this->text($label)) . '</dt><dd>' . self::escape($value) . '</dd>';
        }
        $this->content = ($expired ? $this->notice($this->text('error_expired')) : '')
            . '<dl>' . $list . '</dl>'
            . '<p>' . self::escape($this->text('scope')) . '</p>'
            . '<p>' . self::escape($this->text('revoke')) . '</p>'
            . ($local ? '<p class="warn">' . self::escape($this->text('local_warning')) . '</p>' : '')
            . '<form method="post"><input type="hidden" name="token" value="' . self::escape($token) . '">'
            . '<button name="decision" value="allow">' . self::escape($this->text('allow')) . '</button>'
            . '<button name="decision" value="deny" class="plain">' . self::escape($this->text('deny')) . '</button></form>';

        return null;
    }

    public function html(): string
    {
        $assets = MODX_ASSETS_URL . 'components/contentagent/';
        $css = '';
        foreach (['page.css', 'mgr/authorize.css'] as $file) {
            $css .= '<link rel="stylesheet" href="' . self::escape($assets . $file) . '?v=' . filemtime(MODX_ASSETS_PATH . 'components/contentagent/' . $file) . '">';
        }
        $title = self::escape($this->text('title'));

        return '<!doctype html><html lang="' . self::escape((string) $this->modx->getOption('cultureKey', null, 'en')) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title>' . $css . '</head><body><main><header>'
            . '<p class="site">' . self::escape((string) $this->modx->getOption('site_name')) . '</p><h1>' . $title . '</h1></header>'
            . $this->content . '</main></body></html>';
    }

    private function notice(string $text, string $detail = ''): string
    {
        return '<div class="notice bad" role="alert">' . self::escape($text) . ($detail !== '' ? '<br><small>' . self::escape($detail) . '</small>' : '') . '</div>';
    }

    private function text(string $key, array $values = []): string
    {
        return (string) $this->modx->lexicon('contentagent.consent.' . $key, $values);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
