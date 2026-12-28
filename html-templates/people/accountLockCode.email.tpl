{$subject = cat('Account locked: ', $Person->FullName)}
<html>
    <body>
        <p>The {Site::getConfig(primary_hostname)|escape} account of <strong>{$Person->FullName|escape}</strong> ({$Person->Username|escape}) is locked, because someone else may have been using it.</p>

        <p>
            Locked: {$Lock->Created|date_format:'%B %e, %Y at %l:%M %p'}<br>
            {if $Lock->Creator}Locked by: {$Lock->Creator->FullName|escape}<br>{/if}
            Reason: {$Lock->Reason|escape}
        </p>

        <p>Their code to unlock it:</p>

        <p style="font-size: 2em; letter-spacing: 0.2em;"><strong>{$code|escape}</strong></p>

        <p><strong>Give them this code in person or by phone. Never send it by replying to an email from their account:</strong> someone else may be reading it.</p>

        <p>They log in as usual, and are asked for the code and a new password. The code works once, until {$expires|date_format:'%B %e, %Y at %l:%M %p'}. If it stops working, an administrator can send you a new one.</p>
    </body>
</html>
