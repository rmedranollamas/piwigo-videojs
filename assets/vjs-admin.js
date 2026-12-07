(function () {
  'use strict';

  function escapeAttrValue(value) {
    return String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
  }

  function bindPlayerToggle() {
    var select = document.getElementById('vjs_player');
    var panel = document.getElementById('player');
    if (!select || !panel) {
      return;
    }

    function updateVisibility() {
      var show = select.value === 'vjs-7-player.tpl';
      panel.hidden = !show;
      panel.style.display = show ? '' : 'none';
    }

    select.addEventListener('change', updateVisibility);
    updateVisibility();
  }

  function bindRangeOutputs() {
    var ranges = document.querySelectorAll('input[type="range"][id]');
    ranges.forEach(function (range) {
      var id = range.getAttribute('id');
      if (!id) {
        return;
      }

      var outputs = document.querySelectorAll('output[for="' + escapeAttrValue(id) + '"]');
      if (!outputs.length) {
        return;
      }

      function syncOutput() {
        outputs.forEach(function (out) {
          out.value = range.value;
          out.textContent = range.value;
        });
      }

      range.addEventListener('input', syncOutput);
      range.addEventListener('change', syncOutput);
      syncOutput();
    });
  }

  function bindCheckboxToggles() {
    var controls = document.querySelectorAll('input[type="checkbox"][data-vjs-toggle-target]');
    controls.forEach(function (checkbox) {
      var targetName = checkbox.getAttribute('data-vjs-toggle-target');
      if (!targetName) {
        return;
      }

      var scope = checkbox.form || document;
      var targets = scope.querySelectorAll('[data-vjs-toggle-group="' + escapeAttrValue(targetName) + '"]');
      if (!targets.length) {
        return;
      }

      function syncVisibility() {
        var enabled = Boolean(checkbox.checked);
        targets.forEach(function (el) {
          el.hidden = !enabled;
          el.setAttribute('aria-hidden', enabled ? 'false' : 'true');
        });
      }

      checkbox.addEventListener('change', syncVisibility);
      syncVisibility();
    });
  }

  function bindDeleteConfirmations() {
    var forms = document.querySelectorAll('.vjs-delete-extra-form');
    forms.forEach(function (form) {
      form.addEventListener('submit', function (event) {
        var message = form.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
          event.preventDefault();
        }
      });
    });
  }

  function bindTooltips() {
    if (
      typeof window.jQuery === 'function' &&
      window.jQuery.fn &&
      typeof window.jQuery.fn.tipTip === 'function'
    ) {
      window.jQuery('.showInfo').tipTip({
        delay: 0,
        fadeIn: 200,
        fadeOut: 200,
        maxWidth: '300px',
        defaultPosition: 'right'
      });
    }
  }

  function boot() {
    bindPlayerToggle();
    bindRangeOutputs();
    bindCheckboxToggles();
    bindDeleteConfirmations();
    bindTooltips();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
