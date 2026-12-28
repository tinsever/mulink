{include file='header' pageTitle='wcf.acp.mulink.restore'}

<header class="contentHeader">
	<div class="contentHeaderTitle">
		<h1 class="contentTitle">{lang}wcf.acp.mulink.restore{/lang}</h1>
		<p class="contentHeaderDescription">{lang}wcf.acp.mulink.restore.intro{/lang}</p>
	</div>
</header>

{include file='shared_formError'}

{if $status == 'secret'}
	<form method="post" action="{link controller='MulinkRestore'}{/link}" enctype="multipart/form-data">
		<section class="section">
			<h2 class="sectionTitle">{lang}wcf.acp.mulink.restore.secret{/lang}</h2>
			<p class="sectionDescription">{lang}wcf.acp.mulink.restore.secret.description{/lang}</p>

			<dl{if $errorField == 'secretFile'} class="formError"{/if}>
				<dt><label for="secretFile">{lang}wcf.acp.mulink.restore.secret.file{/lang}</label></dt>
				<dd>
					<input type="file" id="secretFile" name="secretFile" accept=".php">
					{if $errorField == 'secretFile'}<small class="innerError">{$errorType}</small>{/if}
				</dd>
			</dl>
		</section>

		<div class="formSubmit">
			<input type="submit" value="{lang}wcf.acp.mulink.restore.secret.submit{/lang}">
			<input type="hidden" name="mode" value="secret">
			{csrfToken}
		</div>
	</form>
{/if}

<form method="post" action="{link controller='MulinkRestore'}{/link}" enctype="multipart/form-data">
	<section class="section">
		<h2 class="sectionTitle">{lang}wcf.acp.mulink.restore.backup{/lang}</h2>
		<p class="sectionDescription">{lang}wcf.acp.mulink.restore.backup.description{/lang}</p>

		<dl{if $errorField == 'backupFile'} class="formError"{/if}>
			<dt><label for="backupFile">{lang}wcf.acp.mulink.restore.file{/lang}</label></dt>
			<dd>
				<input type="file" id="backupFile" name="backupFile" accept=".mu">
				{if $errorField == 'backupFile'}<small class="innerError">{$errorType}</small>{/if}
			</dd>
		</dl>

		<dl{if $errorField == 'password'} class="formError"{/if}>
			<dt><label for="password">{lang}wcf.acp.mulink.restore.password{/lang}</label></dt>
			<dd>
				<input type="password" id="password" name="password" class="medium" autocomplete="off">
				{if $errorField == 'password'}<small class="innerError">{$errorType}</small>{/if}
			</dd>
		</dl>

		{if $status == 'secret'}
			<dl{if $errorField == 'sure'} class="formError"{/if}>
				<dt></dt>
				<dd>
					<label><input type="checkbox" name="sure" value="1"{if $sure} checked{/if}> {lang}wcf.acp.mulink.restore.sure{/lang}</label>
					{if $errorField == 'sure'}<small class="innerError">{$errorType}</small>{/if}
				</dd>
			</dl>
		{/if}
	</section>

	<div class="formSubmit">
		<input type="submit" value="{lang}wcf.acp.mulink.restore.submit{/lang}">
		<input type="hidden" name="mode" value="backup">
		{csrfToken}
	</div>
</form>

{include file='footer'}
