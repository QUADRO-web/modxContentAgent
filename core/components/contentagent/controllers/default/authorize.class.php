<?php
/**
 * ContentAgent – Zustimmung, bevor sich eine Anwendung mit dem eigenen Benutzer verbindet.
 * Eigene Seite ohne Manager-Rahmen. Wer nicht angemeldet ist, sieht vorher den normalen MODX-Login.
 */

use ContentAgent\Manager\Consent;
use MODX\Revolution\modExtraManagerController;

class ContentagentAuthorizeManagerController extends modExtraManagerController
{
    public $loadHeader = false;
    public $loadFooter = false;
    public $loadBaseJavascript = false;

    public function getLanguageTopics()
    {
        return ['contentagent:default'];
    }

    public function process(array $scriptProperties = [])
    {
        $consent = new Consent($this->modx);
        $url = $consent->handle((string) ($_GET['request'] ?? ''), $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : null);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if ($url !== null) {
            header('Location: ' . $url, true, 303);
            exit;
        }
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('X-Frame-Options: DENY');

        return $consent->html();
    }
}
