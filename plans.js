/**
 * plans.js - Free limits and Corporate, on plans.html (GET account_plan; server rules in includes/plans.php).
 */
'use strict';

const byId = (id) => document.getElementById(id);
const showEl = (id, on) => byId(id).classList.toggle('hide', !on);

function setText(selector, value) {
  document.querySelectorAll(selector).forEach((node) => { node.textContent = String(value); });
}

function longDate(date) {
  return new Date(`${date}T00:00:00`).toLocaleDateString('en-AU', { day: 'numeric', month: 'long', year: 'numeric' });
}

function renderMine(a, plan) {
  if (!a) return;
  const parts = [];
  if (a.has_pass) parts.push(`You have Corporate until ${longDate(a.pass_until)}, with ${a.pass_running || 0} of ${plan.pass_calendars || 50} calendars running.`);
  byId('planMine').textContent = parts.join(' ');
  showEl('planMine', parts.length > 0);
}

function renderPlans(plan) {
  setText('.js-free-calendars', plan.free_calendars);
  setText('.js-free-days', plan.free_days);
  setText('.js-paid-days', plan.paid_days);
  setText('.js-hub-calendars', plan.hub_calendars);
  setText('.js-grace-days', plan.grace_days ?? 30);
  setText('.js-free-hubs', plan.free_hubs || 1);
  setText('.js-pass-hubs', plan.pass_hubs || 10);
  setText('.js-pass-calendars', plan.pass_calendars || 50);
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
  byId('planCorpTitle').textContent = plan.corp_title || 'Corporate';
  byId('planCorpPrice').textContent = plan.corp_price || 'Contact us';
  const email = plan.contact_email || 'admin@whenrufree.net';
  const contact = byId('contactCorporate');
  contact.textContent = plan.corp_button || 'Contact us';
  contact.href = plan.contact_url || `mailto:${email}`;
  renderMine(plan.account, plan);
  showEl('planOptions', true);
}

async function initPlansPage() {
  const planRes = await Account.getJson('account_plan');
  const plan = planRes.ok && planRes.data.enabled ? planRes.data : null;
  showEl('planLoading', false);
  if (!plan || Account.inApp()) {
    showEl('planOff', true);
  } else {
    renderPlans(plan);
  }
}

document.addEventListener('DOMContentLoaded', initPlansPage);
