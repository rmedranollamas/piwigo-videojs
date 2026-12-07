(function () {
  'use strict';

  function parseConfig(configEl) {
    try {
      var parsed = JSON.parse(configEl.textContent || '{}');
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (e) {
      return null;
    }
  }

  function validRotation(deg) {
    return deg === 90 || deg === 180 || deg === 270;
  }

  function initPlayer(configEl) {
    var cfg = parseConfig(configEl);
    if (!cfg || typeof cfg.domId !== 'string' || cfg.domId === '') {
      return;
    }

    var videoEl = document.getElementById(cfg.domId);
    if (!videoEl || videoEl.dataset.vjsInitialized === '1') {
      return;
    }
    videoEl.dataset.vjsInitialized = '1';

    var volume = (typeof cfg.volume === 'number' && isFinite(cfg.volume))
      ? Math.max(0, Math.min(1, cfg.volume))
      : 1;

    if (cfg.engine === 'videojs' && typeof window.videojs === 'function') {
      var playbackRates = Array.isArray(cfg.playbackRates) && cfg.playbackRates.length > 0
        ? cfg.playbackRates
        : [0.5, 1, 1.25, 1.5, 2];

      var player = window.videojs(videoEl, {
        controls: Boolean(cfg.controls),
        autoplay: Boolean(cfg.autoplay),
        loop: Boolean(cfg.loop),
        preload: typeof cfg.preload === 'string' ? cfg.preload : 'auto',
        fluid: true,
        aspectRatio: typeof cfg.aspectRatio === 'string' ? cfg.aspectRatio : '16:9',
        language: typeof cfg.language === 'string' ? cfg.language : 'en',
        playbackRates: playbackRates
      });

      player.ready(function () {
        player.volume(volume);
        if (volume === 0) {
          player.muted(true);
        }
        var el = player.el();
        var tech = el ? el.querySelector('.vjs-tech') : null;
        if (tech) {
          tech.style.objectFit = 'contain';
          if (validRotation(cfg.rotationCw)) {
            tech.style.transform = 'rotate(' + cfg.rotationCw + 'deg)';
          }
        }
      });
    } else {
      videoEl.volume = volume;
      if (volume === 0) {
        videoEl.muted = true;
      }
      if (validRotation(cfg.rotationCw)) {
        videoEl.style.transform = 'rotate(' + cfg.rotationCw + 'deg)';
      }
    }
  }

  function boot() {
    var nodes = document.querySelectorAll('script[type="application/json"][id^="vjs-config-"]');
    for (var i = 0; i < nodes.length; i++) {
      initPlayer(nodes[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
