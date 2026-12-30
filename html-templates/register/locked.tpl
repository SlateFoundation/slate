{extends "designs/site.tpl"}

{block "title"}Account Locked &mdash; {$dwoo.parent}{/block}

{block "content"}
    <header class="page-header">
        <h1 class="header-title title-1">This account is locked</h1>
    </header>

    <p class="page-info">This account was locked because of suspicious activity. See your advisor for a 6 digit code to unlock it.</p>

    <p>When you have the code, enter it here and choose a new password. It must be one you have never used on this account.</p>

    {if $error}
        <div class="notify error">{$error|escape}</div>
    {/if}

    <form method="POST" action="/register/locked" class="generic single" id="account-unlock-form" autocomplete="off">
        <fieldset class="shrink">
            {field inputName=username label='Username' required=true default=$username}
            {field inputName=code label='6 digit code' required=true attribs='inputmode="numeric" autocomplete="one-time-code" maxlength="7"'}
            {field inputName=password type=password label='New Password' required=true hint=Slate\People\PasswordRequirements::describe() attribs='autocomplete="new-password"'}
            {field inputName=passwordConfirm type=password label='Confirm' required=true hint='Type the same password twice to confirm it' attribs='autocomplete="new-password"'}

            <div class="submit-area">
                <input type="submit" class="button submit" value="Unlock Account">
            </div>
        </fieldset>
    </form>
{/block}
