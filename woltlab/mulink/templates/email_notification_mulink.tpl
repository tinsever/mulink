{if $mimeType === 'text/plain'}
{unsafe:$mulinkNotification->title}{if $mulinkNotification->body}


{unsafe:$mulinkNotification->body}{/if}


{unsafe:$notificationURL} {* this line ends with a space *}
{else}
	{capture assign='mulinkContent'}
	<table cellpadding="0" cellspacing="0" border="0">
		<tr>
			<td class="boxContent">
				<div class="containerHeadline"><h3>{$mulinkNotification->title}</h3></div>
				{if $mulinkNotification->body}<div>{unsafe:$mulinkNotification->body|newlineToBreak}</div>{/if}
			</td>
		</tr>
	</table>
	{/capture}
	{include file='email_paddingHelper' block=true class='box48' content=$mulinkContent sandbox=true}
{/if}
