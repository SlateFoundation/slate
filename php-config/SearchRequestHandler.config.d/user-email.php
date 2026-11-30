<?php

use Emergence\People\User;
use Emergence\People\ContactPoint\Email;

// Let staff find people by email address from the site search. Email addresses
// are enumerable only by staff, so other users get no email match.
//
// This file must sort after the framework's people.php, which registers the
// User search class; config.d files load in sorted filename order.
if (
    !empty($GLOBALS['Session'])
    && $GLOBALS['Session']->hasAccountLevel('Staff')
    && isset(SearchRequestHandler::$searchClasses[User::class])
) {
    SearchRequestHandler::$searchClasses[User::class]['fields'][] = [
        'field' => 'Email',
        'method' => 'sql',
        'sql' => 'ID IN (SELECT EmailPoint.PersonID FROM `'.Email::$tableName.'` EmailPoint'
            .' WHERE EmailPoint.Class = "'.DB::escape(Email::class).'"'
            .' AND EmailPoint.Data LIKE "%%%s%%")'
    ];
}
