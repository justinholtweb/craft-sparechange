/**
 * Spare Change — front-end progressive enhancement.
 *
 * Nothing here creates a donation or decides whether one is paid. The form works without this
 * file (Stripe Checkout and PayPal are plain redirects); this adds live totals and fee maths,
 * shows only the gateways that fit the chosen frequency, mounts Stripe's Payment Element when the
 * site uses it, and polls the thank-you page while a payment confirms.
 */
(function () {
  'use strict';

  function qs(root, selector) { return root.querySelector(selector); }
  function qsa(root, selector) { return Array.prototype.slice.call(root.querySelectorAll(selector)); }

  function toMinor(value, exponent) {
    var clean = String(value || '').replace(/[,\s]/g, '');
    if (!/^\d+(\.\d*)?$/.test(clean)) { return 0; }
    var parts = clean.split('.');
    var fraction = (parts[1] || '').padEnd(exponent, '0').slice(0, exponent);
    return parseInt(parts[0] + fraction, 10) || 0;
  }

  function format(minor, currency, exponent) {
    try {
      return new Intl.NumberFormat(document.documentElement.lang || undefined, {
        style: 'currency', currency: currency, minimumFractionDigits: exponent, maximumFractionDigits: exponent
      }).format(minor / Math.pow(10, exponent));
    } catch (e) {
      return currency + ' ' + (minor / Math.pow(10, exponent)).toFixed(exponent);
    }
  }

  // The same integer gross-up as the server (helpers\Money::grossUpFee). The server recomputes
  // it; this is only what the donor sees before pressing Give.
  function grossUpFee(amount, bp, fixed) {
    if (amount <= 0 || (bp <= 0 && fixed <= 0)) { return 0; }
    var total = Math.ceil(((amount + fixed) * 10000) / (10000 - bp));
    return Math.max(0, total - amount);
  }

  function loadStripe() {
    if (window.Stripe) { return Promise.resolve(window.Stripe); }
    return new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = 'https://js.stripe.com/v3/';
      script.onload = function () { resolve(window.Stripe); };
      script.onerror = reject;
      document.head.appendChild(script);
    });
  }

  function mountPaymentElement(container, publishableKey, clientSecret, returnUrl, button, errorBox, failedText) {
    return loadStripe().then(function (StripeCtor) {
      var stripe = StripeCtor(publishableKey);
      var elements = stripe.elements({ clientSecret: clientSecret });
      elements.create('payment').mount(container);
      container.hidden = false;
      button.hidden = false;
      // The details step just disappeared from under the keyboard: move focus to what replaced it.
      container.focus();
      button.addEventListener('click', function () {
        button.disabled = true;
        stripe.confirmPayment({ elements: elements, confirmParams: { return_url: returnUrl } }).then(function (result) {
          if (result.error) {
            errorBox.textContent = result.error.message || failedText;
            errorBox.hidden = false;
            button.disabled = false;
          }
        });
      });
    });
  }

  function enhanceForm(form) {
    var config = {};
    try { config = JSON.parse(form.getAttribute('data-sc-config') || '{}'); } catch (e) { config = {}; }
    var exponent = config.exponent == null ? 2 : config.exponent;
    var custom = qs(form, '[name="customAmount"]');
    var radios = qsa(form, '[name="amount"]');
    var totalBox = qs(form, '[data-sc-total]');
    var feeBox = qs(form, '[data-sc-fee]');
    var errorBox = qs(form, '[data-sc-error]');
    var submit = qs(form, '[type="submit"]');
    var messages = config.messages || {};
    var tributeToggle = qs(form, '[data-sc-tribute-toggle]');

    // After a failed post, the summary of what to fix is where focus belongs.
    var summary = qs(form, '[data-sc-error-summary]');
    if (summary) { summary.focus(); }

    function value(name) {
      var checked = qs(form, '[name="' + name + '"]:checked');
      if (checked) { return checked.value; }
      var field = qs(form, 'select[name="' + name + '"], input[type="hidden"][name="' + name + '"]');
      return field ? field.value : '';
    }

    function currentAmount() {
      if (custom && custom.value.trim() !== '') { return toMinor(custom.value, exponent); }
      return toMinor(value('amount'), exponent);
    }

    function update() {
      var currency = value('currency') || config.currency || 'USD';
      var gateway = value('gateway');
      var frequency = value('frequency') || 'once';
      var amount = currentAmount();
      var coverField = qs(form, '[name="coverFees"]');
      var cover = config.feeRecovery === 'always' || (coverField && coverField.checked);
      var rate = (config.feeRates || {})[gateway] || [0, 0];
      var fee = cover ? grossUpFee(amount, rate[0], rate[1]) : 0;

      if (feeBox) { feeBox.textContent = fee > 0 ? format(fee, currency, exponent) : ''; }
      if (totalBox) {
        var suffix = frequency !== 'once' && config.frequencyLabels ? ' · ' + (config.frequencyLabels[frequency] || '') : '';
        totalBox.textContent = amount > 0 ? format(amount + fee, currency, exponent) + suffix : '—';
      }

      // Only gateways that can take a recurring gift while the gift recurs.
      qsa(form, '[data-sc-gateway]').forEach(function (option) {
        var ok = frequency === 'once' || (config.recurringGateways || []).indexOf(option.getAttribute('data-sc-gateway')) !== -1;
        option.hidden = !ok;
        var input = qs(option, 'input');
        if (input) {
          input.disabled = !ok;
          if (!ok && input.checked) { input.checked = false; }
        }
      });

      var tribute = qs(form, '[data-sc-tribute-fields]');
      if (tribute && tributeToggle) {
        tribute.hidden = !tributeToggle.checked;
        tributeToggle.setAttribute('aria-expanded', tributeToggle.checked ? 'true' : 'false');
      }

      var giftAid = qs(form, '[data-sc-gift-aid]');
      if (giftAid) { giftAid.hidden = currency !== 'GBP'; }

      if (config.commerce) {
        var target = qs(form, '[name="options[donationAmount]"]');
        if (target && amount > 0) { target.value = (amount / Math.pow(10, exponent)).toFixed(exponent); }
      }
    }

    radios.forEach(function (radio) {
      radio.addEventListener('change', function () { if (custom) { custom.value = ''; } update(); });
    });

    if (custom) {
      custom.addEventListener('input', function () {
        if (custom.value.trim() !== '') { radios.forEach(function (r) { r.checked = false; }); }
        update();
      });
    }

    form.addEventListener('change', update);
    update();

    if (config.commerce) { return; }

    form.addEventListener('submit', function (event) {
      var stripe = config.stripe || {};
      if (value('gateway') !== 'stripe' || stripe.mode !== 'elements' || !stripe.publishableKey) { return; }

      event.preventDefault();
      if (errorBox) { errorBox.hidden = true; }
      submit.disabled = true;

      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
        credentials: 'same-origin'
      }).then(function (response) { return response.json(); }).then(function (data) {
        if (!data.success) {
          var problems = Object.keys(data.errors || {}).map(function (k) { return data.errors[k]; });
          if (errorBox) { errorBox.textContent = problems.join(' ') || messages.check || ''; errorBox.hidden = false; }
          submit.disabled = false;
          return null;
        }
        if (data.redirect) { window.location.href = data.redirect; return null; }
        qsa(form, '[data-sc-step="details"]').forEach(function (el) { el.hidden = true; });
        submit.hidden = true;
        return mountPaymentElement(qs(form, '[data-sc-payment-element]'), stripe.publishableKey, data.clientSecret, data.returnUrl, qs(form, '[data-sc-confirm]'), errorBox, messages.failed || '');
      }).catch(function () {
        if (errorBox) { errorBox.textContent = messages.error || ''; errorBox.hidden = false; }
        submit.disabled = false;
      });
    });
  }

  function pollStatus(box) {
    var url = box.getAttribute('data-sc-status');
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.paid || data.status === 'failed') { clearInterval(timer); window.location.reload(); }
        })
        .catch(function () {});
      if (tries > 40) {
        clearInterval(timer);
        var slow = box.getAttribute('data-sc-slow');
        if (slow) { box.textContent = slow; }
      }
    }, 3000);
  }

  function enhancePayPage(box) {
    mountPaymentElement(
      qs(box, '[data-sc-payment-element]'),
      box.getAttribute('data-sc-key'),
      box.getAttribute('data-sc-secret'),
      box.getAttribute('data-sc-return'),
      qs(box, '[data-sc-confirm]'),
      qs(box, '[data-sc-error]'),
      box.getAttribute('data-sc-failed') || ''
    );
  }

  function init() {
    qsa(document, 'form[data-sc-form]').forEach(enhanceForm);
    qsa(document, '[data-sc-status]').forEach(pollStatus);
    qsa(document, '[data-sc-pay]').forEach(enhancePayPage);
    qsa(document, '[data-sc-print]').forEach(function (button) {
      button.addEventListener('click', function () { window.print(); });
    });
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
