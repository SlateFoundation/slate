<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use Emergence\People\Person;

/**
 * One entry of the audit trail of account locks. Created and CreatorID say
 * when and by whom. Never holds a code or a hash.
 *
 * @property int $ID
 * @property int|null $Created
 * @property int|null $CreatorID
 * @property int $PersonID
 * @property int $LockID
 * @property string $Type
 * @property string|null $Detail
 * @property int|null $IP
 * @property Person|null $Creator
 *
 * @see specs/behaviors/account-lock.md#audit-trail
 */
class AccountLockEvent extends \ActiveRecord
{
    public const LOCKED = 'locked';
    public const LOCK_REPEATED = 'lock-repeated';
    public const CODE_SENT = 'code-sent';
    public const CODE_NOT_SENT = 'code-not-sent';
    public const CODE_FAILED = 'code-failed';
    public const UNLOCKED = 'unlocked';

    // ActiveRecord configuration
    public static $tableName = 'account_lock_events';
    public static $singularNoun = 'account lock event';
    public static $pluralNoun = 'account lock events';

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
        'LockID' => [
            'type' => 'integer',
            'unsigned' => true,
        ],
        'Type' => [
            'type' => 'enum',
            'values' => [
                self::LOCKED,
                self::LOCK_REPEATED,
                self::CODE_SENT,
                self::CODE_NOT_SENT,
                self::CODE_FAILED,
                self::UNLOCKED,
            ],
        ],
        'Detail' => [
            'type' => 'clob',
            'notnull' => false,
        ],
        'IP' => [
            'type' => 'integer',
            'unsigned' => true,
            'notnull' => false,
        ],
    ];
}
