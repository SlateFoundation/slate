<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use DB;
use Emergence\EventBus;
use Emergence\Logger;
use Emergence\Mailer\Mailer;
use Emergence\People\User;
use Emergence\Site\Client;
use Slate\People\Student;
use Slate\People\UnacceptablePasswordException;

/**
 * Locks a person's account when someone else may be using it, and lets them
 * back in with a one-time code handed over by their advisor.
 *
 * Every answer about whether an account is locked is read from the database
 * at the time it is asked for, never from a cached record.
 *
 * @see specs/behaviors/account-lock.md
 */
class AccountLocker
{
    /**
     * Seconds an unlock code can be used for
     */
    public static $codeLifetime = 604800; // 7 days

    /**
     * Wrong tries after which an unlock code is dead
     */
    public static $maxCodeTries = 5;

    /**
     * Email addresses that get the unlock code when the person has no
     * advisor who can receive it
     *
     * @var list<string>
     */
    public static $fallbackRecipients = [];

    public static $emailTemplate = 'people/accountLockCode';

    public const LOCKED_MESSAGE = 'This account was locked because of suspicious activity. See your advisor for a 6 digit code to unlock it.';


    // state

    public static function isLocked(int $personId): bool
    {
        return $personId > 0 && false !== DB::oneValue(
            'SELECT 1 FROM `%s` WHERE PersonID = %u AND Ended IS NULL LIMIT 1',
            [AccountLock::$tableName, $personId]
        );
    }

    public static function wasEverLocked(int $personId): bool
    {
        return $personId > 0 && false !== DB::oneValue(
            'SELECT 1 FROM `%s` WHERE PersonID = %u LIMIT 1',
            [AccountLock::$tableName, $personId]
        );
    }

    /**
     * Everything an administrator may see about an account's lock. Built
     * field by field so that no hash can slip in.
     *
     * @return array<string, mixed>
     */
    public static function getState(User $User): array
    {
        $personId = (int) $User->getValue('ID');
        $Lock = AccountLock::getOpen($personId);

        $events = AccountLockEvent::withoutCache(fn () => AccountLockEvent::getAllByWhere(
            ['PersonID' => $personId],
            ['order' => ['ID' => 'DESC']]
        ));

        return [
            'personID' => $personId,
            'username' => $User->getValue('Username'),
            'locked' => $Lock instanceof AccountLock,
            'lock' => $Lock instanceof AccountLock ? [
                'reason' => $Lock->Reason,
                'lockedAt' => $Lock->Created,
                'lockedBy' => static::describePerson($Lock->Creator),
                'code' => static::getCodeState($Lock),
            ] : null,
            'events' => array_values(array_map(fn (AccountLockEvent $Event) => [
                'type' => $Event->Type,
                'detail' => $Event->Detail,
                'at' => $Event->Created,
                'by' => static::describePerson($Event->Creator),
                'ip' => $Event->IP === null ? null : long2ip($Event->IP),
            ], $events)),
        ];
    }

    /**
     * @return array{status: string, issuedAt: int|null, expiresAt: int|null, triesLeft: int}
     */
    protected static function getCodeState(AccountLock $Lock): array
    {
        $triesLeft = max(0, static::$maxCodeTries - $Lock->CodeTries);

        if ($Lock->CodeHash === null) {
            return ['status' => 'none', 'issuedAt' => null, 'expiresAt' => null, 'triesLeft' => 0];
        }

        if ($triesLeft === 0) {
            $status = 'used-up';
        } else {
            $status = $Lock->CodeExpires > time() ? 'live' : 'expired';
        }

        return [
            'status' => $status,
            'issuedAt' => $Lock->CodeIssued,
            'expiresAt' => $Lock->CodeExpires,
            'triesLeft' => $triesLeft,
        ];
    }

    /**
     * @return array{ID: int, name: string}|null
     */
    protected static function describePerson(?\Emergence\People\Person $Person): ?array
    {
        return $Person instanceof \Emergence\People\Person
            ? ['ID' => (int) $Person->getValue('ID'), 'name' => (string) $Person->getValue('FullName')]
            : null;
    }


    // administrator actions

