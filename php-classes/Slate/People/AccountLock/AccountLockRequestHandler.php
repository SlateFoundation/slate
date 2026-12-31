<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use Emergence\People\User;

/**
 * Handles /people/<handle>/lock and /people/<handle>/unlock -- wired in from
 * Slate\People\PeopleRequestHandler::handleRecordRequest().
 *
 * Every route here is for administrators only.
 *
 * @see specs/api/account-lock.md#administrator-endpoints
 */
class AccountLockRequestHandler extends \RequestHandler
{
    public static $userResponseModes = [
        'application/json' => 'json',
    ];

    public static function handlePersonRequest(\ActiveRecord $Person, string $action)
    {
        if (!$GLOBALS['Session']->hasAccountLevel('Administrator')) {
            return static::throwUnauthorizedError('Only administrators can lock and unlock accounts');
        }

        if (!$Person instanceof User) {
            return static::throwInvalidRequestError('This person has no user account to lock');
        }

        $subAction = static::shiftPath();
        $route = $action.($subAction === null || $subAction === '' ? '' : '/'.$subAction);

        if ($route === 'lock' && in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
            return static::respondState($Person);
        }

        if (!in_array($route, ['lock', 'lock/code', 'unlock'], true)) {
            return static::throwNotFoundError();
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return static::throwInvalidRequestError('POST required');
        }

        return match ($route) {
            'lock' => static::handleLockRequest($Person),
            'lock/code' => static::handleNewCodeRequest($Person),
            'unlock' => static::handleUnlockRequest($Person),
        };
    }

    protected static function handleLockRequest(User $Person)
    {
        $requestData = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? \JSON::getRequestData() : $_POST;
        $reason = is_array($requestData) && is_string($requestData['reason'] ?? null) ? trim($requestData['reason']) : '';

        if ($reason === '') {
            return static::throwInvalidRequestError('A reason is required to lock an account');
        }

        if ((int) $Person->getValue('ID') === (int) $GLOBALS['Session']->PersonID) {
            return static::throwInvalidRequestError('You cannot lock your own account');
        }

        $result = AccountLocker::lock($Person, $reason, $GLOBALS['Session']->Person);

        return static::respondState($Person, [
            'message' => $result['alreadyLocked']
                ? 'This account was already locked. Its sessions and recovery links were cleared again.'
                : 'This account is now locked.',
        ] + $result);
    }

    protected static function handleNewCodeRequest(User $Person)
    {
        $result = AccountLocker::sendNewCode($Person, $GLOBALS['Session']->Person);

        if ($result === null) {
            return static::throwInvalidRequestError('This account is not locked');
        }

        return static::respondState($Person, ['message' => $result['email']['message']] + $result);
    }

    protected static function handleUnlockRequest(User $Person)
    {
        if (!AccountLocker::unlock($Person, $GLOBALS['Session']->Person)) {
            return static::throwInvalidRequestError('This account is not locked');
        }

        return static::respondState($Person, [
            'message' => 'This account is unlocked. Its password was not changed.',
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    protected static function respondState(User $Person, array $result = [])
    {
        return static::respond('people/accountLock', [
            'success' => true,
            'data' => AccountLocker::getState($Person),
        ] + $result);
    }
}
