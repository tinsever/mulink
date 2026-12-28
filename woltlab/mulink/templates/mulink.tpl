{if $mulinkPage === null}
	{include file='header' __disableAds=true}

	<woltlab-core-notice type="{if $mulinkStatus === 'empty'}info{else}warning{/if}">{lang}wcf.mulink.unavailable.{if $mulinkStatus === 'empty'}empty{else}paused{/if}{/lang}</woltlab-core-notice>
	{if $mulinkIsOperator}
		<div class="formSubmit"><a href="{link controller='MulinkOverview' isACP=true}{/link}" class="button buttonPrimary">{icon name='gear'} <span>{lang}wcf.mulink.unavailable.acp{/lang}</span></a></div>
	{/if}

	{include file='footer'}
{else}
	{capture assign='pageTitle'}{$mulinkPage->title}{if $mulinkRoute !== '' && $mulinkPage->title !== $mulinkState->name} - {$mulinkState->name}{/if}{/capture}
	{capture assign='contentTitle'}{$mulinkPage->title}{/capture}
	{capture assign='contentTitleBadge'}{unsafe:$mulinkBadge}{/capture}
	{capture assign='contentDescription'}{$mulinkPage->intro}{/capture}
	{capture assign='contentHeaderNavigation'}{unsafe:$mulinkActions}{/capture}

	{capture append='headContent'}
		<link rel="stylesheet" href="{$__wcf->getPath()}style/mulink/mu.css?v={LAST_UPDATE_TIME}">
		{foreach from=$mulinkPage->feeds item=feed}
			<link rel="alternate" type="{$feed[type]}" title="{$feed[title]}" href="{$feed[url]}">
		{/foreach}
	{/capture}

	{capture assign='sidebarLeft'}
		{if $mulinkFigure !== null}
			<section class="box mulinkFigureBox" data-static-box-identifier="com.tinsever.wcf.mulink.Figure">
				<h2 class="boxTitle">{lang}wcf.mulink.figure.active{/lang}</h2>
				<div class="boxContent">
					<a class="mu-entity" href="{$mulinkFigureLink}">{unsafe:$mulinkFigureAvatar}<span class="mu-stack"><span class="mu-entity-name">{$mulinkFigure->name}</span><span class="mu-stack-sub">{if $mulinkFigure->kind === 'player'}{$mulinkFigure->kindTitle()}, {/if}{$mulinkFigure->address}</span></span></a>
					{if $mulinkFigures|count > 1}
						<form method="post" action="{$mulinkSwitchLink}" class="mulinkFigureSwitch">
							<label for="mulinkFigureSelect" class="mu-visually-hidden">{lang}wcf.mulink.figure.switch{/lang}</label>
							<select id="mulinkFigureSelect" name="figure">
								{foreach from=$mulinkFigures item=figure}
									<option value="{$figure->id}"{if $figure->id === $mulinkFigure->id} selected{/if}>{$figure->name}{if $figure->kind === 'player'} ({$figure->kindTitle()}){/if}</option>
								{/foreach}
							</select>
							<button type="submit" class="button small">{lang}wcf.mulink.figure.switch.submit{/lang}</button>
							<input type="hidden" name="back" value="{$mulinkRoute}">
							<input type="hidden" name="t" value="{csrfToken type=raw}">
						</form>
					{/if}
				</div>
			</section>
		{/if}

		{foreach from=$mulinkMenu item=group}
			<section class="box" data-static-box-identifier="com.tinsever.wcf.mulink.Menu.{$group[key]}">
				<h2 class="boxTitle">{if $group[title] === ''}{$mulinkState->name}{else}{$group[title]}{/if}</h2>

				<nav class="boxContent" aria-label="{if $group[title] === ''}{$mulinkState->name}{else}{$group[title]}{/if}">
					<ol class="boxMenu">
						{foreach from=$group[links] item=item}
							<li{if $item[key] === $mulinkPage->nav} class="active"{/if}>
								<a href="{$item[link]}" class="boxMenuLink"{if $item[key] === $mulinkPage->nav} aria-current="page"{/if}>
									<span class="boxMenuLinkTitle">{$item[title]}</span>
									{if $item[count] > 0}<span class="boxMenuLinkOutstandingItems badge badgeUpdate" aria-label="{lang count=$item[count]}wcf.mulink.menu.count{/lang}">{#$item[count]}</span>{/if}
								</a>
							</li>
						{/foreach}
					</ol>
				</nav>
			</section>
		{/foreach}

		{if $mulinkStates|count > 0}
			<section class="box" data-static-box-identifier="com.tinsever.wcf.mulink.States">
				<h2 class="boxTitle">{lang}wcf.mulink.states{/lang}</h2>

				<nav class="boxContent">
					<ol class="boxMenu">
						{foreach from=$mulinkStates item=state}
							<li{if $state[active]} class="active"{/if}><a href="{$state[link]}" class="boxMenuLink"><span class="boxMenuLinkTitle">{$state[name]}</span></a></li>
						{/foreach}
					</ol>
				</nav>
			</section>
		{/if}
	{/capture}

	{include file='header' __sidebarLeftHasMenu=true}

	{if $mulinkFigure !== null}
		<a class="mulinkActing" href="{$mulinkFiguresLink}">
			{unsafe:$mulinkFigureAvatar}
			<span class="mulinkActingText">{lang}wcf.mulink.figure.acting{/lang}{if $mulinkFigure->kind === 'player'} ({$mulinkFigure->kindTitle()}){/if}</span>
			{if $mulinkFigures|count > 1}<span class="mulinkActingSwitch">{lang}wcf.mulink.figure.switch.submit{/lang}</span>{/if}
		</a>
	{/if}

	<div class="mulink">
		{if $mulinkPage->flash}
			<woltlab-core-notice type="{if $mulinkPage->flash[tone] === 'danger'}error{elseif $mulinkPage->flash[tone]|in_array:$mulinkNoticeTypes}{$mulinkPage->flash[tone]}{else}info{/if}">{$mulinkPage->flash[text]}</woltlab-core-notice>
		{/if}

		{unsafe:$mulinkContent}
	</div>

	{if $mulinkFooter|count > 0}
		<nav class="mulinkFooter" aria-label="{$mulinkState->name}">
			<ul class="inlineList dotSeparated">
				{foreach from=$mulinkFooter item=link}
					<li><a href="{$link[link]}">{$link[title]}</a></li>
				{/foreach}
			</ul>
		</nav>
	{/if}

	<script data-relocate="true" src="{$__wcf->getPath()}js/mulink/mu.js?v={LAST_UPDATE_TIME}"></script>
	<script data-relocate="true" src="{$__wcf->getPath()}js/mulink/forum.js?v={LAST_UPDATE_TIME}"></script>

	{include file='footer'}
{/if}