    /**
     * Lock an account and contain it. Once the lock is recorded nothing
     * undoes it: every later failure is caught and returned as a warning.
     *
     * @return array{alreadyLocked: bool, sessionsEnded: int|null, recoveryLinksCancelled: int|null, email: array{sent: bool, message: string}|null, connectors: list<array{connector: string|null, success: bool, message: string|null}>, warnings: list<string>}
     */
    public static function lock(User $User, string $reason, ?User $LockedBy = null): array
    {
        // finish even if the administrator closes the page
        ignore_user_abort(true);

        $personId = (int) $User->getValue('ID');
        $warnings = [];

        // one request at a time per person, so two cannot both open a lock
        $mutex = sprintf('SHA1(CONCAT(DATABASE(), "/account-lock/", %u))', $personId);

        if ('1' !== (string) DB::oneValue("SELECT GET_LOCK({$mutex}, 10)")) {
            throw new \RuntimeException('Another request is locking this account. Please try again.');
        }

        try {
            $repeated = static::isLocked($personId);

            if (!$repeated) {
                AccountLock::create([
                    'PersonID' => $personId,
                    'Reason' => $reason,
                    'CreatorID' => $LockedBy?->getValue('ID'),
                    'PasswordAtLock' => static::getCurrentPasswordHash($personId),
                ], true);
            }
        } finally {
            DB::oneValue("SELECT RELEASE_LOCK({$mutex})");
        }

        // read back, for the times the database filled in
        $Lock = AccountLock::getOpen($personId);

        $sessionsEnded = static::attempt(
            fn () => static::endSessions($personId),
            'The person\'s sessions could not be deleted. They are still refused while the account is locked.',
            $warnings
        );

        $linksCancelled = static::attempt(
            fn () => static::cancelRecoveryLinks($personId),
            'The person\'s password recovery links could not be cancelled.',
            $warnings
        );

        static::attempt(
            fn () => static::record(
                $personId,
                $Lock,
                $repeated ? AccountLockEvent::LOCK_REPEATED : AccountLockEvent::LOCKED,
                $reason,
                $LockedBy
            ),
            'The lock could not be written to the audit trail.',
            $warnings
        );

        $email = $repeated || !$Lock instanceof AccountLock ? null : static::sendCode($User, $Lock, $LockedBy, $warnings);

        return [
            'alreadyLocked' => $repeated,
            'sessionsEnded' => $sessionsEnded,
            'recoveryLinksCancelled' => $linksCancelled,
            'email' => $email,
            'connectors' => static::notifyConnectors($User, $reason, $LockedBy, $repeated, $warnings),
            'warnings' => $warnings,
        ];
    }

    /**
     * Replace the unlock code and email the new one
     *
     * @return array{email: array{sent: bool, message: string}, warnings: list<string>}|null null when the account is not locked
     */
    public static function sendNewCode(User $User, ?User $SentBy = null): ?array
    {
        $Lock = AccountLock::getOpen((int) $User->getValue('ID'));

        if (!$Lock instanceof AccountLock) {
            return null;
        }

        $warnings = [];
        $email = static::sendCode($User, $Lock, $SentBy, $warnings);

        return ['email' => $email, 'warnings' => $warnings];
    }

    /**
     * Lift a lock without a code, leaving the password as it is
     *
     * @return bool false when the account was not locked
     */
    public static function unlock(User $User, ?User $UnlockedBy = null): bool
    {
        return static::endLock((int) $User->getValue('ID'), 'administrator', $UnlockedBy);
    }


    // getting back in

