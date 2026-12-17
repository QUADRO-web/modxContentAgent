<?php

namespace ContentAgent;

/**
 * Fehler, den der Agent verstehen und dem Redakteur erklären soll. Der Text geht nach außen,
 * deshalb keine Pfade oder internen Details hineinschreiben.
 */
class AgentException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const DENIED = 'permission_denied';
    public const INVALID = 'invalid_input';
    public const CONFLICT = 'conflict';
    public const LOCKED = 'locked';
    public const CONFIRM = 'confirmation_required';
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $message, array $details = []): self
    {
        return new self(self::INVALID, $message, $details);
    }
}
