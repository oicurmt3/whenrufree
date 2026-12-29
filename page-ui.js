'use strict';

document.querySelectorAll('.faq-question').forEach(function (question) {
  question.addEventListener('click', function () {
    if (question.parentElement) question.parentElement.classList.toggle('open');
  });
});

document.querySelectorAll('.js-back').forEach(function (control) {
  control.addEventListener('click', function (event) {
    event.preventDefault();
    if (window.history.length > 1) window.history.back();
    else window.location.href = 'index.html';
  });
});

(function () {
  // Live limits from Admin > Setup. Text already in the page is the default and stays if this fails.
  var LIVE = [
    ['.js-retention-days', 'retention', 'inactive_days', 3650],
    ['.js-hub-retention-days', 'retention', 'hub_inactive_days', 3650],
    ['.js-max-slots', 'slots', 'max', 1000],
    ['.js-max-options', 'options', 'max', 5],
    ['.js-max-days', 'dates', 'max_range_days', 360],
    ['.js-free-calendars', 'paid', 'free_calendars', 50],
    ['.js-free-days', 'paid', 'free_days', 360],
    ['.js-paid-days', 'paid', 'paid_days', 360],
    ['.js-pass-months', 'paid', 'pass_months', 36],
    ['.js-grace-days', 'paid', 'grace_days', 365],
    ['.js-credit-days', 'paid', 'credit_days', 365],
    ['.js-free-hubs', 'paid', 'free_hubs', 50],
    ['.js-pass-hubs', 'paid', 'pass_hubs', 100],
    ['.js-pass-calendars', 'paid', 'pass_calendars', 500]
  ];
  var LIVE_TEXT = [
    ['.js-price-extra', 'paid', 'extra_price'],
    ['.js-price-pass', 'paid', 'pass_price']
  ];
  // "Plans" links stay hidden while payments are off, and in the Android app (see Account.inApp())
  var ua = navigator.userAgent;
  var inApp = /; wv\)/.test(ua) && !/FBAN|FBAV|FB_IAB|Instagram/.test(ua);
  var selectors = LIVE.map(function (item) { return item[0]; }).concat(LIVE_TEXT.map(function (item) { return item[0]; })).concat('.js-plans-link').join(',');
  if (!document.querySelector(selectors)) return;
  fetch('api.php?action=get_site_config', { method: 'GET', credentials: 'same-origin' })
    .then(function (response) { return response.ok ? response.json() : null; })
    .then(function (data) {
      if (!data || data.status !== 'success') return;
      if (data.features && data.features.paid === true && !inApp) {
        document.querySelectorAll('.js-plans-link').forEach(function (node) { node.classList.remove('hide'); });
      }
      if (!data.config) return;
      LIVE.forEach(function (item) {
        var value = parseInt((data.config[item[1]] || {})[item[2]], 10);
        if (!(value >= 0) || (item[2] !== 'grace_days' && !(value >= 1))) return;
        value = Math.min(value, item[3]);
        document.querySelectorAll(item[0]).forEach(function (node) {
          node.textContent = String(value);
          // <span class="js-free-calendars">3</span> <span data-one="calendar">calendars</span>
          var noun = node.nextElementSibling;
          if (noun && noun.hasAttribute('data-one')) {
            if (!noun.hasAttribute('data-many')) noun.setAttribute('data-many', noun.textContent);
            noun.textContent = value === 1 ? noun.getAttribute('data-one') : noun.getAttribute('data-many');
          }
        });
      });
      LIVE_TEXT.forEach(function (item) {
        var value = String((data.config[item[1]] || {})[item[2]] || '').trim();
        if (!value) return;
        document.querySelectorAll(item[0]).forEach(function (node) { node.textContent = value; });
      });
    })
    .catch(function () { /* keep the default text */ });
})();
