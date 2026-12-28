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
    ['.js-max-days', 'dates', 'max_range_days', 360]
  ];
  if (!document.querySelector(LIVE.map(function (item) { return item[0]; }).join(','))) return;
  fetch('api.php?action=get_site_config', { method: 'GET', credentials: 'same-origin' })
    .then(function (response) { return response.ok ? response.json() : null; })
    .then(function (data) {
      if (!data || data.status !== 'success' || !data.config) return;
      LIVE.forEach(function (item) {
        var value = parseInt((data.config[item[1]] || {})[item[2]], 10);
        if (!(value >= 1)) return;
        value = Math.min(value, item[3]);
        document.querySelectorAll(item[0]).forEach(function (node) { node.textContent = String(value); });
      });
    })
    .catch(function () { /* keep the default text */ });
})();
