<?php

namespace ContentAgent\OAuth;

/** Fehler nach RFC 6749. Die Beschreibung geht an die Anwendung, deshalb auf Englisch. */
class OAuthException extends \RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400)
    {
        parent::__construct($description);
    }
}
