{include file='header' pageTitle='wcf.acp.mulink.overview'}

<header class="contentHeader">
	<div class="contentHeaderTitle">
		<h1 class="contentTitle">{lang}wcf.acp.mulink.overview{/lang}</h1>
		<p class="contentHeaderDescription">{lang}wcf.acp.mulink.overview.description{/lang}</p>
	</div>

	{hascontent}
		<nav class="contentHeaderNavigation">
			<ul>
				{content}
					{if $status == 'ready'}
						<li><a href="{$states[0][url]}" class="button">{icon name='house'} <span>{lang}wcf.acp.mulink.overview.open{/lang}</span></a></li>
						<li><a href="{link controller='MulinkSelfTest'}{/link}" class="button">{icon name='stethoscope'} <span>{lang}wcf.acp.menu.link.mulink.selfTest{/lang}</span></a></li>
					{/if}
					{event name='contentHeaderNavigation'}
				{/content}
			</ul>
		</nav>
	{/hascontent}
</header>

{event name='userNotice'}

{if $status == 'unsupported'}
	<woltlab-core-notice type="error">{lang}wcf.acp.mulink.unsupported{/lang}</woltlab-core-notice>
{elseif $status == 'empty'}
	<section class="section">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.empty{/lang}</h2>
		<div class="htmlContent">{lang}wcf.acp.mulink.empty.text{/lang}</div>
	</section>

	<div class="formSubmit">
		<a href="{link controller='MulinkSetup'}{/link}" class="button buttonPrimary">{lang}wcf.acp.mulink.setup{/lang}</a>
		<a href="{link controller='MulinkRestore'}{/link}" class="button">{lang}wcf.acp.mulink.restore{/lang}</a>
	</div>
{elseif $status == 'secret'}
	<woltlab-core-notice type="error">{lang}wcf.acp.mulink.secret{/lang}</woltlab-core-notice>

	<section class="section">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.secret.title{/lang}</h2>
		<div class="htmlContent">{lang}wcf.acp.mulink.secret.text{/lang}</div>
	</section>

	<div class="formSubmit">
		<a href="{link controller='MulinkRestore'}{/link}" class="button buttonPrimary">{lang}wcf.acp.mulink.restore{/lang}</a>
	</div>
{elseif $status == 'moved'}
	<woltlab-core-notice type="warning">{lang}wcf.acp.mulink.moved{/lang}</woltlab-core-notice>

	<section class="section">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.moved.title{/lang}</h2>
		<div class="htmlContent">{lang}wcf.acp.mulink.moved.text{/lang}</div>
	</section>

	<form method="post" action="{link controller='MulinkMove'}{/link}">
		<div class="formSubmit">
			<button type="submit" class="button buttonPrimary">{lang}wcf.acp.mulink.moved.confirm{/lang}</button>
			{csrfToken}
		</div>
	</form>
{else}
	{if $done}
		<woltlab-core-notice type="success">{lang}wcf.acp.mulink.done.{$done}{/lang}</woltlab-core-notice>
	{/if}
	{foreach from=$moduleErrors key='id' item='message'}
		<woltlab-core-notice type="error">{lang}wcf.acp.mulink.moduleError{/lang}</woltlab-core-notice>
	{/foreach}
	{if $backgroundQuiet}
		<woltlab-core-notice type="warning">{lang}wcf.acp.mulink.backgroundQuiet{/lang}</woltlab-core-notice>
	{/if}

	{foreach from=$recoveryMissing item='state'}
		<section class="section">
			<h2 class="sectionTitle">{lang}wcf.acp.mulink.recovery{/lang}</h2>
			<div class="htmlContent">{lang}wcf.acp.mulink.recovery.text{/lang}</div>
			<form method="post" action="{link controller='MulinkRecovery'}{/link}" class="jsMulinkRecovery">
				<div class="formSubmit">
					<input type="hidden" name="state" value="{$state[id]}">
					<button type="submit" class="button buttonPrimary">{lang}wcf.acp.mulink.recovery.download{/lang}</button>
					{csrfToken}
				</div>
			</form>
		</section>
	{/foreach}

	<section class="section tabularBox">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.states{/lang}</h2>
		<table class="table">
			<thead>
				<tr>
					<th class="columnTitle">{lang}wcf.acp.mulink.states.name{/lang}</th>
					<th class="columnText">{lang}wcf.acp.mulink.states.address{/lang}</th>
					<th class="columnText">{lang}wcf.acp.mulink.states.modules{/lang}</th>
					<th class="columnDigits">{lang}wcf.acp.mulink.states.peers{/lang}</th>
				</tr>
			</thead>
			<tbody>
				{foreach from=$states item='state'}
					<tr>
						<td class="columnTitle"><a href="{$state[adminUrl]}">{$state[name]}</a></td>
						<td class="columnText"><kbd>{$state[address]}</kbd></td>
						<td class="columnText">{if $state[modules]}{$state[modules]}{else}<span class="inputDisabled">{lang}wcf.acp.mulink.states.modules.none{/lang}</span>{/if}</td>
						<td class="columnDigits">{$state[peers]}</td>
					</tr>
				{/foreach}
			</tbody>
		</table>
	</section>

	{if $pages}
		<section class="section">
			<h2 class="sectionTitle">{lang}wcf.acp.mulink.pages{/lang}</h2>
			<p class="sectionDescription">{lang}wcf.acp.mulink.pages.description{/lang}</p>
			<ul style="display: flex; flex-wrap: wrap; gap: 10px; margin-top: 20px;">
				{foreach from=$pages item='adminPage'}
					<li><a href="{$adminPage[url]}" class="button">{$adminPage[title]}{if $adminPage[count]} <span class="badge badgeUpdate">{$adminPage[count]}</span>{/if}</a></li>
				{/foreach}
			</ul>
		</section>
	{/if}

	<section class="section">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.next{/lang}</h2>
		<div class="htmlContent">{lang}wcf.acp.mulink.next.text{/lang}</div>
	</section>

	{if $recoveryMissing}
		<script data-relocate="true">
			// Nach dem Herunterladen ist der Hinweis erledigt.
			document.querySelectorAll('.jsMulinkRecovery').forEach((form) => {
				form.addEventListener('submit', () => window.setTimeout(() => window.location.reload(), 2000));
			});
		</script>
	{/if}
{/if}

{include file='footer'}
