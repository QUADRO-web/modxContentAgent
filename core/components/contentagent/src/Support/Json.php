<?php

namespace ContentAgent\Support;

final class Json
{
    /** Wie JSON.stringify im Manager, damit unveränderte Inhalte gleich bleiben. */
    public static function encode(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** Objekte bleiben Objekte: {} darf nicht zu [] werden, sonst gehen im Manager Zuschnitte verloren. */
    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    /** Einstellungen von ContentBlocks: leere oder kaputte Werte zählen als leer. */
    public static function config(mixed $json): array
    {
        $data = is_array($json) ? $json : json_decode((string) $json, true);

        return is_array($data) ? $data : [];
    }
}
