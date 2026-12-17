<?php

namespace ContentAgent\Http;

use ContentAgent\AgentException;
use ContentAgent\Mcp\Endpoint;
use ContentAgent\Media\Uploads;
use ContentAgent\Security\AgentModX;
use ContentAgent\Security\Tokens;
use ContentAgent\Service;
use ContentAgent\Support\Lock;
use ContentAgent\Support\Urls;

/**
 * Anfragen der Upload-Seite: status, file und done. Das Token kommt im Header X-Upload-Token,
 * das Geheimnis des Browsers im Cookie.
 */
class UploadEndpoint
{
    private const COOKIE = 'contentagent_upload';

    public function __construct(private AgentModX $modx)
    {
    }

    /** @param array<string, string> $headers */
    public function handle(array $headers, string $action, array $file, array $cookies): Reply
    {
        $secret = $headers['x-upload-token'] ?? '';
        $start = microtime(true);
        $service = null;
        $cookie = self::COOKIE . '_' . substr(hash('sha256', $secret), 0, 12);
        $browser = is_string($cookies[$cookie] ?? null) ? $cookies[$cookie] : '';
        try {
            // nacheinander, sonst könnten gleichzeitige Anfragen die Grenzen oder die Bindung umgehen
            if (!Lock::acquire($this->modx, 'upload_' . $secret, 60)) {
                throw new AgentException(AgentException::FAILED, 'Der Server ist beschäftigt. Bitte noch einmal versuchen.');
            }
            $upload = Uploads::find($this->modx, $secret, $browser);
            if ((new Tokens($this->modx))->isRevoked((int) $upload->get('connection_id'))) {
                throw new AgentException(AgentException::DENIED, 'Dieser Link ist nicht mehr gültig.');
            }
            try {
                $this->modx->actAs((int) $upload->get('user_id'));
            } catch (\RuntimeException) {
                throw new AgentException(AgentException::DENIED, 'Dieser Link ist nicht mehr gültig.');
            }
            if (!$this->modx->hasPermission('frames') || !$this->modx->hasPermission(Endpoint::PERMISSION)) {
                throw new AgentException(AgentException::DENIED, 'Dieser Link ist nicht mehr gültig.');
            }
            $service = new Service($this->modx, (int) $upload->get('connection_id'));
            $uploads = $service->uploads();
            if ($action === 'status') {
                return new Reply(200, $uploads->describe($upload));
            }
            $set = [];
            if ($new = $uploads->claim($upload)) {
                $set['Set-Cookie'] = $cookie . '=' . $new . '; Path=' . MODX_ASSETS_URL . 'components/contentagent/; Max-Age=3600; HttpOnly; SameSite=Strict'
                    . (Urls::isHttps($this->modx) ? '; Secure' : '');
            }
            if ($action === 'done') {
                $uploads->finish($upload);

                return new Reply(200, ['done' => true], $set);
            }
            if ($action !== 'file') {
                return new Reply(400, ['message' => 'Unbekannte Anfrage.']);
            }
            try {
                $entry = $uploads->add($upload, $file);
            } catch (AgentException $e) {
                $service->log('upload', (int) $upload->get('resource_id'), $e->reason, $e->getMessage(), microtime(true) - $start);

                return new Reply(422, ['error' => $e->reason, 'message' => $e->getMessage()], $set);
            }
            $service->log('upload', (int) $upload->get('resource_id'), 'ok', $entry['url'], microtime(true) - $start);

            return new Reply(200, $entry, $set);
        } catch (AgentException $e) {
            // der Link selbst gilt nicht (mehr)
            return new Reply(403, ['error' => $e->reason, 'message' => $e->getMessage(), 'closed' => $e->reason !== AgentException::FAILED]);
        }
    }
}