    /**
     * Exchange a code and a new password for an unlocked account. The lock
     * lifts only once the new password is saved.
     *
     * Every failure of the username or code returns null, so that the caller
     * cannot tell them apart.
     *
     * @throws UnacceptablePasswordException when the code is right but the password is not acceptable; the code stays usable
     */
    public static function redeemCode(
        string $username,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $password
    ): ?User {
        $userClass = User::$defaultClass;
        $User = $userClass::withoutCache(fn () => $userClass::getByUsername($username));
        $Lock = $User instanceof User && $User->hasAccountLevel('User')
            ? AccountLock::getOpen((int) $User->getValue('ID'))
            : null;

        if (!$User instanceof User || !$Lock instanceof AccountLock || $Lock->CodeHash === null || !static::claimTry($Lock)) {
            // take as long as a comparison would
            password_hash($code, PASSWORD_DEFAULT);

            return null;
        }

        $personId = (int) $User->getValue('ID');

        if (!password_verify($code, $Lock->CodeHash)) {
            static::record($personId, $Lock, AccountLockEvent::CODE_FAILED);

            return null;
        }

        // use up the code before acting on it, so it works for one request only
        DB::nonQuery(
            'UPDATE `%s` SET CodeHash = NULL WHERE ID = %u AND Ended IS NULL AND CodeHash = "%s"',
            [AccountLock::$tableName, $Lock->ID, DB::escape($Lock->CodeHash)]
        );

        if (DB::affectedRows() !== 1) {
            return null;
        }

        try {
            $User->setClearPassword($password);
            $User->save();
        } catch (\Throwable $e) {
            // give back the code and the try, unless a new code was sent meanwhile
            DB::nonQuery(
                'UPDATE `%s` SET CodeHash = "%s", CodeTries = CodeTries - 1 WHERE ID = %u AND Ended IS NULL AND CodeHash IS NULL AND CodeTries > 0',
                [AccountLock::$tableName, DB::escape($Lock->CodeHash), $Lock->ID]
            );

            throw $e;
        }

        static::endSessions($personId);
        static::cancelRecoveryLinks($personId);
        static::endLock($personId, 'code', $User);

        return $User;
    }

    /**
     * Count a try against the live code, in one statement so that parallel
     * requests cannot pass the limit. Must come before the comparison.
     */
    protected static function claimTry(AccountLock $Lock): bool
    {
        DB::nonQuery(
            'UPDATE `%s` SET CodeTries = CodeTries + 1 WHERE ID = %u AND Ended IS NULL AND CodeHash = "%s" AND CodeTries < %u AND CodeExpires > NOW()',
            [AccountLock::$tableName, $Lock->ID, DB::escape($Lock->CodeHash), static::$maxCodeTries]
        );

        return DB::affectedRows() === 1;
    }


    // passwords

