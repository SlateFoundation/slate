<?php

declare(strict_types=1);

namespace Slate\People;

use Slate\People\AccountLock\PreviousPasswordException;

class ProfileRequestHandler extends \ProfileRequestHandler
{
    public static function handlePasswordRequest()
    {
        try {
            return parent::handlePasswordRequest();
        } catch (PreviousPasswordException $e) {
            return static::throwError($e->getMessage());
        }
    }
}
