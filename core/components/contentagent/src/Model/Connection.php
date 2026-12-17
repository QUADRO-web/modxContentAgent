<?php
namespace ContentAgent\Model;

use xPDO\xPDO;

/**
 * Class Connection
 *
 * @property integer $user_id
 * @property string $client_id
 * @property string $client_name
 * @property string $host
 * @property string $createdon
 * @property string $usedon
 * @property string $expireson
 * @property string $revokedon
 *
 * @package ContentAgent\Model
 */
class Connection extends \xPDO\Om\xPDOSimpleObject
{
}