    /**
     * Whether an account that has been locked has had this password before.
     * Always false for an account that has never been locked.
     */
    public static function isPreviousPassword(User $User, #[\SensitiveParameter] string $password): bool
    {
        $personId = (int) $User->getValue('ID');

        if (!static::wasEverLocked($personId)) {
            return false;
        }

        // BINARY: the column's collation would fold hashes differing in case
        $hashes = array_map(strval(...), array_unique([
            (string) static::getCurrentPasswordHash($personId),
            ...DB::allValues(
                'Password',
                'SELECT DISTINCT BINARY Password AS Password FROM `%s` WHERE ID = %u AND Password IS NOT NULL',
                [User::getHistoryTableName(), $personId]
            ),
            ...DB::allValues(
                'PasswordAtLock',
                'SELECT PasswordAtLock FROM `%s` WHERE PersonID = %u AND PasswordAtLock IS NOT NULL',
                [AccountLock::$tableName, $personId]
            ),
        ]));

        foreach ($hashes as $hash) {
            if ($hash === '') {
                continue;
            }

            // the two kinds User::verifyPassword() accepts
            $matches = $hash[0] === '$'
                ? password_verify($password, $hash)
                : hash_equals(strtolower($hash), sha1($password));

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    protected static function getCurrentPasswordHash(int $personId): ?string
    {
        $hash = DB::oneValue('SELECT Password FROM `%s` WHERE ID = %u', [User::$tableName, $personId]);

        return is_string($hash) && $hash !== '' ? $hash : null;
    }


    // steps

    protected static function endSessions(int $personId): int
    {
        try {
            DB::nonQuery('DELETE FROM `%s` WHERE PersonID = %u', [\Session::$tableName, $personId]);
        } catch (\TableNotFoundException) {
            return 0;
        }

        return DB::affectedRows();
    }

    public static function cancelRecoveryLinks(int $personId): int
    {
        try {
            DB::nonQuery(
                'UPDATE `%s` SET Expires = NOW() - INTERVAL 1 DAY WHERE Class = "%s" AND CreatorID = %u AND Used IS NULL AND Expires > NOW() - INTERVAL 1 DAY',
                [\Token::$tableName, DB::escape(\PasswordToken::class), $personId]
            );
        } catch (\TableNotFoundException) {
            return 0;
        }

        return DB::affectedRows();
    }

    protected static function endLock(int $personId, string $how, ?User $EndedBy): bool
    {
        $Lock = AccountLock::getOpen($personId);

        if (!$Lock instanceof AccountLock) {
            return false;
        }

        // merging two locked people can leave more than one open
        DB::nonQuery(
            'UPDATE `%s` SET Ended = NOW(), EndedByID = %s, EndedHow = "%s", CodeHash = NULL WHERE PersonID = %u AND Ended IS NULL',
            [
                AccountLock::$tableName,
                $EndedBy instanceof User ? (int) $EndedBy->getValue('ID') : 'NULL',
                DB::escape($how),
                $personId,
            ]
        );

        if (DB::affectedRows() < 1) {
            return false;
        }

        static::record(
            $personId,
            $Lock,
            AccountLockEvent::UNLOCKED,
            $how === 'code' ? 'With a code and a new password' : 'By an administrator, without a code',
            $EndedBy
        );

        return true;
    }

    /**
     * Make a code and email it, and store its hash once the email is on its
     * way. Until then the code opens nothing, so one that ends up in the log
     * of a failed delivery is worthless, and an earlier code keeps working.
     *
     * @param list<string> $warnings
     *
     * @return array{sent: bool, message: string}
     */
    protected static function sendCode(User $User, AccountLock $Lock, ?User $SentBy, array &$warnings): array
    {
        $sent = false;
        $recipients = [];
        $failure = 'No email went out: sending it failed.';

        try {
            $recipients = static::getCodeRecipients($User);

            if ($recipients === []) {
                $failure = 'No email went out: there is no advisor with an email address, and no fallback recipients are configured.';
            } else {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

                $emailed = Mailer::sendFromTemplate($recipients, static::$emailTemplate, [
                    'Person' => $User,
                    'Lock' => $Lock,
                    'code' => $code,
                    'expires' => time() + static::$codeLifetime,
                ]);

                if ($emailed) {
                    $failure = 'An email went out, but the code in it does not work. Send a new one.';
                    $sent = static::storeCode($Lock, $code);
                }
            }
        } catch (\Throwable $e) {
            static::logFailure('Could not send an account unlock code', $e);
        }

        $message = $sent ? sprintf('The unlock code was emailed to %s.', implode(', ', $recipients)) : $failure;

        if (!$sent) {
            $warnings[] = $message;
        }

        static::attempt(
            fn () => static::record(
                (int) $User->getValue('ID'),
                $Lock,
                $sent ? AccountLockEvent::CODE_SENT : AccountLockEvent::CODE_NOT_SENT,
                $message,
                $SentBy
            ),
            'The email could not be written to the audit trail.',
            $warnings
        );

        return ['sent' => $sent, 'message' => $message];
    }

    protected static function storeCode(AccountLock $Lock, #[\SensitiveParameter] string $code): bool
    {
        DB::nonQuery(
            'UPDATE `%s` SET CodeHash = "%s", CodeIssued = NOW(), CodeExpires = NOW() + INTERVAL %u SECOND, CodeTries = 0 WHERE ID = %u AND Ended IS NULL',
            [AccountLock::$tableName, DB::escape(password_hash($code, PASSWORD_DEFAULT)), static::$codeLifetime, $Lock->ID]
        );

        return DB::affectedRows() === 1;
    }

    /**
     * @return list<string>
     */
    protected static function getCodeRecipients(User $User): array
    {
        $Advisor = $User instanceof Student ? $User->getValue('Advisor') : null;

        if (
            $Advisor instanceof User
            && $Advisor->getValue('AccountLevel') !== 'Disabled'
            && $Advisor->getValue('PrimaryEmail') !== null
            && $Advisor->getValue('ID') !== $User->getValue('ID')
            && !static::isLocked((int) $Advisor->getValue('ID'))
        ) {
            return [(string) $Advisor->getValue('PrimaryEmail')];
        }

        return array_values(static::$fallbackRecipients);
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<array{connector: string|null, success: bool, message: string|null}>
     */
    protected static function notifyConnectors(User $User, string $reason, ?User $LockedBy, bool $repeated, array &$warnings): array
    {
        try {
            $event = EventBus::fireEvent('accountLocked', 'Slate/People', [
                'Person' => $User,
                'reason' => $reason,
                'LockedBy' => $LockedBy,
                'repeated' => $repeated,
            ]);
        } catch (\Throwable $e) {
            static::logFailure('An accountLocked event handler failed', $e);
            $warnings[] = 'A connected system failed to act on the lock, and others may not have been told. Check them by hand.';

            return [['connector' => null, 'success' => false, 'message' => $e->getMessage()]];
        }

        $outcomes = [];

        foreach ($event['RESULTS'] as $result) {
            if (!is_array($result)) {
                continue;
            }

            $outcome = [
                'connector' => isset($result['connector']) ? (string) $result['connector'] : null,
                'success' => ($result['success'] ?? false) === true,
                'message' => isset($result['message']) ? (string) $result['message'] : null,
            ];

            if (!$outcome['success']) {
                $warnings[] = sprintf(
                    '%s: %s',
                    $outcome['connector'] ?? 'A connected system',
                    $outcome['message'] ?? 'failed to act on the lock.'
                );
            }

            $outcomes[] = $outcome;
        }

        return $outcomes;
    }

    protected static function record(int $personId, ?AccountLock $Lock, string $type, ?string $detail = null, ?User $By = null): void
    {
        $address = Client::getAddress();
        $ip = $address ? ip2long((string) $address) : false;

        AccountLockEvent::create([
            'PersonID' => $personId,
            'LockID' => $Lock?->ID,
            'Type' => $type,
            'Detail' => $detail,
            'IP' => $ip === false ? null : $ip,
            'CreatorID' => $By?->getValue('ID'),
        ], true);
    }

    /**
     * Run a step that must not undo the lock by failing
     *
     * @template T
     *
     * @param callable(): T $step
     * @param list<string> $warnings
     *
     * @return T|null
     */
    protected static function attempt(callable $step, string $warning, array &$warnings): mixed
    {
        try {
            return $step();
        } catch (\Throwable $e) {
            static::logFailure($warning, $e);
            $warnings[] = $warning;

            return null;
        }
    }

    /**
     * Log a failure without its trace, whose arguments could hold a code
     */
    protected static function logFailure(string $message, \Throwable $e): void
    {
        Logger::getLogger()->error($message, [
            'exceptionClass' => $e::class,
            'exceptionMessage' => $e->getMessage(),
        ]);
    }


    // refusing requests

    /**
     * Refuse a session that is about to be saved for a locked person: called
     * for every request that resumes a session and every one that signs in.
     */
    public static function refuseLockedSession(\Session $Session): void
    {
        $personId = $Session instanceof \UserSession ? (int) $Session->PersonID : 0;

        if (!static::isLocked($personId)) {
            return;
        }

        static::endSessions($personId);

        if (PHP_SAPI === 'cli') {
            throw new AccountLockedException(static::LOCKED_MESSAGE);
        }

        LockedAccountRequestHandler::respondLocked();
    }

    /**
     * Answer a login attempt on a locked account with the locked screen.
     * Does nothing when there is no login form to answer, such as for HTTP
     * basic authentication: the caller then refuses the login as usual.
     */
    public static function refuseLockedLogin(string $username): void
    {
        if (PHP_SAPI === 'cli' || !isset($_REQUEST[\PasswordAuthenticator::$requestContainer]['username'])) {
            return;
        }

        // counts toward the login throttle, as a wrong password does
        $address = Client::getAddress();
        \Emergence\People\LoginAttempt::create([
            'Username' => $username,
            'IP' => $address ? sprintf('%u', ip2long((string) $address)) : null,
        ], true);

        LockedAccountRequestHandler::respondLocked($username);
    }
}
