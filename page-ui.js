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
  var nodes = document.querySelectorAll('.js-retention-days');
  if (!nodes.length) return;
  fetch('api.php?action=get_site_config', { method: 'GET', credentials: 'same-origin' })
    .then(function (response) { return response.ok ? response.json() : null; })
    .then(function (data) {
      if (!data || data.status !== 'success' || !data.config) return;
      var days = parseInt(data.config.retention && data.config.retention.inactive_days, 10);
      if (!(days >= 1 && days <= 3650)) return;
      for (var i = 0; i < nodes.length; i++) nodes[i].textContent = String(days);
    })
    .catch(function () { /* keep the data-default text */ });
})();
