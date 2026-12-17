<?php

namespace ContentAgent\Support;

use ContentAgent\Model\Code;
use ContentAgent\Model\Connection;
use ContentAgent\Model\LogEntry;
use ContentAgent\Model\Token;
use ContentAgent\Model\Upload;
use MODX\Revolution\modX;
use xPDO\xPDO;

/**
 * Räumt einmal am Tag die eigenen Tabellen auf, angestoßen vom ersten Aufruf des Tages. Ein Cronjob ist nicht nötig.
 * Seiten und Bilder bleiben unberührt.
 */
final class Cleanup
{
    private const UPLOAD_DAYS = 30;

    public static function daily(modX $modx): void
    {
        $options = [xPDO::OPT_CACHE_KEY => 'contentagent'];
        $cache = $modx->getCacheManager();
        if ($cache->get('cleanup', $options)) {
            return;
        }
        $cache->set('cleanup', time(), 86400, $options);
        self::run($modx);
    }

    public static function run(modX $modx): void
    {
        $before = static fn (int $days) => date('Y-m-d H:i:s', time() - $days * 86400);
        $modx->removeCollection(Token::class, ['expireson:<' => $before(0)]);
        $modx->removeCollection(Code::class, ['createdon:<' => $before(1)]);
        $modx->removeCollection(Upload::class, ['expireson:<' => $before(self::UPLOAD_DAYS)]);
        $days = (int) $modx->getOption('contentagent.log_days', null, 180);
        if ($days > 0) {
            $modx->removeCollection(LogEntry::class, ['createdon:<' => $before($days)]);
            // erst mit den letzten Einträgen, das Protokoll nennt die Anwendung
            $modx->removeCollection(Connection::class, ['expireson:<' => $before($days)]);
        }
    }
}
