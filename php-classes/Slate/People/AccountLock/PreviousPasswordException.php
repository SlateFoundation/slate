<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use Slate\People\UnacceptablePasswordException;

/**
 * Thrown when an account that has been locked is given a password it has had
 * before. The message is written for the person choosing the password.
 *
 * @see specs/behaviors/account-lock.md#previous-passwords
 */
class PreviousPasswordException extends UnacceptablePasswordException
{
    public function __construct()
    {
        parent::__construct('This password has been used on this account before. Please choose one that has never been used on it.');
    }
}
