{* template/vjs-player.tpl — Unified CSP-Safe Native HTML5 & Video.js 7 Player Template *}
{html_head}
{if $PLAYER_ENGINE === 'videojs'}
<link rel="stylesheet" href="{$VIDEOJS_PATH|escape:'html'}video-js-7/video-js.min.css">
{/if}
<link rel="stylesheet" href="{$VIDEOJS_PATH|escape:'html'}assets/vjs-player.css">
{if not empty($VIDEOJS_CUSTOMCSS)}
<style>{$VIDEOJS_CUSTOMCSS}</style>
{/if}
{/html_head}

<div class="vjs-player-shell" style="--vjs-max-width: {$WIDTH|intval}px; --vjs-max-height: {$DERIV_MAX_HEIGHT|intval}px; --vjs-deriv-max-width: {$DERIV_MAX_WIDTH|intval}px; --vjs-aspect-ratio: {$WIDTH|intval} / {$HEIGHT|intval};">
  <video id="vjs-player-{$IMAGE_ID|intval}" class="{if $PLAYER_ENGINE === 'videojs'}video-js vjs-fluid {$VIDEOJS_SKIN|default:'vjs-default-skin'|escape:'html'} vjs-big-play-centered{else}vjs-native-html5{/if}"{if not empty($CONTROLS)} controls{/if}{if not empty($AUTOPLAY)} autoplay{/if}{if not empty($AUTOPLAY) or $volume == 0} muted{/if}{if not empty($LOOP)} loop{/if} playsinline preload="{$PRELOAD|default:'none'|escape:'html'}" poster="{$VIDEOJS_POSTER_URL|escape:'html'}" width="{$WIDTH|intval}" height="{$HEIGHT|intval}" x-webkit-airplay="allow">
{if not empty($videos)}
{foreach from=$videos item=video}
    <source src="{$video.src|escape:'html'}" type="{$video.ext|escape:'html'}" data-res="{$video.resolution|default:'SD'|escape:'html'}">
{/foreach}
{/if}
{if not empty($subtitle_tracks)}
{foreach from=$subtitle_tracks item=track}
    <track kind="subtitles" src="{$track.src|escape:'html'}" srclang="{$track.lang|escape:'html'}" label="{$track.label|escape:'html'}">
{/foreach}
{else}
{if not empty($subtitles)}
    <track kind="subtitles" src="{$subtitles.src|escape:'html'}" srclang="{$subtitles.srclang|escape:'html'}" label="{$subtitles.label|escape:'html'}">
{/if}
{/if}
    <p>{'Video playback is not supported by your browser.'|@translate|escape:'html'}</p>
  </video>
</div>

<script type="application/json" id="vjs-config-{$IMAGE_ID|intval}">{$PLAYER_CONFIG_JSON}</script>

{if $PLAYER_ENGINE === 'videojs'}
{combine_script id='videojs-core' load='footer' path="`$VIDEOJS_REL_PATH`video-js-7/video.min.js"}
{if not empty($VIDEOJS_LANG_EXISTS)}
{combine_script id='videojs-lang' load='footer' require='videojs-core' path="`$VIDEOJS_REL_PATH`video-js-7/lang/`$VIDEOJS_LANG`.js"}
{combine_script id='vjs-player-init' load='footer' require='videojs-lang' path="`$VIDEOJS_REL_PATH`assets/vjs-player.js"}
{else}
{combine_script id='vjs-player-init' load='footer' require='videojs-core' path="`$VIDEOJS_REL_PATH`assets/vjs-player.js"}
{/if}
{else}
{combine_script id='vjs-player-init' load='footer' path="`$VIDEOJS_REL_PATH`assets/vjs-player.js"}
{/if}
