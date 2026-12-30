<?php

namespace Slate\TestsRO\People;

use Emergence\People\User;
use Slate\People\PasswordRequirements;
use Slate\People\UnacceptablePasswordException;

/**
 * Covers the requirements in specs/behaviors/password-requirements.md. Pure:
 * no database needed.
 */
class PasswordRequirementsTest extends \PHPUnit_Framework_TestCase
{
    protected const ALL = ['minLength' => 8, 'maxLength' => 100, 'asciiOnly' => true, 'noOuterSpaces' => true];

    protected $originalSources;
    protected $originalMinPasswordLength;

    protected function setUp(): void
    {
        $this->originalSources = PasswordRequirements::$sources;
        $this->originalMinPasswordLength = User::$minPasswordLength;
        PasswordRequirements::$sources = [];
        User::$minPasswordLength = 5;
    }

    protected function tearDown(): void
    {
        PasswordRequirements::$sources = $this->originalSources;
        User::$minPasswordLength = $this->originalMinPasswordLength;
    }

    protected function getRefusal(#[\SensitiveParameter] string $password): ?string
    {
        try {
            PasswordRequirements::check($password);
        } catch (UnacceptablePasswordException $e) {
            $this->assertStringNotContainsString($password, (string) $e, 'the password must not be in the exception');

            return $e->getMessage();
        }

        return null;
    }

    public function testNoSourceMeansNoRequirements()
    {
        foreach ([[], ['off' => null], ['off' => []], ['off' => fn () => null]] as $sources) {
            PasswordRequirements::$sources = $sources;

            $this->assertNull(PasswordRequirements::get());
            $this->assertNull(PasswordRequirements::describe());
            $this->assertSame(5, PasswordRequirements::getMinLength());
            $this->assertNull($this->getRefusal('abc'));
            $this->assertNull($this->getRefusal(' pässwörd '));
            $this->assertSame(8, strlen(User::generatePassword()));
        }
    }

    public function testRefusals()
    {
        PasswordRequirements::$sources['test'] = self::ALL;

        $this->assertNull($this->getRefusal('8 chars!'));
        $this->assertNull($this->getRefusal(str_repeat('a', 100)));

        $this->assertStringContainsString('at least 8 characters', $this->getRefusal('7 chars'));
        $this->assertStringContainsString('at most 100 characters', $this->getRefusal(str_repeat('a', 101)));

        foreach (['pässwörd-long', "tab\tinside-it", "newline-at-end\n", "\xFF-not-utf-8"] as $password) {
            $this->assertStringContainsString('without accents', $this->getRefusal($password));
        }

        foreach ([' space-before', 'space-after ', '        '] as $password) {
            $this->assertStringContainsString('start or end with a space', $this->getRefusal($password));
        }
    }

    public function testLengthCountsCharacters()
    {
        PasswordRequirements::$sources['test'] = ['minLength' => 8];

        $this->assertNotNull($this->getRefusal('ääääääv'));
        $this->assertNull($this->getRefusal('ääääääää'));
    }

    public function testStrictestOfEachCounts()
    {
        PasswordRequirements::$sources = [
            'a' => ['minLength' => 6, 'maxLength' => 40],
            'b' => ['minLength' => 9, 'maxLength' => 72],
            'c' => ['asciiOnly' => true],
        ];

        $this->assertSame(
            ['minLength' => 9, 'maxLength' => 40, 'asciiOnly' => true, 'noOuterSpaces' => false],
            PasswordRequirements::get()
        );

        // the site's own minimum still counts
        User::$minPasswordLength = 12;
        $this->assertSame(12, PasswordRequirements::getMinLength());
        $this->assertStringContainsString('at least 12 characters', $this->getRefusal('eleven-char'));
    }

    public function testCallableIsAskedEachTime()
    {
        $enabled = false;
        PasswordRequirements::$sources['test'] = function () use (&$enabled) {
            return $enabled ? self::ALL : null;
        };

        $this->assertNull($this->getRefusal('short'));
        $enabled = true;
        $this->assertNotNull($this->getRefusal('short'));
        $enabled = false;
        $this->assertNull($this->getRefusal('short'));
    }

    public function testDescription()
    {
        PasswordRequirements::$sources['test'] = self::ALL;
        $this->assertSame(
            'Use 8 to 100 characters. Letters without accents, numbers, common symbols and spaces are allowed. It cannot start or end with a space.',
            PasswordRequirements::describe()
        );

        PasswordRequirements::$sources['test'] = ['minLength' => 10];
        $this->assertSame('Use at least 10 characters.', PasswordRequirements::describe());
    }

    public function testGeneratedPasswordsFit()
    {
        foreach ([self::ALL, ['minLength' => 14], ['maxLength' => 6]] as $requirements) {
            PasswordRequirements::$sources['test'] = $requirements;

            for ($i = 0; $i < 20; $i++) {
                $this->assertNull($this->getRefusal(User::generatePassword()));
            }
        }
    }
}
