<?php
namespace ContentAgent\Model;

use xPDO\xPDO;

/**
 * Class Code
 *
 * @property string $hash
 * @property integer $user_id
 * @property string $client_id
 * @property string $client_name
 * @property string $redirect_uri
 * @property string $challenge
 * @property string $createdon
 * @property string $expireson
 * @property string $usedon
 * @property integer $connection_id
 *
 * @package ContentAgent\Model
 */
class Code extends \xPDO\Om\xPDOSimpleObject
{
}
