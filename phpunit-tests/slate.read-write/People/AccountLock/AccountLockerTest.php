<?php

namespace Slate\TestsRW\People\AccountLock;

use Cache;
use DB;
use Emergence\Mailer\AbstractMailer;
use Emergence\Mailer\Mailer;
use Emergence\People\ContactPoint\Email;
use Emergence\People\User;
use PasswordToken;
use Slate\People\AccountLock\AccountLock;
use Slate\People\AccountLock\AccountLockedException;
use Slate\People\AccountLock\AccountLocker;
use Slate\People\AccountLock\AccountLockEvent;
use Slate\People\AccountLock\PreviousPasswordException;
use Slate\People\Student;
use UserSession;

/**
 * Keeps what would have been sent, or fails to send it
 */
class RecordingMailer extends AbstractMailer
{
    public static $sent = [];
    public static $succeed = true;

    public static function send($to, $subject, $body, $from = false, $options = []): bool
    {
        self::$sent[] = ['to' => (array) $to, 'subject' => $subject, 'body' => $body];

        return self::$succeed;
    }
}

/**
 * Covers specs/behaviors/account-lock.md. Requires a live DB via the full
 * Emergence/Slate runtime; not runnable outside a composed site.
 */
class AccountLockerTest extends \PHPUnit_Framework_TestCase
{
    protected static $originalMailer;
    protected static $originalFallbackRecipients;

    protected $Advisor;
    protected $Student;
    protected $Admin;

    public static function setUpBeforeClass(): void
    {
        static::$originalMailer = Mailer::$defaultImplementation;
        static::$originalFallbackRecipients = AccountLocker::$fallbackRecipients;
        Mailer::$defaultImplementation = RecordingMailer::class;
    }

    public static function tearDownAfterClass(): void
    {
        Mailer::$defaultImplementation = static::$originalMailer;
    }

    protected function setUp(): void
    {
        RecordingMailer::$sent = [];
        RecordingMailer::$succeed = true;
        AccountLocker::$fallbackRecipients = [];

        $this->Admin = $this->createUser(User::class, 'admin', ['AccountLevel' => 'Administrator']);
        $this->Advisor = $this->createUser(User::class, 'advisor', ['AccountLevel' => 'Staff']);
        $this->Advisor->PrimaryEmail = Email::fromString('advisor-'.uniqid().'@example.org', $this->Advisor);
        $this->Advisor->save();

        $this->Student = $this->createUser(Student::class, 'student', ['AdvisorID' => $this->Advisor->ID]);
        $this->Student->setClearPassword('first-password');
        $this->Student->save();
        $this->Student->setClearPassword('second-password');
        $this->Student->save();
    }

    protected function tearDown(): void
    {
        AccountLocker::$fallbackRecipients = static::$originalFallbackRecipients;

        $ids = implode(',', [$this->Admin->ID, $this->Advisor->ID, $this->Student->ID]);

        foreach (['sessions' => 'PersonID', 'tokens' => 'CreatorID', 'account_locks' => 'PersonID', 'account_lock_events' => 'PersonID', 'contact_points' => 'PersonID', 'people' => 'ID', 'history_people' => 'ID'] as $table => $column) {
            try {
                DB::nonQuery('DELETE FROM `%s` WHERE `%s` IN (%s)', [$table, $column, $ids]);
            } catch (\TableNotFoundException $e) {
                // never written to
            }
        }
    }

    protected function createUser($class, $role, array $fields)
    {
        return $class::create(array_merge([
            'FirstName' => 'Lock',
            'LastName' => ucfirst($role),
            'Username' => 'locktest-'.$role.'-'.uniqid()
        ], $fields), true);
    }

    protected function lock()
    {
        return AccountLocker::lock($this->Student, 'Odd login', $this->Admin);
    }

    protected function getSentCode()
    {
        $email = end(RecordingMailer::$sent);
        $this->assertSame(1, preg_match('/<strong>(\d{6})<\/strong>/', $email['body'], $matches));

        return $matches[1];
    }

