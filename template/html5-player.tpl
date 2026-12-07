{html_head}
<style>
{literal}
.video-js{ max-height: {/literal}{$DERIV_MAX_HEIGHT|string_format:"%d"}{literal}px; max-width: {/literal}{$DERIV_MAX_WIDTH|string_format:"%d"}{literal}px; margin: 0 auto; }
{/literal}
</style>
{if not empty($VIDEOJS_CUSTOMCSS)}
<style>{$VIDEOJS_CUSTOMCSS}</style>
{/if}
{/html_head}

<video id="my_video_1" class="video-js"{if not empty($VJS_CONTROLS)} controls{/if}{if not empty($VJS_AUTOPLAY)} autoplay{/if}{if not empty($VJS_LOOP)} loop{/if} preload="{$VJS_PRELOAD|default:'none'|escape:'html'}" poster="{$VIDEOJS_POSTER_URL|escape:'html'}" x-webkit-airplay="allow" width="100%" height="auto">
{if not empty($videos)}
{foreach from=$videos item=video}
    <source src="{$video.src|escape:'html'}" type="{$video.ext|escape:'html'}">
{/foreach}
{/if}
{if not empty($subtitle_track)}
    <track kind="subtitles" src="{$subtitle_track.src|escape:'html'}" srclang="{$subtitle_track.srclang|escape:'html'}" label="{$subtitle_track.label|escape:'html'}"></track>
{/if}
    <p>Video Playback Not Supported<br/>Your browser does not support the video tag.</p>
</video>
