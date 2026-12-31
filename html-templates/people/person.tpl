{extends designs/site.tpl}

{block "title"}{$data->FullName} &mdash; {$dwoo.parent}{/block}

{block "content"}
    {load_templates "subtemplates/blog.tpl"}

    {$Person = $data}
    {$ownProfile = tif($.User->ID == $Person->ID, true, false)}

    <div class="sidebar-layout">
        <div class="main-col">
            <div class="col-inner">

                <header class="page-header">
                    <h2 class="header-title">{$Person->FullName|escape} <small class="muted">Public Feed</small></h2>
                    <div class="header-buttons">
                        {if $ownProfile || (ProfileRequestHandler::$accountLevelEditOthers && $.User->hasAccountLevel(ProfileRequestHandler::$accountLevelEditOthers))}
                            <a class="button" href="/profile{tif $.User->ID != $Person->ID ? cat('?person=', $Person->ID)}">Edit Profile</a>
                        {/if}
                        {if !$ownProfile && $.Session->hasAccountLevel('Administrator') && $Person->isA('Emergence\People\User')}
                            <a class="button" href="/people/{$Person->ID}/lock">Account Lock</a>
                        {/if}
                        {if $ownProfile}
                            <a href="/blog/create" class="button primary">Create a Post</a>
                        {/if}
                    </div>
                </header>

                {$profilePosts = Slate\People\PeopleRequestHandler::getProfileBlogPosts($Person)}
                {foreach item=BlogPost from=$profilePosts.posts}
                    {blogPost $BlogPost headingLevel=h3}
                {foreachelse}
                    <p class="empty-text">No public blog posts yet. {if $ownProfile}<a href="/blog/create">Create a post.</a>{/if}</p>
                {/foreach}

                <footer class="page-footer">
                    {if $profilePosts.more}
                        <a href="{$profilePosts.moreUrl|escape}" class="button">All posts by {$Person->FullName|escape}&nbsp;&rarr;</a>
                    {/if}
                    <a href="/blog/rss?AuthorID={$Person->ID}"><img src="{versioned_url img/rss.png}" width=14 height=14 alt="RSS"></a>
                </footer>
            </div>
        </div>

        <div class="sidebar-col">
            <div class="col-inner">
                {if $Person->PrimaryPhoto}
                <div class="sidebar-item">
                    <a href="{$Person->PrimaryPhoto->WebPath}" class="display-photo-link"><img class="display-photo" src="{$Person->PrimaryPhoto->getThumbnailRequest(646,646)}" alt="Profile Photo: {$Person->FullName|escape}" style="max-width:100%;height:auto" width=323 height=323 /></a>
                </div>
                {/if}

                <div class="sidebar-item">
                {if $Person->Biography}
                    <div class="well about-bio">
                        <h3 class="well-title">Bio</h3>
                        {$Person->Biography|escape|markdown}
                    </div>
                {elseif $Person->About}
                    <div class="well about-bio">
                        <h3 class="well-title">About Me</h3>
                        {$Person->About|escape|markdown}
                    </div>
                {/if}
                </div>

                {if $.Session->hasAccountLevel('Staff')}
                    <div class="sidebar-item">
                        <div class="well profile-contact-info">
                            <h3 class="well-title">Contact Info <small class="muted">(Staff-Only)</small></h3>
                            <dl class="kv-list">
                                {if $Person->Email}
                                    <div class="dli">
                                        <dt>Email</dt>
                                        <dd><a href="mailto:{$Person->Email}" title="Email {$Person->FullName|escape}">{$Person->Email}</a></dd>
                                    </div>
                                {/if}

                                {if $Person->Phone}
                                    <div class="dli">
                                        <dt>Phone</dt>
                                        <!-- tel: URL scheme fails in desktop browsers -->
                                        <dd><!-- <a href="tel:{$Person->Phone}"> -->{$Person->Phone|phone}<!-- </a> --></dd>
                                    </div>
                                {/if}

                                {foreach $Person->Relationships Relationship}
                                    <div class="dli">
                                        <dt>{$Relationship->Label}</dt>
                                        <dd>{personLink $Relationship->RelatedPerson photo=no}</dd>
                                    </div>
                                {/foreach}
                            </dl>
                        </div>
                    </div>
                {/if}

                {template linksEntry entry}
                    {if $entry.href}<a href="{$entry.href|escape}">{/if}
                        {$entry.label|escape}
                    {if $entry.href}</a>{/if}
                {/template}

                {foreach item=linkGroup from=Slate\UI\UserProfile::getLinks($Person)}
                    <div class="sidebar-item">
                        <div class="well profile-contact-info">
                            <h3 class="well-title">{linksEntry $linkGroup}</h3>

                            <dl class="kv-list">
                                {foreach item=link from=$linkGroup.children}
                                    {if $link.children}
                                        <div class="dli">
                                            <dt>{linksEntry $link}</dt>
                                            {foreach item=subLink from=$link.children}
                                                <dd>{linksEntry $subLink}</dd>
                                            {/foreach}
                                        </div>
                                    {else}
                                        <dd>{linksEntry $link}</dd>
                                    {/if}
                                {/foreach}
                            </dl>
                        </div>
                    </div>
                {/foreach}
            </div>
        </div>
    </div>
{/block}
