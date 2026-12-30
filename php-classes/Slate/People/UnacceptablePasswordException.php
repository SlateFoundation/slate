<?php

declare(strict_types=1);

namespace Slate\People;

/**
 * Thrown when a password may not be set. The message is written for the
 * person choosing the password, and never contains it.
 *
 * @see specs/behaviors/password-requirements.md
 */
class UnacceptablePasswordException extends \RuntimeException
{
}
