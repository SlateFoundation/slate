<?php

declare(strict_types=1);

namespace Slate\People;

use Emergence\People\User;

/**
 * What a new password must look like on this site: nothing beyond
 * User::$minPasswordLength, unless a config script adds a source.
 *
 * Enforced by User::setClearPassword(), and so never on logging in.
 *
 * @see specs/behaviors/password-requirements.md
 */
class PasswordRequirements
{
    /**
     * Requirements by a key of the source's own: an array with any of
     * minLength, maxLength, asciiOnly and noOuterSpaces, or a callable that
     * returns one or null. The strictest of each counts.
     *
     * @var array<string, array{minLength?: int, maxLength?: int, asciiOnly?: bool, noOuterSpaces?: bool}|callable|null>
     */
    public static $sources = [];

    /**
     * @return array{minLength: int, maxLength: int|null, asciiOnly: bool, noOuterSpaces: bool}|null null when no source has any
     */
    public static function get(): ?array
    {
        $requirements = null;

        foreach (static::$sources as $source) {
            $source = is_callable($source) ? $source() : $source;

            if (!is_array($source)) {
                continue;
            }

            if ($source === []) {
                continue;
            }

            $requirements ??= [
                'minLength' => (int) User::$minPasswordLength,
                'maxLength' => null,
                'asciiOnly' => false,
                'noOuterSpaces' => false,
            ];

            $requirements['minLength'] = max($requirements['minLength'], (int) ($source['minLength'] ?? 0));

            if (isset($source['maxLength'])) {
                $requirements['maxLength'] = min($requirements['maxLength'] ?? PHP_INT_MAX, (int) $source['maxLength']);
            }

            $requirements['asciiOnly'] = $requirements['asciiOnly'] || ($source['asciiOnly'] ?? false) === true;
            $requirements['noOuterSpaces'] = $requirements['noOuterSpaces'] || ($source['noOuterSpaces'] ?? false) === true;
        }

        return $requirements;
    }

    /**
     * The minimum for the pages that check it whether or not a source has
     * requirements
     */
    public static function getMinLength(): int
    {
        return static::get()['minLength'] ?? (int) User::$minPasswordLength;
    }

    /**
     * @throws UnacceptablePasswordException
     */
    public static function check(#[\SensitiveParameter] string $password): void
    {
        $requirements = static::get();

        if ($requirements === null) {
            return;
        }

        if ($requirements['asciiOnly'] && preg_match('/^[\x20-\x7E]*$/D', $password) !== 1) {
            throw new UnacceptablePasswordException('Your new password can only have letters without accents, numbers, common symbols and spaces.');
        }

        // a string that is not valid UTF-8 has no characters to count
        $length = preg_match_all('/./su', $password);
        $length = $length === false ? strlen($password) : $length;

        if ($length < $requirements['minLength']) {
            throw new UnacceptablePasswordException(sprintf('Your new password must be at least %u characters long.', $requirements['minLength']));
        }

        if ($requirements['maxLength'] !== null && $length > $requirements['maxLength']) {
            throw new UnacceptablePasswordException(sprintf('Your new password can be at most %u characters long.', $requirements['maxLength']));
        }

        if ($requirements['noOuterSpaces'] && trim($password, ' ') !== $password) {
            throw new UnacceptablePasswordException('Your new password cannot start or end with a space.');
        }
    }

    /**
     * The requirements in words, to show next to a password field
     *
     * @return string|null null when no source has any
     */
    public static function describe(): ?string
    {
        $requirements = static::get();

        if ($requirements === null) {
            return null;
        }

        $sentences = [
            $requirements['maxLength'] === null
                ? sprintf('Use at least %u characters.', $requirements['minLength'])
                : sprintf('Use %u to %u characters.', $requirements['minLength'], $requirements['maxLength']),
        ];

        if ($requirements['asciiOnly']) {
            $sentences[] = 'Letters without accents, numbers, common symbols and spaces are allowed.';
        }

        if ($requirements['noOuterSpaces']) {
            $sentences[] = 'It cannot start or end with a space.';
        }

        return implode(' ', $sentences);
    }
}
