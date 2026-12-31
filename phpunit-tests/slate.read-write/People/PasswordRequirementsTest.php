<?php

namespace Slate\TestsRW\People;

use Emergence\People\User;
use PasswordToken;
use Slate\People\PasswordRequirements;
use Slate\People\UnacceptablePasswordException;

/**
 * Covers what a refusal leaves alone in
 * specs/behaviors/password-requirements.md. Requires a live DB via the full
 * Emergence/Slate runtime; not runnable outside a composed site.
 */
class PasswordRequirementsTest extends \PHPUnit_Framework_TestCase
{
    protected $originalSources;
    protected $User;

    protected function setUp(): void
    {
        $this->originalSources = PasswordRequirements::$sources;
        PasswordRequirements::$sources = [];

        $this->User = User::create([
            'FirstName' => 'Test',
            'LastName' => 'Requirements',
            'Username' => 'requirements-'.uniqid(),
            'AccountLevel' => 'User',
        ]);
        $this->User->setClearPassword('short');
        $this->User->save();

        PasswordRequirements::$sources['test'] = ['minLength' => 8, 'maxLength' => 100, 'asciiOnly' => true, 'noOuterSpaces' => true];
    }

    protected function tearDown(): void
    {
        PasswordRequirements::$sources = $this->originalSources;
        $this->User->destroy();
    }

    public function testRefusalKeepsTheOldPassword()
    {
        $hash = $this->User->Password;

        try {
            $this->User->setClearPassword('seven77');
            $this->fail('A password that is too short was accepted');
        } catch (UnacceptablePasswordException) {
            $this->assertSame($hash, $this->User->Password);
        }

        $this->assertNotNull(User::getByLogin($this->User->Username, 'short'));
    }

    public function testOldHashOfAShortPasswordIsStillUpgraded()
    {
        $this->User->Password = sha1('short');
        $this->User->save();

        $this->assertTrue($this->User->verifyPassword('short'));
        $this->assertStringStartsWith('$2y$', $this->User->Password);
    }

    public function testTemporaryPasswordFits()
    {
        PasswordRequirements::$sources['test'] = ['minLength' => 14];
        $this->User->setTemporaryPassword();

        $this->assertSame(14, strlen($this->User->TemporaryPassword));
        $this->assertTrue($this->User->verifyPassword($this->User->TemporaryPassword));
    }

    public function testRefusalLeavesRecoveryLinkUsable()
    {
        $Token = PasswordToken::create(['CreatorID' => $this->User->ID], true);
        $_REQUEST['Password'] = $_REQUEST['PasswordConfirm'] = 'seven77';

        try {
            $Token->handleRequest($_REQUEST);
            $this->fail('A password that is too short was accepted');
        } catch (UnacceptablePasswordException) {
            $this->assertEmpty($Token->Used);
            $this->assertTrue($this->User->verifyPassword('short'));
        } finally {
            unset($_REQUEST['Password'], $_REQUEST['PasswordConfirm']);
            $Token->destroy();
        }
    }
}
