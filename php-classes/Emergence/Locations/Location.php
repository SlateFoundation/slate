<?php

namespace Emergence\Locations;

use HandleBehavior;
use NestingBehavior;

class Location extends \VersionedRecord
{
    // VersionedRecord configuration
    public static $historyTable = 'history_locations';

    // ActiveRecord configuration
    public static $tableName = 'locations';

    // rows looked up by ID/handle are kept in the shared cache across
    // requests; any write to the table through this instance retires them
    public static $useCache = true;
    public static $singularNoun = 'location';
    public static $pluralNoun = 'locations';
    public static $collectionRoute = '/locations';

    // required for shared-table subclassing support
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    public static $fields = [
        'Title' => [
            'fulltext' => true
        ]
        ,'Handle' => [
            'unique' => true
        ]
        ,'Status' => [
            'type' => 'enum'
            ,'values' => ['Hidden','Live','Deleted']
            ,'default' => 'Live'
        ]
        ,'Description' => [
            'type' => 'clob'
            ,'fulltext' => true
            ,'notnull' => false
        ]
        ,'ParentID' => [
            'type' => 'uint'
            ,'notnull' => false
        ]
        ,'Left' => [
            'type' => 'uint'
            ,'notnull' => false
            ,'unique' => true
        ]
        ,'Right' => [
            'type' => 'uint'
            ,'notnull' => false
        ]
    ];

    public static $relationships = [
        'Parent' => [
            'type' => 'one-one'
            ,'class' => self::class
        ]
    ];

    public static $dynamicFields = [
        'Parent'
    ];


    public static function getOrCreateByHandle($handle, $save = false, array $defaults = [])
    {
        $handle = HandleBehavior::transformText($handle);

        if ($Location = static::getByHandle($handle)) {
            return $Location;
        }
        return static::create(array_merge($defaults, [
            'Title' => empty($defaults['Title']) ? $handle : $defaults['Title'],
            'Handle' => $handle
        ]), $save);
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate();

        $this->_validator->validate([
            'field' => 'Title'
            ,'errorMessage' => 'A title is required'
        ]);

        // implement handles
        HandleBehavior::onValidate($this, $this->_validator);

        // save results
        return $this->finishValidation();
    }

    public function destroy()
    {
        parent::destroy();

        NestingBehavior::onDestroy($this);
    }

    public function save($deep = true)
    {
        // implement handles
        HandleBehavior::onSave($this);

        NestingBehavior::onSave($this);

        // call parent
        parent::save($deep);
    }
}
