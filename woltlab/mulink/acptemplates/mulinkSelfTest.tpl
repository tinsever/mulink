{include file='header' pageTitle='wcf.acp.menu.link.mulink.selfTest'}

<header class="contentHeader">
	<div class="contentHeaderTitle">
		<h1 class="contentTitle">{lang}wcf.acp.menu.link.mulink.selfTest{/lang}</h1>
		<p class="contentHeaderDescription">{lang}wcf.acp.mulink.selfTest.description{/lang}</p>
	</div>

	<nav class="contentHeaderNavigation">
		<ul>
			<li><a href="{link controller='MulinkSelfTest'}{/link}" class="button">{icon name='arrows-rotate'} <span>{lang}wcf.acp.mulink.selfTest.again{/lang}</span></a></li>
			{event name='contentHeaderNavigation'}
		</ul>
	</nav>
</header>

{if $problems}
	<woltlab-core-notice type="warning">{lang}wcf.acp.mulink.selfTest.problems{/lang}</woltlab-core-notice>
{else}
	<woltlab-core-notice type="success">{lang}wcf.acp.mulink.selfTest.fine{/lang}</woltlab-core-notice>
{/if}

<section class="section">
	<h2 class="sectionTitle">{lang}wcf.acp.mulink.selfTest.results{/lang}</h2>

	{foreach from=$results item='result'}
		<dl{if $result[tone] == 'error'} class="formError"{/if}>
			<dt>{$result[title]}</dt>
			<dd>
				{if $result[tone] == 'success'}<span class="green">{icon name='check'}</span>{elseif $result[tone] == 'warning'}<span class="orange">{icon name='circle-exclamation'}</span>{else}<span class="red">{icon name='triangle-exclamation'}</span>{/if}
				{unsafe:$result[text]}
			</dd>
		</dl>
	{/foreach}
</section>

{if !$fileFine}
<section class="section">
	<h2 class="sectionTitle">{lang}wcf.acp.mulink.file{/lang}</h2>
	<p class="sectionDescription">{lang}wcf.acp.mulink.file.description{/lang}</p>

	{if !$fileCurrent}
		<dl>
			<dt><label for="mulinkFile">{lang}wcf.acp.mulink.file.content{/lang}</label></dt>
			<dd>
				<textarea id="mulinkFile" rows="8" readonly dir="ltr">{$fileContent}</textarea>
				<small>{lang}wcf.acp.mulink.file.content.description{/lang}</small>
			</dd>
		</dl>
	{/if}

	<dl>
		<dt><label for="mulinkApache">{lang}wcf.acp.mulink.file.apache{/lang}</label></dt>
		<dd>
			<textarea id="mulinkApache" rows="2" readonly dir="ltr">RewriteEngine On
RewriteRule ^\.well-known/mulink\.json$ {$forumPath}index.php?.well-known/mulink.json [L]</textarea>
			<small>{lang}wcf.acp.mulink.file.apache.description{/lang}</small>
		</dd>
	</dl>
	<dl>
		<dt><label for="mulinkNginx">{lang}wcf.acp.mulink.file.nginx{/lang}</label></dt>
		<dd>
			<textarea id="mulinkNginx" rows="1" readonly dir="ltr">location = /.well-known/mulink.json { rewrite ^ {$forumPath}index.php?.well-known/mulink.json last; }</textarea>
			<small>{lang}wcf.acp.mulink.file.nginx.description{/lang}</small>
		</dd>
	</dl>
</section>
{/if}

{include file='footer'}
