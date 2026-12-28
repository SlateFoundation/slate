{extends "designs/site.tpl"}

{block "title"}Account Unlocked &mdash; {$dwoo.parent}{/block}

{block "content"}
    <header class="page-header">
        <h1 class="header-title title-1">Your account is unlocked</h1>
    </header>

    <p class="page-info">Your new password has been saved and you are logged in.</p>

    <p><a class="button submit" href="/dashboard">Continue to your dashboard</a></p>
{/block}
