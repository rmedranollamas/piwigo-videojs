{html_head}
<style>
{literal}
.video-js {
    display: block;
    width: 100%;
    height: auto;
    max-height: {/literal}{$DERIV_MAX_HEIGHT|string_format:"%d"}{literal}px;
    max-width: {/literal}{$DERIV_MAX_WIDTH|string_format:"%d"}{literal}px;
    margin: 0 auto;
}
{/literal}
</style>
{if not empty($VIDEOJS_CUSTOMCSS)}
<style>{$VIDEOJS_CUSTOMCSS}</style>
{/if}
{/html_head}

<video id="my_video_1" class="video-js"{if not empty($VJS_CONTROLS)} controls{/if}{if not empty($VJS_AUTOPLAY)} autoplay{/if}{if not empty($VJS_LOOP)} loop{/if}{if $volume == 0} muted{/if} playsinline preload="{$VJS_PRELOAD|default:'none'|escape:'html'}" poster="{$VIDEOJS_POSTER_URL|escape:'html'}" x-webkit-airplay="allow">
{if not empty($videos)}
{foreach from=$videos item=video}
    <source src="{$video.src|escape:'html'}" type="{$video.ext|escape:'html'}">
{/foreach}
{/if}
{if not empty($subtitles)}
    <track kind="subtitles" src="{$subtitles.src|escape:'html'}" srclang="{$subtitles.srclang|escape:'html'}" label="{$subtitles.label|escape:'html'}">
{/if}
    <p>Video Playback Not Supported<br/>Your browser does not support the video tag.</p>
</video>
{footer_script}
{literal}
(function() {
    var v = document.getElementById("my_video_1");
    if (v) {
        v.volume = {/literal}{$volume|string_format:"%.2F"}{literal};
    }
})();
{/literal}
{/footer_script}