    protected function getWrongCode()
    {
        return $this->getSentCode() === '000000' ? '000001' : '000000';
    }

    protected function redeem($code, $password = 'a-new-password')
    {
        return AccountLocker::redeemCode($this->Student->Username, $code, $password);
    }

    protected function reloadStudent()
    {
        return User::withoutCache(function () {
            return User::getByID($this->Student->ID);
        });
    }

    protected function getEventTypes()
    {
        return array_column(AccountLocker::getState($this->Student)['events'], 'type');
    }


    // locking

    public function testLockContainsTheAccountAndEmailsTheAdvisor()
    {
        UserSession::create(['PersonID' => $this->Student->ID], true);
        UserSession::create(['PersonID' => $this->Student->ID], true);
        $Token = PasswordToken::create(['CreatorID' => $this->Student->ID], true);

        $result = $this->lock();

        $this->assertFalse($result['alreadyLocked']);
        $this->assertSame(2, $result['sessionsEnded']);
        $this->assertSame(1, $result['recoveryLinksCancelled']);
        $this->assertTrue($result['email']['sent']);
        $this->assertSame([], $result['warnings']);
        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertEquals(0, DB::oneValue('SELECT COUNT(*) FROM sessions WHERE PersonID = %u', $this->Student->ID));
        $this->assertTrue(PasswordToken::withoutCache(function () use ($Token) {
            return PasswordToken::getByID($Token->ID);
        })->isExpired);

        $email = RecordingMailer::$sent[0];
        $this->assertSame([(string) $this->Advisor->PrimaryEmail], $email['to']);
        $this->assertStringContainsString('Odd login', $email['body']);
        $this->assertStringContainsString($this->Admin->FullName, $email['body']);
        $this->assertStringContainsString('in person or by phone', $email['body']);
        $this->assertStringNotContainsString($this->getSentCode(), $email['subject']);
    }

    public function testCodeIsOnlyInTheEmail()
    {
        $result = $this->lock();
        $code = $this->getSentCode();
        $state = AccountLocker::getState($this->Student);
        $Lock = AccountLock::getOpen($this->Student->ID);

        $this->assertStringNotContainsString($code, json_encode($result));
        $this->assertStringNotContainsString($code, json_encode($state));
        $this->assertStringNotContainsString($Lock->CodeHash, json_encode($state));
        $this->assertNotSame($code, $Lock->CodeHash);
        $this->assertTrue(password_verify($code, $Lock->CodeHash));
        $this->assertArrayNotHasKey('CodeHash', $Lock->getData());
        $this->assertArrayNotHasKey('PasswordAtLock', $Lock->getData());
        $this->assertSame('live', $state['lock']['code']['status']);
        $this->assertEqualsWithDelta(time() + 604800, $state['lock']['code']['expiresAt'], 5);
    }

    public function testLockingAgainKeepsTheCode()
    {
        $this->lock();
        $code = $this->getSentCode();

        $result = $this->lock();

        $this->assertTrue($result['alreadyLocked']);
        $this->assertNull($result['email']);
        $this->assertCount(1, RecordingMailer::$sent);
        $this->assertNotNull($this->redeem($code));
    }

    public function testWithoutAnAdvisorTheFallbackRecipientsGetTheCode()
    {
        AccountLocker::$fallbackRecipients = ['office@example.org', 'security@example.org'];
        $this->Student->AdvisorID = null;
        $this->Student->save();

        $this->assertTrue($this->lock()['email']['sent']);
        $this->assertSame(['office@example.org', 'security@example.org'], RecordingMailer::$sent[0]['to']);
    }

    public function testALockedAdvisorDoesNotGetTheCode()
    {
        AccountLocker::$fallbackRecipients = ['office@example.org'];
        AccountLocker::lock($this->Advisor, 'Also taken over', $this->Admin);
        RecordingMailer::$sent = [];

        $this->lock();

        $this->assertSame(['office@example.org'], RecordingMailer::$sent[0]['to']);
    }

