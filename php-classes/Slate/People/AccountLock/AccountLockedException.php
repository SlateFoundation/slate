<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

/**
 * Thrown where a session for a locked person is refused and there is no
 * request to answer with the locked screen (command line, tests).
 */
class AccountLockedException extends \RuntimeException
{
}
