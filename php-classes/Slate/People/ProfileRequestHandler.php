<?php

declare(strict_types=1);

namespace Slate\People;

class ProfileRequestHandler extends \ProfileRequestHandler
{
    public static function handlePasswordRequest()
    {
        try {
            return parent::handlePasswordRequest();
        } catch (UnacceptablePasswordException $e) {
            return static::throwError($e->getMessage());
        }
    }
}
