<?php

// the framework saves the session on every request that resumes one and every
// time one becomes signed in, so no session of a locked person gets past here
// however it was made; see specs/behaviors/account-lock.md#while-locked
Slate\People\AccountLock\AccountLocker::refuseLockedSession($_EVENT['Record']);
