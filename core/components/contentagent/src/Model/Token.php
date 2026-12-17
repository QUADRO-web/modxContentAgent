<?php
namespace ContentAgent\Model;

use xPDO\xPDO;

/**
 * Class Token
 *
 * @property string $hash
 * @property integer $user_id
 * @property string $name
 * @property string $createdon
 * @property string $expireson
 * @property string $usedon
 * @property string $revokedon
 *
 * @package ContentAgent\Model
 */
class Token extends \xPDO\Om\xPDOSimpleObject
{
}
