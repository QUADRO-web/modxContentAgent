<?php

namespace ContentAgent\Security;

use MODX\Revolution\modUser;
use MODX\Revolution\modX;

/**
 * modX für Aufrufe ohne Browser-Sitzung.
 *
 * MODX prüft Rechte nur, wenn eine Sitzung läuft (modAccessibleObject::checkPolicy). Ohne Sitzung
 * gibt es alles frei, auch für anonyme Benutzer. Diese Klasse meldet deshalb immer eine laufende
 * Sitzung und hält deren Daten nur im Speicher: keine Cookies, keine Einträge in modx_session.
 */
class AgentModX extends modX
{
    public function getSessionState()
    {
        // vor _initSession() „nicht gestartet“, danach immer „läuft“; nie „nicht verfügbar“
        return $this->_sessionState;
    }

    public function startSession()
    {
        return true;
    }

    protected function _initSession($options = null)
    {
        $_SESSION = [];
        $this->_sessionState = modX::SESSION_STATE_INITIALIZED;
        $this->getUser($this->context ? $this->context->get('key') : 'mgr');
    }

    /**
     * Setzt den Benutzer, in dessen Namen alle weiteren Schritte laufen.
     *
     * @throws \RuntimeException wenn der Benutzer nicht existiert, inaktiv oder gesperrt ist
     */
    public function actAs(int $userId): modUser
    {
        $user = $userId > 0 ? $this->getObject(modUser::class, ['id' => $userId, 'active' => true]) : null;
        $profile = $user ? $user->getOne('Profile') : null;
        $now = time();
        if (!$user || !$profile || $profile->get('blocked')
            || (int) $profile->get('blockeduntil') > $now
            || ((int) $profile->get('blockedafter') > 0 && (int) $profile->get('blockedafter') < $now)
        ) {
            $this->actAsNobody();
            throw new \RuntimeException('user_not_allowed');
        }

        $_SESSION = ['modx.user.contextTokens' => ['mgr' => $userId]];
        $this->user = null;
        $this->getUser('mgr', true);
        if (!$this->user || (int) $this->user->get('id') !== $userId || !$this->user->isAuthenticated('mgr')) {
            $this->actAsNobody();
            throw new \RuntimeException('user_not_allowed');
        }
        // Änderungen an den Rechten gelten sofort, nicht erst nach dem nächsten Login
        $this->user->getAttributes([], 'mgr', true);

        return $this->user;
    }

    private function actAsNobody(): void
    {
        $_SESSION = [];
        $this->user = null;
        $this->getUser('mgr');
    }
}
