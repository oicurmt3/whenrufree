/**
 * plans.js - What can be bought, on plans.html (GET account_plan; server rules in includes/plans.php).
 * Stripe sends buyers back to plans.html?paid=extra|pass|tip. Its payment notice can arrive a few
 * seconds later, so the page checks a few times for the purchase to show up.
 */
'use strict';

const DRAFT_KEY = 'wruf_calendar_draft'; // same as index.js
const PAID_CHECKS = 10;
const PAID_CHECK_MS = 2000;

const byId = (id) => document.getElementById(id);
const showEl = (id, on) => byId(id).classList.toggle('hide', !on);

function setText(selector, value) {
  document.querySelectorAll(selector).forEach((node) => { node.textContent = String(value); });
}

function longDate(date) {
  return new Date(`${date}T00:00:00`).toLocaleDateString('en-AU', { day: 'numeric', month: 'long', year: 'numeric' });
}

/** Points the way back at a half-filled calendar form kept by the create page, if there is one. */
function showDraftLink() {
  let draft = null;
  try { draft = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || 'null'); } catch (e) { draft = null; }
  if (!draft) return;
  const hub = /^[A-Za-z0-9_-]{8,64}$/.test(draft.hub_token || '') ? `&g=${encodeURIComponent(draft.hub_token)}` : '';
  byId('planBackToDraft').href = `index.html?draft=1${hub}`;
  showEl('planBackToDraft', true);
  showEl('planThanks', true);
  if (!byId('planThanksText').textContent) byId('planThanksText').textContent = 'The calendar you were setting up is still here.';
}

function renderMine(a, plan) {
  if (!a) return;
  const parts = [];
  if (a.has_pass) parts.push(`You have a Monthly pass until ${longDate(a.pass_until)}, with ${a.pass_running || 0} of ${plan.pass_calendars || 50} calendars running. Buying another adds ${plan.pass_months || 12} months to that date.`);
  if (a.credits) {
    const useBy = a.credit_expires ? ` ${a.credits === 1 ? 'Use by' : 'Use the next by'} ${longDate(a.credit_expires)}.` : '';
    parts.push(`You have ${a.credits} extra calendar${a.credits === 1 ? '' : 's'} ready to use.${useBy}`);
  }
  byId('planMine').textContent = parts.join(' ');
  showEl('planMine', parts.length > 0);
}

/** Buy buttons go to Stripe; signed out, they open the sign-in panel instead. */
function wireBuy(id, link, me) {
  const btn = byId(id);
  if (link) { btn.href = link; return; }
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    if (me.signed_in) Account.require();
    else Account.showSignIn(me, { dismissible: true });
  });
}

function renderPlans(plan, me) {
  const p = plan.products;
  setText('.js-price-extra', p.extra.price);
  setText('.js-price-pass', p.pass.price);
  setText('.js-free-calendars', plan.free_calendars);
  setText('.js-free-days', plan.free_days);
  setText('.js-paid-days', plan.paid_days);
  setText('.js-hub-calendars', plan.hub_calendars);
  setText('.js-pass-months', plan.pass_months || 12);
  setText('.js-grace-days', plan.grace_days ?? 30);
  setText('.js-credit-days', plan.credit_days || 30);
  setText('.js-free-hubs', plan.free_hubs || 1);
  setText('.js-pass-hubs', plan.pass_hubs || 10);
  setText('.js-pass-calendars', plan.pass_calendars || 50);
  // Bullet points come from Admin > Setup > Payments, with the live numbers already filled in
  const per = document.querySelector('.plan-per');
  if (per && 'pass_per' in plan) {
    per.hidden = !plan.pass_per;
    if (plan.pass_per) per.textContent = plan.pass_per;
  }
  if (plan.points) {
    document.querySelectorAll('.plan-card ul[data-points]').forEach((list) => {
      const points = plan.points[list.dataset.points];
      if (!Array.isArray(points)) return;
      list.replaceChildren(...points.map((text) => {
        const li = document.createElement('li');
        li.textContent = text;
        return li;
      }));
      list.hidden = points.length === 0;
    });
  }
  wireBuy('buyExtra', p.extra.link, me);
  wireBuy('buyPass', p.pass.link, me);
  showEl('planSignInNote', !plan.account);
  if (p.tip) {
    byId('tipLink').href = p.tip.link;
    showEl('planTip', true);
  }
  renderMine(plan.account, plan);
  showEl('planOptions', true);
}

async function fetchPlan() {
  const r = await Account.getJson('account_plan');
  return r.ok && r.data.enabled ? r.data : null;
}

/**
 * Thanks the buyer once the purchase is on their account. What they had before paying isn't known
 * here, so this waits for a pass or an extra calendar to exist at all.
 */
async function showThanks(product, plan) {
  const text = byId('planThanksText');
  showEl('planThanks', true);
  if (product === 'tip') { text.textContent = 'Thank you! Your tip helps keep When RU Free running.'; return; }
  const arrived = (a) => !!a && (product === 'pass' ? a.has_pass : a.credits > 0);
  text.textContent = 'Thank you! Adding it to your account...';
  for (let i = 0; i < PAID_CHECKS && !arrived(plan?.account); i++) {
    await new Promise((done) => setTimeout(done, PAID_CHECK_MS));
    plan = await fetchPlan();
  }
  if (!arrived(plan?.account)) {
    text.textContent = 'Thank you! Your payment is still being confirmed. Check your profile page in a few minutes. '
      + "If nothing has changed by then, email admin@whenrufree.net with the time you paid and we'll fix it.";
    return;
  }
  renderMine(plan.account, plan);
  text.textContent = product === 'pass'
    ? `Thank you! Your Monthly pass runs until ${longDate(plan.account.pass_until)}.`
    : 'Thank you! Your extra calendar is ready to use.';
}

async function initPlansPage() {
  const params = new URLSearchParams(location.search);
  const paid = ['extra', 'pass', 'tip'].includes(params.get('paid')) ? params.get('paid') : null;
  // Drop ?paid= so a reload or a sign-in doesn't thank them again
  if (paid) history.replaceState(null, '', 'plans.html');

  const me = await Account.me();
  const plan = await fetchPlan();
  showEl('planLoading', false);
  if (!plan || Account.inApp()) {
    showEl('planOff', true);
  } else {
    renderPlans(plan, me);
  }
  if (paid && plan) await showThanks(paid, plan);
  if (plan) showDraftLink();
}

document.addEventListener('DOMContentLoaded', initPlansPage);