    public function testWithNoRecipientTheLockHoldsAndSaysNoEmailWentOut()
    {
        $this->Student->AdvisorID = null;
        $this->Student->save();

        $result = $this->lock();

        $this->assertFalse($result['email']['sent']);
        $this->assertStringContainsString('No email went out', $result['email']['message']);
        $this->assertContains($result['email']['message'], $result['warnings']);
        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertSame([], RecordingMailer::$sent);
    }

    public function testWhenMailFailsTheLockHoldsAndTheCodeOpensNothing()
    {
        RecordingMailer::$succeed = false;

        $result = $this->lock();

        $this->assertFalse($result['email']['sent']);
        $this->assertStringContainsString('No email went out', $result['email']['message']);
        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertNull($this->redeem($this->getSentCode()));
        $this->assertContains(AccountLockEvent::CODE_NOT_SENT, $this->getEventTypes());
    }

    /**
     * A handler in the event bus's own cache, so none has to be installed
     *
     * @dataProvider provideHandlers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideHandlers')]
    public function testEventHandlerOutcomes($source, $expectedSuccess, $expectedMessage)
    {
        $path = tempnam(sys_get_temp_dir(), 'handler');
        file_put_contents($path, '<?php '.$source);
        $cacheKey = 'event-handlers:Slate/People|accountLocked';
        Cache::store($cacheKey, ['event-handlers/Slate/People/accountLocked/test.php' => $path]);

        try {
            $result = $this->lock();
        } finally {
            Cache::delete($cacheKey);
            unlink($path);
        }

        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertCount(1, $result['connectors']);
        $this->assertSame($expectedSuccess, $result['connectors'][0]['success']);
        $this->assertSame($expectedMessage, $result['connectors'][0]['message']);
        $this->assertCount($expectedSuccess ? 0 : 1, $result['warnings']);
    }

    public static function provideHandlers()
    {
        return [
            'success' => ['return ["connector" => "Test", "success" => true, "message" => $_EVENT["reason"]];', true, 'Odd login'],
            'reported failure' => ['return ["connector" => "Test", "success" => false, "message" => "no"];', false, 'no'],
            'exception' => ['throw new Exception("broken");', false, 'broken'],
        ];
    }


    // while locked

    public function testASessionMadeWhileLockedIsRefused()
    {
        $this->lock();

        try {
            UserSession::create(['PersonID' => $this->Student->ID], true);
            $this->fail('the session was saved');
        } catch (AccountLockedException $e) {
            $this->assertEquals(0, DB::oneValue('SELECT COUNT(*) FROM sessions WHERE PersonID = %u', $this->Student->ID));
        }
    }

    public function testASessionRowThatOutlivedTheLockIsRefused()
    {
        $Session = UserSession::create(['PersonID' => $this->Student->ID], true);
        $this->lock();
        DB::nonQuery('INSERT INTO sessions SET Class = "UserSession", Handle = "%s", PersonID = %u, LastRequest = NOW()', [$Session->Handle, $this->Student->ID]);

        $this->expectException(AccountLockedException::class);
        UserSession::updateSession(
            UserSession::getByWhere(['PersonID' => $this->Student->ID]),
            ['LastRequest' => time()]
        );
    }

    public function testOtherPeopleAreNotAffected()
    {
        $this->lock();

        $this->assertNotNull(UserSession::create(['PersonID' => $this->Advisor->ID], true)->ID);
        $this->assertFalse(AccountLocker::isLocked($this->Advisor->ID));
    }

    public function testNoPasswordWorksWhileLocked()
    {
        $this->assertNotNull(User::getByLogin($this->Student->Username, 'second-password'));

        $this->lock();

        $this->assertNull(User::getByLogin($this->Student->Username, 'second-password'));
        $this->assertNull(User::getByLogin($this->Student->Username, 'wrong'));
    }

    public function testSettingAPasswordDoesNotLiftTheLock()
    {
        $this->lock();

        $this->Student->setTemporaryPassword();
        $this->Student->save();

        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertNull(User::getByLogin($this->Student->Username, $this->Student->TemporaryPassword));
    }


    // the code

    public function testTheCodeAndANewPasswordLiftTheLock()
    {
        $this->lock();
        $User = $this->redeem($this->getSentCode());

        $this->assertEquals($this->Student->ID, $User->ID);
        $this->assertFalse(AccountLocker::isLocked($this->Student->ID));
        $this->assertNotNull(User::getByLogin($this->Student->Username, 'a-new-password'));
        $this->assertNull(User::getByLogin($this->Student->Username, 'second-password'));
        $this->assertSame(
            [AccountLockEvent::UNLOCKED, AccountLockEvent::CODE_SENT, AccountLockEvent::LOCKED],
            $this->getEventTypes()
        );
    }

    public function testTheCodeWorksOnce()
    {
        $this->lock();
        $code = $this->getSentCode();

        $this->assertNotNull($this->redeem($code));
        $this->assertNull($this->redeem($code, 'another-password'));

        // nor for a later lock
        RecordingMailer::$succeed = false;
        $this->Student = $this->reloadStudent();
        $this->lock();
        $this->assertNull($this->redeem($code, 'another-password'));
    }

    public function testTheCodeDiesAfterFiveWrongTries()
    {
        $this->lock();

        for ($i = 0; $i < 7; $i++) {
            $this->assertNull($this->redeem($this->getWrongCode()));
        }

        $this->assertNull($this->redeem($this->getSentCode()), 'the right code no longer works');
        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertSame('used-up', AccountLocker::getState($this->Student)['lock']['code']['status']);
        $this->assertCount(5, array_keys($this->getEventTypes(), AccountLockEvent::CODE_FAILED, true));
    }

    public function testTheRightCodeWorksOnTheLastTry()
    {
        $this->lock();

        for ($i = 0; $i < 4; $i++) {
            $this->redeem($this->getWrongCode());
        }

        $this->assertNotNull($this->redeem($this->getSentCode()));
    }

    /**
     * Parallel requests all read the lock before any of them counts a try;
     * reusing one copy of it does the same thing in sequence
     */
    public function testTriesAreCountedInTheDatabaseNotInTheCopyRead()
    {
        $this->lock();
        $Stale = AccountLock::getOpen($this->Student->ID);
        $claimTry = new \ReflectionMethod(AccountLocker::class, 'claimTry');

        $claimed = 0;
        for ($i = 0; $i < 12; $i++) {
            $claimed += $claimTry->invoke(null, $Stale) ? 1 : 0;
        }

        $this->assertSame(5, $claimed);
    }

