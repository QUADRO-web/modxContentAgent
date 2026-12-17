<?php
namespace ContentAgent\Model;

use xPDO\xPDO;

/**
 * Class Upload
 *
 * @property string $hash
 * @property string $browser
 * @property integer $user_id
 * @property integer $token_id
 * @property integer $field_id
 * @property integer $resource_id
 * @property string $folder
 * @property integer $max_files
 * @property array $files
 * @property string $createdon
 * @property string $expireson
 * @property string $doneon
 *
 * @package ContentAgent\Model
 */
class Upload extends \xPDO\Om\xPDOSimpleObject
{
}
