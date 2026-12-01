/**
 * Spare Change control panel actions.
 *
 * Secondary actions (mark received, refund, resend, retry) are buttons, never nested forms — a
 * nested form inside Craft's page form would hand its `action` input to the Save button. Each
 * button names its action and params; this posts them with Craft.sendActionRequest.
 */
(function () {
  'use strict';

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

    button.classList.add('loading');
    button.disabled = true;

    Craft.sendActionRequest('POST', button.getAttribute('data-sc-action'), { data: params })
      .then(function (response) {
        Craft.cp.displaySuccess((response.data && response.data.message) || Craft.t('app', 'Done.'));
        if (button.hasAttribute('data-sc-reload')) {
          setTimeout(function () { window.location.reload(); }, 400);
        }
      })
      .catch(function (error) {
        var message = error && error.response && error.response.data && error.response.data.message;
        Craft.cp.displayError(message || Craft.t('app', 'A server error occurred.'));
      })
      .finally(function () {
        button.classList.remove('loading');
        button.disabled = false;
      });
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-sc-action]');
    if (button) {
      event.preventDefault();
      handle(button);
    }
  });
})();