    public function testTheCodeExpires()
    {
        $this->lock();
        DB::nonQuery('UPDATE account_locks SET CodeExpires = NOW() - INTERVAL 1 SECOND WHERE PersonID = %u', $this->Student->ID);

        $this->assertNull($this->redeem($this->getSentCode()));
        $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
        $this->assertSame('expired', AccountLocker::getState($this->Student)['lock']['code']['status']);
    }

    public function testANewCodeReplacesTheOldOne()
    {
        $this->lock();
        $oldCode = $this->getSentCode();
        for ($i = 0; $i < 5; $i++) {
            $this->redeem($this->getWrongCode());
        }

        $this->assertTrue(AccountLocker::sendNewCode($this->Student, $this->Admin)['email']['sent']);
        $newCode = $this->getSentCode();

        if ($oldCode !== $newCode) {
            $this->assertNull($this->redeem($oldCode));
        }
        $this->assertNotNull($this->redeem($newCode));
        $this->assertNull(AccountLocker::sendNewCode($this->Student, $this->Admin), 'no code for an account that is not locked');
    }

    public function testAnUnknownUsernameAndAnUnlockedAccountLookLikeAWrongCode()
    {
        $this->assertNull(AccountLocker::redeemCode('locktest-nobody', '123456', 'a-new-password'));
        $this->assertNull(AccountLocker::redeemCode($this->Student->Username, '123456', 'a-new-password'));
    }

