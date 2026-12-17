<?php

namespace ContentAgent\Support;

use MODX\Revolution\modX;

/**
 * Sperre in der Datenbank, damit gleichzeitige Anfragen nacheinander laufen.
 * Frei wird sie am Ende der Anfrage mit der Datenbankverbindung.
 */
final class Lock
{
    public static function acquire(modX $modx, string $name, int $seconds): bool
    {
        // MySQL erlaubt 64 Zeichen, und Sperren gelten für den ganzen Datenbankserver
        $name = 'contentagent_' . substr(hash('sha256', $modx->getOption('dbname') . '|' . $name), 0, 50);
        $statement = $modx->query('SELECT GET_LOCK(' . $modx->quote($name) . ', ' . $seconds . ')');

        return $statement && (int) $statement->fetchColumn() === 1;
    }
}
