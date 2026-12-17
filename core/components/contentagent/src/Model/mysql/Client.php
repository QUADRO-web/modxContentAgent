<?php
namespace ContentAgent\Model\mysql;

use xPDO\xPDO;

class Client extends \ContentAgent\Model\Client
{

    public static $metaMap = array (
        'package' => 'ContentAgent\\Model\\',
        'version' => '3.0',
        'table' => 'contentagent_clients',
        'extends' => 'xPDO\\Om\\xPDOSimpleObject',
        'tableMeta' => 
        array (
            'engine' => 'InnoDB',
        ),
        'fields' => 
        array (
            'client_id' => '',
            'name' => '',
            'redirect_uris' => NULL,
            'createdon' => NULL,
            'fetchedon' => NULL,
        ),
        'fieldMeta' => 
        array (
            'client_id' => 
            array (
                'dbtype' => 'varchar',
                'precision' => '191',
                'phptype' => 'string',
                'null' => false,
                'default' => '',
                'index' => 'unique',
            ),
            'name' => 
            array (
                'dbtype' => 'varchar',
                'precision' => '100',
                'phptype' => 'string',
                'null' => false,
                'default' => '',
            ),
            'redirect_uris' => 
            array (
                'dbtype' => 'text',
                'phptype' => 'json',
                'null' => true,
            ),
            'createdon' => 
            array (
                'dbtype' => 'datetime',
                'phptype' => 'datetime',
                'null' => true,
            ),
            'fetchedon' => 
            array (
                'dbtype' => 'datetime',
                'phptype' => 'datetime',
                'null' => true,
            ),
        ),
        'indexes' => 
        array (
            'client_id' => 
            array (
                'alias' => 'client_id',
                'primary' => false,
                'unique' => true,
                'type' => 'BTREE',
                'columns' => 
                array (
                    'client_id' => 
                    array (
                        'length' => '',
                        'collation' => 'A',
                        'null' => false,
                    ),
                ),
            ),
        ),
    );

}
