'use strict';

const codeInput = document.getElementById('codeInput');
const goBtn = document.getElementById('goBtn');
const goError = document.getElementById('goError');
let linkType = 'calendar';

document.querySelectorAll('.type-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.type-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    linkType = btn.dataset.type || 'calendar';
    codeInput.placeholder = 'code or url';
    goError.textContent = '';
    codeInput.classList.remove('error');
  });
});

function normalizeLinkInput(raw) {
  let str = (raw || '').trim();
  if (!str) return str;
  if (/^https?:\/\//i.test(str)) return str;
  if (/^[a-z0-9.-]+\.[a-z]{2,}([/?#]|$)/i.test(str)) return 'https://' + str;
  return str;
}

function extractCalendarToken(raw) {
  let str = normalizeLinkInput(raw);
  if (!str) return null;

  const tryUrl = str.includes('?c=') || str.includes('calendar.html')
    || str.includes('share.php') || /^https?:\/\//i.test(str);
  if (tryUrl) {
    try {
      const url = new URL(str, window.location.href);
      const token = url.searchParams.get('c');
      if (token) str = token.trim();
    } catch (e) {
      const match = str.match(/[?&]c=([A-Za-z0-9_-]+)/);
      if (match) str = match[1];
    }
  }

  if (/^[A-Za-z0-9_-]{6,64}$/.test(str)) return str;
  return null;
}

function extractHubToken(raw) {
  let str = normalizeLinkInput(raw);
  if (!str) return null;

  const tryUrl = str.includes('?g=') || str.includes('?hub=') || str.includes('hub.html')
    || /^https?:\/\//i.test(str);
  if (tryUrl) {
    try {
      const url = new URL(str, window.location.href);
      const token = url.searchParams.get('g') || url.searchParams.get('hub');
      if (token) str = token.trim();
    } catch (e) {
      let match = str.match(/[?&]g=([A-Za-z0-9_-]+)/);
      if (!match) match = str.match(/[?&]hub=([A-Za-z0-9_-]+)/);
      if (match) str = match[1];
    }
  }

  if (/^[A-Za-z0-9_-]{8,64}$/.test(str)) return str;
  return null;
}

function showGoError(message){
  goError.textContent = message;
  codeInput.classList.add('error');
  codeInput.focus();
}

async function go(){
  goError.textContent = '';
  codeInput.classList.remove('error');

  if(linkType === 'hub'){
    const token = extractHubToken(codeInput.value);
    if(!token){
      goError.textContent = 'Please enter a valid Hub code or link.';
      codeInput.classList.add('error');
      return;
    }
    window.location.href = '../hub.html?g=' + encodeURIComponent(token);
    return;
  }

  const token = extractCalendarToken(codeInput.value);
  if(!token){
    showGoError('Please enter a valid calendar code or link.');
    return;
  }

  goBtn.disabled = true;
  try {
    const url = new URL('../api.php', window.location.href);
    url.searchParams.set('action', 'calendar_meta');
    url.searchParams.set('c', token);
    const resp = await fetch(url.toString(), { credentials: 'same-origin' });
    const data = await resp.json();
    if(Account.handleApiError(data)) return;
    // ACCESS_REQUIRED: a real calendar with an emoji; the calendar page asks for it
    if(data.status !== 'success' && data.code !== 'ACCESS_REQUIRED'){
      showGoError('Please enter a valid calendar code or link.');
      return;
    }
    window.location.href = '../calendar.html?c=' + encodeURIComponent(token);
  } catch(e){
    showGoError('Please enter a valid calendar code or link.');
  } finally {
    goBtn.disabled = false;
  }
}

(function initFromUrl(){
  const params = new URLSearchParams(window.location.search);
  const hubCode = params.get('hub');
  const calCode = params.get('c');
  if(hubCode){
    document.querySelector('[data-type="hub"]')?.click();
    codeInput.value = hubCode;
  } else if(calCode){
    document.querySelector('[data-type="calendar"]')?.click();
    codeInput.value = calCode;
  }
})();

goBtn.addEventListener('click', go);
codeInput.addEventListener('keydown', e => { if(e.key === 'Enter') go(); });
codeInput.addEventListener('input', () => {
  goError.textContent = '';
  codeInput.classList.remove('error');
});

document.addEventListener('DOMContentLoaded', async () => {
  const me = await Account.require();
  Account.renderBadge(me, document.getElementById('accountBadge'));
  codeInput.focus();
});
