<?php

declare(strict_types=1);

namespace Slate\People\AccountLock;

use Emergence\EventBus;
use Emergence\Logger;
use Emergence\People\User;
use Slate\People\PasswordRequirements;
use Slate\People\UnacceptablePasswordException;

/**
 * The locked screen and its unlock form, at /register/locked -- wired in
 * from Emergence\People\RegistrationRequestHandler.
 *
 * @see specs/api/account-lock.md#public-endpoints
 */
class LockedAccountRequestHandler extends \RequestHandler
{
    public static $userResponseModes = [
        'application/json' => 'json',
    ];

    public static function handleRequest()
    {
        if ($GLOBALS['Session']->PersonID) {
            return static::throwInvalidRequestError('You are already logged in.');
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return static::respond('register/locked', ['success' => true, 'error' => null, 'username' => '']);
        }

        // only ever from the body: a URL ends up in logs and browser history
        $requestData = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? \JSON::getRequestData() : $_POST;
        $requestData = is_array($requestData) ? $requestData : [];

        // keep them out of anything that reports on the request
        unset($_POST['code'], $_POST['password'], $_POST['passwordConfirm']);
        unset($_REQUEST['code'], $_REQUEST['password'], $_REQUEST['passwordConfirm']);

        $input = [];
        foreach (['username', 'code', 'password', 'passwordConfirm'] as $field) {
            $input[$field] = isset($requestData[$field]) && is_scalar($requestData[$field]) ? (string) $requestData[$field] : '';
        }

        $username = trim($input['username']);
        $code = (string) preg_replace('/\s+/', '', $input['code']);

        if ($username === '' || $code === '') {
            return static::respondFailure('Enter your username and the 6 digit code from your advisor.', $username);
        }

        if (strlen($input['password']) < PasswordRequirements::getMinLength()) {
            return static::respondFailure('Your new password must be at least '.PasswordRequirements::getMinLength().' characters long.', $username);
        }

        if ($input['password'] !== $input['passwordConfirm']) {
            return static::respondFailure('Enter your new password a second time for confirmation.', $username);
        }

        try {
            // before redeeming, which claims a try
            PasswordRequirements::check($input['password']);

            $User = AccountLocker::redeemCode($username, $code, $input['password']);
        } catch (UnacceptablePasswordException $e) {
            return static::respondFailure($e->getMessage(), $username);
        } catch (\Throwable $e) {
            Logger::getLogger()->error('Could not save the new password of a locked account', [
                'exceptionClass' => $e::class,
                'exceptionMessage' => $e->getMessage(),
            ]);

            return static::respondFailure('Your new password could not be saved, so your account is still locked. Please contact an administrator.', $username);
        }

        if (!$User instanceof User) {
            return static::respondFailure('That username and code do not match, or the code no longer works. After a few wrong tries a code stops working: ask your advisor for a new one.', $username);
        }

        // sign in
        $GLOBALS['Session'] = $GLOBALS['Session']->changeClass(\UserSession::class, [
            'PersonID' => $User->getValue('ID'),
        ]);

        EventBus::fireEvent('personAuthenticate', 'Emergence/People', [
            'Person' => $User,
            'requestData' => [],
            'authenticatorClass' => static::class,
        ]);

        return static::respond('register/unlocked', ['success' => true]);
    }

    /**
     * Answer the current request with the locked screen, whatever it asked for
     */
    public static function respondLocked(string $username = '')
    {
        // drop the session cookie and the login attempt, and continue as an
        // anonymous visitor: the page around the message shows who is logged in
        if (isset($_COOKIE[\Session::$cookieName])) {
            setcookie((string) \Session::$cookieName, '', [
                'expires' => time() - 3600,
                'path' => (string) \Session::$cookiePath,
                'domain' => (string) \Session::$cookieDomain,
            ]);
            unset($_COOKIE[\Session::$cookieName]);
        }

        $loginField = \PasswordAuthenticator::$requestContainer;
        unset($_REQUEST[$loginField], $_POST[$loginField], $_GET[$loginField]);

        $GLOBALS['Session'] = \UserSession::create([], false);

        if (
            (\Site::$pathStack[0] ?? '') === 'json'
            || ($_REQUEST['format'] ?? '') === 'json'
            || str_starts_with($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
        ) {
            static::$responseMode = 'json';
        }

        header('HTTP/1.1 401 Unauthorized');

        return static::respond('register/locked', [
            'success' => false,
            'loginRequired' => true,
            'accountLocked' => true,
            'error' => null,
            'message' => AccountLocker::LOCKED_MESSAGE,
            'username' => $username,
        ]);
    }

    protected static function respondFailure(string $error, string $username)
    {
        header('HTTP/1.1 400 Bad Request');

        return static::respond('register/locked', ['success' => false, 'error' => $error, 'username' => $username]);
    }
}
