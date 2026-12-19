/**
 * Spare Change control panel actions.
 *
 * Secondary actions (mark received, refund, resend, retry) are buttons, never nested forms. Each
 * names the endpoint it posts to (`data-sc-action`, a full CP URL) and its params; the server
 * answers with JSON. Craft 6's CP is an Inertia app without the old `Craft.*` helpers, so this
 * uses fetch() with the XSRF cookie and shows its own notice. Every user-facing string comes from
 * the server, already translated.
 */
(function () {
  'use strict';

  function xsrfToken() {
    var match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
  }

  // Two live regions made once, empty, when the page loads: a screen reader announces text put
  // into a region it already knows about, but often misses a region that arrives already filled.
  var regions = {};
  function region(isError) {
    var key = isError ? 'error' : 'status';
    if (!regions[key]) {
      var el = document.createElement('div');
      el.className = 'sc-notice-region';
      el.setAttribute('role', isError ? 'alert' : 'status');
      document.body.appendChild(el);
      regions[key] = el;
    }
    return regions[key];
  }

  function notice(message, isError, dismissLabel) {
    var el = document.createElement('div');
    el.className = 'sc-notice' + (isError ? ' sc-notice--error' : '');
    el.textContent = message;
    region(isError).appendChild(el);
    if (isError) {
      // Errors stay until dismissed, so nobody has to read them against a clock.
      var close = document.createElement('button');
      close.type = 'button';
      close.textContent = '×';
      close.setAttribute('aria-label', dismissLabel || 'Dismiss');
      close.addEventListener('click', function () { el.remove(); });
      el.appendChild(close);
      return;
    }
    setTimeout(function () { el.classList.add('sc-notice--leaving'); }, 5000);
    setTimeout(function () { el.remove(); }, 5500);
  }

  document.addEventListener('DOMContentLoaded', function () { region(false); region(true); });

  function handle(button) {
    var confirmText = button.getAttribute('data-sc-confirm');
    var promptText = button.getAttribute('data-sc-prompt');
    var params = {};

    try { params = JSON.parse(button.getAttribute('data-sc-params') || '{}'); } catch (e) { params = {}; }

    if (confirmText && !window.confirm(confirmText)) { return; }

    if (promptText) {
      var answer = window.prompt(promptText, button.getAttribute('data-sc-prompt-default') || '');
      if (answer === null) { return; }
      params[button.getAttribute('data-sc-prompt-param') || 'value'] = answer;
    }

    button.classList.add('sc-loading');
    button.disabled = true;

    fetch(button.getAttribute('data-sc-action'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken()
      },
      body: JSON.stringify(params)
    })
      .then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          var message = (data && (data.message || (data.flash && data.flash.message))) || '';

          if (!response.ok) {
            notice(message || button.getAttribute('data-sc-error') || 'Error', true);
            return;
          }

          notice(message || button.getAttribute('data-sc-done') || 'OK', false);

          if (button.hasAttribute('data-sc-reload')) {
            setTimeout(function () { window.location.reload(); }, 400);
          }
        });
      })
      .catch(function () {
        notice(button.getAttribute('data-sc-error') || 'Error', true);
      })
      .finally(function () {
        button.classList.remove('sc-loading');
        button.disabled = false;
      });
  }

  // Capture phase, so nothing in the CP's own handlers gets the click first.
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-sc-action]');
    if (button) {
      event.preventDefault();
      event.stopImmediatePropagation();
      handle(button);
    }
  }, true);
})();
