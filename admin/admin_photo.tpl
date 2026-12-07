<h2>{'Edit photo'|@translate} <span class="image-id">#{$IMAGE_ID|escape:'html'}</span></h2>

<fieldset>
	<legend>{'SYNC_METADATA'|@translate}</legend>
	<div style="float: left;">
		<img src="{$TN_SRC|escape:'html'}" alt="{'POSTER'|@translate|escape:'html'}" style="border: 2px solid rgb(221, 221, 221);"/>
	</div>
	{if not empty($EXIF)}
		<div style="float: left; margin: auto; padding-left:20px; vertical-align:top;">
			<ul style="margin:0;">
				{foreach from=$EXIF key=name item=value}
				<li>{$name|escape:'html'}: {$value|escape:'html'}</li>
				{/foreach}
			</ul>
		</div>
	{/if}
	<form action="{$F_ACTION|escape:'html'}" method="post" id="videojs" style="float: left; margin: auto; padding-left:20px; vertical-align:top; text-align:left;">
		<input type="hidden" name="pwg_token" value="{$PWG_TOKEN|escape:'html'}"/>
		{include file=$VJS_SYNC_FIELDS_TPL vjs_prefix='vjs_' vjs_use_range=false vjs_show_overlay_preview=false vjs_show_meta_legend=false vjs_wrap_fieldsets=false}
		<p><input class="submit" type="submit" value="{'Submit'|@translate|escape:'html'}" name="vjs_sync"/></p>
	</form>

	<div style="clear: both; padding-top: 5px; border-top: 2px solid rgb(221, 221, 221);">
		<legend>{'Information'|@translate}</legend>
		<form action="{$F_ACTION|escape:'html'}" method="post" class="photoLinks vjs-delete-extra-form" style="text-align:left;" data-confirm="{'SYNC_DELETE_ASK'|@translate|escape:'html'}">
			<input type="hidden" name="pwg_token" value="{$PWG_TOKEN|escape:'html'}"/>
			<button type="submit" name="vjs_delete_extra" value="1" class="buttonLike icon-trash">{'SYNC_DELETE'|@translate|escape:'html'}</button>
		</form>
		{if not empty($INFOS)}
		<ul>
			{foreach from=$INFOS key=name item=data}
				{if $name == 'poster'}
					<li>{'POSTER'|@translate}: {$data|escape:'html'}</li>
				{else if $name == 'videoCount'}
					<li>{'VIDEO_SRC'|@translate}: {$data|escape:'html'}</li>
				{else if $name == 'videos'}
					<ul>
					{foreach from=$data item=video}
						<li>{$video|escape:'html'}</li>
					{/foreach}
					</ul>
				{else if $name == 'thumbnailCount'}
					<li>{'SYNC_THUMB'|@translate}: {$data|escape:'html'}</li>
				{else if $name == 'thumbnails'}
					<ul>
					{foreach from=$data item=thumb}
						<li>{$thumb.second|escape:'html'} s — {$thumb.source|escape:'html'}</li>
					{/foreach}
					</ul>
				{else if $name == 'subtitle'}
					<li>Subtitle: {$data|escape:'html'}</li>
				{/if}
			{/foreach}
		</ul>
		{/if}
	</div>

	<div style="clear: both; padding-top: 5px; border-top: 2px solid rgb(221, 221, 221);">
	<legend>{'Rotate'|@translate}</legend>
	<p style="text-align:left;">{'SYNC_DELETE_DESC'|@translate}</p>
	<form action="{$F_ACTION|escape:'html'}" method="post" id="videojs_rotate">
		<input type="hidden" name="pwg_token" value="{$PWG_TOKEN|escape:'html'}"/>
		<p style="text-align:left; margin-top:0;" id="angleSelection">
			<strong>{'Angle'|@translate}</strong>
			<br/>
			{foreach from=$angles item=angle}
			<label><input type="radio" name="angle" value="{$angle.value|escape:'html'}"{if $angle.value == $angle_selected} checked="checked"{/if}/> {$angle.name|escape:'html'}</label><br/>
			{/foreach}
		</p>
		<p style="text-align:left"><input class="submit" type="submit" value="{'Rotate'|@translate|escape:'html'}" name="videojs_rotate"/></p>
	</form>
</div>
</fieldset>

{combine_script id='vjs-admin' load='footer' path="`$VIDEOJS_PATH`assets/vjs-admin.js"}