    public function testARefusedPasswordKeepsTheLockAndTheCode()
    {
        $this->lock();
        $code = $this->getSentCode();

        for ($i = 0; $i < 6; $i++) {
            try {
                $this->redeem($code, 'first-password');
                $this->fail('a previous password was accepted');
            } catch (PreviousPasswordException $e) {
                $this->assertTrue(AccountLocker::isLocked($this->Student->ID));
            }
        }

        $this->assertNotNull($this->redeem($code));
    }


    // previous passwords

    public function testPreviousPasswordsAreRefusedForGoodOnceLocked()
    {
        $this->Student->setClearPassword('first-password');
        $this->Student->save();
        $this->Student->setClearPassword('second-password');
        $this->Student->save();

        $this->lock();
        $this->redeem($this->getSentCode(), 'third-password');
        $Student = $this->reloadStudent();

        foreach (['first-password', 'second-password', 'third-password'] as $password) {
            try {
                $Student->setClearPassword($password);
                $this->fail("$password was accepted");
            } catch (PreviousPasswordException $e) {
                $this->assertFalse($Student->isFieldDirty('Password'));
            }
        }

        $Student->setClearPassword('fourth-password');
        $Student->save();
        $this->assertTrue($Student->verifyPassword('fourth-password'));
    }

    public function testPreviousPasswordsHashedWithSha1AreRefused()
    {
        DB::nonQuery('UPDATE people SET Password = SHA1("old-sha1") WHERE ID = %u', $this->Student->ID);
        DB::nonQuery('UPDATE history_people SET Password = SHA1("older-sha1") WHERE ID = %u ORDER BY RevisionID LIMIT 1', $this->Student->ID);
        $this->lock();
        $Student = $this->reloadStudent();

        $this->assertTrue(AccountLocker::isPreviousPassword($Student, 'old-sha1'));
        $this->assertTrue(AccountLocker::isPreviousPassword($Student, 'older-sha1'));
        $this->assertTrue(AccountLocker::isPreviousPassword($Student, 'second-password'));
        $this->assertFalse(AccountLocker::isPreviousPassword($Student, 'never-used'));

        // checking an old password still replaces its hash with a newer one
        $this->assertTrue($Student->verifyPassword('old-sha1'));
        $this->assertSame('$', $this->reloadStudent()->Password[0]);
    }

    public function testThePasswordAtLockIsRefusedWithoutHistory()
    {
        $this->lock();
        DB::nonQuery('DELETE FROM history_people WHERE ID = %u', $this->Student->ID);
        DB::nonQuery('UPDATE people SET Password = SHA1("written-elsewhere") WHERE ID = %u', $this->Student->ID);

        $this->assertTrue(AccountLocker::isPreviousPassword($this->reloadStudent(), 'second-password'));
    }

    public function testPreviousPasswordsAreAcceptedOnAnAccountNeverLocked()
    {
        $this->Student->setClearPassword('first-password');
        $this->Student->save();

        $this->assertTrue($this->Student->verifyPassword('first-password'));
    }


    // unlocking

    public function testAnAdministratorUnlocksWithoutChangingThePassword()
    {
        $this->lock();
        $code = $this->getSentCode();

        $this->assertTrue(AccountLocker::unlock($this->Student, $this->Admin));
        $this->assertFalse(AccountLocker::isLocked($this->Student->ID));
        $this->assertNotNull(User::getByLogin($this->Student->Username, 'second-password'));
        $this->assertNull($this->redeem($code));
        $this->assertFalse(AccountLocker::unlock($this->Student, $this->Admin), 'nothing left to unlock');

        $event = AccountLocker::getState($this->Student)['events'][0];
        $this->assertSame(AccountLockEvent::UNLOCKED, $event['type']);
        $this->assertEquals($this->Admin->ID, $event['by']['ID']);
    }
}
