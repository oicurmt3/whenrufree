'use strict';

(function () {
  var copyLink = document.body.getAttribute('data-copy-link') || '';
  var copyCode = document.body.getAttribute('data-copy-code') || '';

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () {
        alert('Copied to clipboard');
      }).catch(function () {
        prompt('Copy this text:', text);
      });
    } else {
      prompt('Copy this text:', text);
    }
  }

  var codeBtn = document.getElementById('posterCopyCodeBtn');
  var linkBtn = document.getElementById('posterCopyLinkBtn');
  var printBtn = document.getElementById('posterPrintBtn');
  if (codeBtn) codeBtn.addEventListener('click', function () { copyText(copyCode); });
  if (linkBtn) linkBtn.addEventListener('click', function () { copyText(copyLink); });
  if (printBtn) printBtn.addEventListener('click', function () { window.print(); });
  window.focus();
})();
