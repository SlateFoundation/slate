{extends "designs/site.tpl"}

{block "title"}Account lock: {$data.username|escape} &mdash; {$dwoo.parent}{/block}

{block "content"}
    {$personUrl = cat('/people/', $data.personID)}

    <header class="page-header">
        <h2 class="header-title">Account lock: <a href="/people/{$data.username|escape:url}">{$data.username|escape}</a></h2>
    </header>

    {if $message}
        <div class="notify">{$message|escape}</div>
    {/if}

    {foreach item=warning from=$warnings}
        <div class="notify error">{$warning|escape}</div>
    {/foreach}

    {foreach item=outcome from=$connectors}
        {if $outcome.success}
            <div class="notify">{$outcome.connector|escape}: {$outcome.message|default:'done'|escape}</div>
        {/if}
    {/foreach}

    {if $data.locked}
        <p>
            <strong>Locked</strong> {$data.lock.lockedAt|date_format:'%b %e, %Y %l:%M %p'}{if $data.lock.lockedBy} by {$data.lock.lockedBy.name|escape}{/if}.
            Reason: {$data.lock.reason|escape}
        </p>

        <p>
            {if $data.lock.code.status == 'live'}
                The unlock code works until {$data.lock.code.expiresAt|date_format:'%b %e, %Y %l:%M %p'}, with {$data.lock.code.triesLeft} tries left.
            {elseif $data.lock.code.status == 'expired'}
                The unlock code has expired.
            {elseif $data.lock.code.status == 'used-up'}
                The unlock code stopped working after too many wrong tries.
            {else}
                There is no unlock code.
            {/if}
        </p>

        <form method="POST" action="{$personUrl}/lock/code">
            <input type="submit" class="button" value="Send a New Code">
            Emails a new code to the advisor. The old one stops working.
        </form>

        <form method="POST" action="{$personUrl}/unlock">
            <input type="submit" class="button" value="Unlock Without a Code">
            Leaves the password as it is. Only for a lock made by mistake.
        </form>
    {else}
        <p>This account is not locked.</p>

        <form method="POST" action="{$personUrl}/lock" class="generic single">
            <fieldset class="shrink">
                <p>Locking ends every session, turns off password recovery, and emails the person's advisor a code to unlock the account with.</p>
                {field inputName=reason label='Reason' required=true hint='Shown to the advisor'}
                <div class="submit-area">
                    <input type="submit" class="button submit" value="Lock Account">
                </div>
            </fieldset>
        </form>
    {/if}

    {if $data.events}
        <h3>History</h3>
        <table class="row-stripes">
            <thead>
                <tr><th>When</th><th>What</th><th>Who</th><th>From</th><th>Details</th></tr>
            </thead>
            <tbody>
                {foreach item=event from=$data.events}
                    <tr>
                        <td>{$event.at|date_format:'%b %e, %Y %l:%M %p'}</td>
                        <td>{$event.type|escape}</td>
                        <td>{if $event.by}{$event.by.name|escape}{/if}</td>
                        <td>{$event.ip|escape}</td>
                        <td>{$event.detail|escape}</td>
                    </tr>
                {/foreach}
            </tbody>
        </table>
    {/if}
{/block}
