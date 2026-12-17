<?php
/**
 * ContentAgent – Übersicht (Extras → ContentAgent): Adresse zum Verbinden, Verbindungen, Protokoll.
 * Oberfläche ohne ExtJS: assets/components/contentagent/mgr/home.js, Daten über mgr.php.
 */

use ContentAgent\Manager\Overview;
use ContentAgent\Support\Urls;
use MODX\Revolution\modExtraManagerController;

class ContentagentHomeManagerController extends modExtraManagerController
{
    public function checkPermissions()
    {
        return (bool) $this->modx->hasPermission('contentagent_use');
    }

    public function getLanguageTopics()
    {
        return ['contentagent:default'];
    }

    public function getPageTitle()
    {
        return 'ContentAgent';
    }

    public function loadCustomCssJs()
    {
        $overview = new Overview($this->modx);
        $assets = MODX_ASSETS_URL . 'components/contentagent/';
        $version = static fn (string $file) => $assets . $file . '?v=' . filemtime(MODX_ASSETS_PATH . 'components/contentagent/' . $file);
        $config = [
            'connector' => $assets . 'mgr.php',
            'token' => $this->modx->user->getUserToken('mgr'),
            'locale' => $this->modx->getOption('cultureKey', null, 'en'),
            'all' => $overview->seesAll(),
            'mcp' => Urls::mcp($this->modx),
            'issuer' => Urls::issuer($this->modx),
            'https' => Urls::isHttps($this->modx),
            'pageUrl' => $this->modx->getOption('manager_url') . '?a=resource/update&id=',
            'users' => $overview->users(),
            'lang' => $this->modx->lexicon->fetch('contentagent.mgr.', true),
        ];
        $this->addCss($version('mgr/home.css'));
        $this->addHtml('<script>window.ContentAgentHome=' . json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . ';</script>');
        $this->addLastJavascript($version('mgr/home.js'));
    }

    public function process(array $scriptProperties = [])
    {
        return '<div class="cta" id="contentagent-home"><h2>ContentAgent</h2></div>';
    }
}
