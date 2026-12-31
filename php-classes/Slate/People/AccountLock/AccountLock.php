<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use Emergence\People\Person;

/**
 * One lock of one person's account: open while Ended is null. Created and
 * CreatorID say when and by whom it was locked.
 *
 * Holds hashes, so it must never be passed to a response as a record; see
 * AccountLocker::getState() for what may be shown.
 *
 * @property int $ID
 * @property int|null $Created
 * @property int|null $CreatorID
 * @property int $PersonID
 * @property string $Reason
 * @property string|null $PasswordAtLock
 * @property string|null $CodeHash
 * @property int|null $CodeIssued
 * @property int|null $CodeExpires
 * @property int $CodeTries
 * @property int|null $Ended
 * @property int|null $EndedByID
 * @property string|null $EndedHow
 * @property Person|null $Creator
 *
 * @see specs/behaviors/account-lock.md
 */
class AccountLock extends \ActiveRecord
{
    // ActiveRecord configuration
    public static $tableName = 'account_locks';
    public static $singularNoun = 'account lock';
    public static $pluralNoun = 'account locks';

    // required for shared-table subclassing support
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    public static $fields = [
        'PersonID' => [
            'type' => 'integer',
            'unsigned' => true,
            'index' => true,
        ],
        'Reason' => [
            'type' => 'clob',
        ],
        'PasswordAtLock' => [
            'type' => 'string',
            'notnull' => false,
            'excludeFromData' => true,
            'description' => 'Hash of the password the account had when it was locked',
        ],
        'CodeHash' => [
            'type' => 'string',
            'notnull' => false,
            'excludeFromData' => true,
            'description' => 'Hash of the live unlock code; null when there is none',
        ],
        'CodeIssued' => [
            'type' => 'timestamp',
            'notnull' => false,
        ],
        'CodeExpires' => [
            'type' => 'timestamp',
            'notnull' => false,
        ],
        'CodeTries' => [
            'type' => 'integer',
            'unsigned' => true,
            'default' => 0,
        ],
        'Ended' => [
            'type' => 'timestamp',
            'notnull' => false,
        ],
        'EndedByID' => [
            'type' => 'integer',
            'unsigned' => true,
            'notnull' => false,
        ],
        'EndedHow' => [
            'type' => 'enum',
            'values' => ['code', 'administrator'],
            'notnull' => false,
        ],
    ];

    /**
     * The person's open lock, read from the database
     */
    public static function getOpen(int $personId): ?self
    {
        return static::withoutCache(fn () => static::getByWhere(
            ['PersonID' => $personId, 'Ended IS NULL'],
            ['order' => ['ID' => 'DESC']]
        ));
    }
}
