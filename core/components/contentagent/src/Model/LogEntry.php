<?php
namespace ContentAgent\Model;

use xPDO\xPDO;

/**
 * Class LogEntry
 *
 * @property string $createdon
 * @property integer $user_id
 * @property integer $token_id
 * @property string $tool
 * @property integer $resource_id
 * @property string $status
 * @property string $summary
 * @property integer $duration
 *
 * @package ContentAgent\Model
 */
class LogEntry extends \xPDO\Om\xPDOSimpleObject
{
}
