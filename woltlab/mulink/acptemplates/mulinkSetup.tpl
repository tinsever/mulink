{include file='header' pageTitle='wcf.acp.mulink.setup'}

<header class="contentHeader">
	<div class="contentHeaderTitle">
		<h1 class="contentTitle">{lang}wcf.acp.mulink.setup{/lang}</h1>
		<p class="contentHeaderDescription">{lang}wcf.acp.mulink.setup.intro{/lang}</p>
	</div>

	<nav class="contentHeaderNavigation">
		<ul>
			<li><a href="{link controller='MulinkRestore'}{/link}" class="button">{icon name='box-archive'} <span>{lang}wcf.acp.mulink.restore{/lang}</span></a></li>
			{event name='contentHeaderNavigation'}
		</ul>
	</nav>
</header>

{unsafe:$form->getHtml()}

<script data-relocate="true" src="{$__wcf->getPath()}js/mulink/setup.js?v={LAST_UPDATE_TIME}"></script>

{include file='footer'}
