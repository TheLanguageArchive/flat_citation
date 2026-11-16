(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.flatCitation = {
    attach: function (context) {
      once('flat-citation', '.flat-citation-output', context).forEach(function (container) {
        var select = container.querySelector('.flat-citation-format');
        var copy = container.querySelector('.flat-citation-copy');
        var status = container.querySelector('.flat-citation-copy-status');
        if (!select || !copy) return;

        var statusTimer = null;
        var clearStatus = function () {
          if (statusTimer !== null) window.clearTimeout(statusTimer);
          statusTimer = null;
          if (status) status.textContent = '';
        };

        var showSelected = function () {
          container.querySelectorAll('.flat-citation-variant').forEach(function (variant) {
            variant.hidden = variant.getAttribute('data-citation-format') !== select.value;
          });
          clearStatus();
        };

        select.addEventListener('change', showSelected);
        copy.addEventListener('click', function () {
          clearStatus();
          var active = container.querySelector('.flat-citation-variant[data-citation-format="' + select.value + '"]');
          if (!active) return;
          var text = active.getAttribute('data-citation-text') || active.textContent.trim();
          var isStructured = ['bibtex', 'ris', 'csl-json'].indexOf(select.value) !== -1;
          var html = isStructured ? '' : active.innerHTML;
          var copied = function () {
            clearStatus();
            if (status) {
              status.textContent = Drupal.t('Copied');
              statusTimer = window.setTimeout(clearStatus, 3000);
            }
          };
          var failed = function () {
            clearStatus();
            if (status) status.textContent = Drupal.t('Select and copy the citation text.');
          };

          var legacyCopy = function () {
            var previousFocus = document.activeElement;
            var success = false;
            // Older browsers can still copy both representations through the
            // synchronous copy event. Use the already-filtered citation HTML.
            var onCopy = function (event) {
              if (!event.clipboardData) return;
              event.preventDefault();
              event.clipboardData.setData('text/plain', text);
              if (html) event.clipboardData.setData('text/html', html);
            };
            var field = document.createElement('textarea');
            field.value = text;
            field.setAttribute('readonly', 'readonly');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            document.addEventListener('copy', onCopy);
            try {
              success = document.execCommand('copy');
            }
            catch (error) {
              success = false;
            }
            finally {
              document.removeEventListener('copy', onCopy);
              field.remove();
              if (previousFocus && previousFocus.focus) previousFocus.focus();
            }
            return success;
          };

          var plainFallback = function () {
            if (navigator.clipboard && window.isSecureContext && typeof navigator.clipboard.writeText === 'function') {
              try {
                navigator.clipboard.writeText(text).then(copied).catch(failed);
              }
              catch (error) {
                failed();
              }
            }
            else failed();
          };

          var legacyFallback = function () {
            if (legacyCopy()) copied();
            else plainFallback();
          };

          if (navigator.clipboard && window.isSecureContext) {
            try {
              if (html && typeof window.ClipboardItem === 'function' && typeof navigator.clipboard.write === 'function') {
                var item = new window.ClipboardItem({
                  'text/html': new window.Blob([html], { type: 'text/html' }),
                  'text/plain': new window.Blob([text], { type: 'text/plain' })
                });
                navigator.clipboard.write([item]).then(copied).catch(legacyFallback);
                return;
              }
              if (!html && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text).then(copied).catch(legacyFallback);
                return;
              }
            }
            catch (error) {
              legacyFallback();
              return;
            }
          }

          legacyFallback();
        });
        showSelected();
      });
    }
  };
})(Drupal, once);
