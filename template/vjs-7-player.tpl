{html_head}
<link href="{$VIDEOJS_PATH|escape:'html'}video-js-7/video-js.min.css" rel="stylesheet">
<script src="{$VIDEOJS_PATH|escape:'html'}video-js-7/video.min.js"></script>
<style>
{literal}
.video-container {
    width: 100%;
    max-width: {/literal}{$WIDTH|string_format:"%d"}{literal}px;
    margin: 0 auto;
    position: relative;
    display: flex;
    justify-content: center;
}

.video-js {
    position: relative;
    padding-top: {/literal}{$RATIO|string_format:"%.2F"}{literal}%;
    width: 100%;
    height: 0;
    max-width: {/literal}{$WIDTH|string_format:"%d"}{literal}px;
    margin: 0 auto;
}

/* Ensure video element maintains aspect ratio */
.video-js .vjs-tech {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    object-fit: contain !important;
}

/* Override vjs-fluid class */
.video-js.vjs-fluid {
    padding-top: {/literal}{$RATIO|string_format:"%.2F"}{literal}% !important;
}

/* Mobile adjustments */
@media (max-width: 768px) {
    .video-container {
        max-width: 100vw;
        max-height: 80vh;
    }

    .video-js {
        max-height: 80vh;
    }
}
{/literal}
</style>
{if not empty($VIDEOJS_CUSTOMCSS)}
<style>{$VIDEOJS_CUSTOMCSS}</style>
{/if}
{/html_head}
<div class="video-container">
<video id="my_video_1" class="video-js vjs-fluid {$VIDEOJS_SKIN|default:'vjs-default-skin'|escape:'html'}"{if not empty($VJS_CONTROLS)} controls{/if}{if not empty($VJS_AUTOPLAY)} autoplay{/if}{if not empty($VJS_LOOP)} loop{/if} preload="{$VJS_PRELOAD|default:'none'|escape:'html'}" poster="{$VIDEOJS_POSTER_URL|escape:'html'}" data-setup='{}' x-webkit-airplay="allow">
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
</div>
{footer_script}
{literal}
// Once the video is ready
videojs("my_video_1", {}, function(){
    var player = this;
    player.volume({/literal}{$volume|string_format:"%.2F"}{literal});

    // Force aspect ratio
    var tech = player.el().querySelector('.vjs-tech');
    if (tech) {
        tech.style.objectFit = 'contain';
    }
});
{/literal}
{/footer_script}
