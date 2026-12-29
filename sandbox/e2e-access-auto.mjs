// Access requests, approval does everything: one press of Approve even right after the
// page opens, one sign-up link for several services, an API key the member shows to
// themselves, a vault invitation, and whatever is missing added once they sign up.
// Uses the fake authentik (mock-authentik.js), LiteLLM and Vaultwarden (mock-services.js).
//
//   node e2e-access-auto.mjs   (it leaves access requests off)
import { composeExec } from './lib.mjs';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const AK = process.env.AUTHENTIK_URL || 'http://localhost:8091';
const SV = process.env.SERVICES_URL || 'http://localhost:8092';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const PAGE = '/custom/onboarding/public/access.php';
const stamp = Date.now();
const short = stamp % 100000;
const tick = (...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args.map(String)], { encoding: 'utf8' }).trim().split('\n').pop();
const ac = (...args) => JSON.parse(tick('access', ...args));
const pu = (...args) => tick('purchase', ...args);
const konst = (name, value) => pu('const', name, value);
const step = (name) => console.log(`\n== ${name}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function control(base, body) {
  return (await fetch(`${base}/control`, body ? { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) } : {})).json();
}
const ak = (body) => control(AK, body);
const sv = (body) => control(SV, body);

async function mails(addr, re) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).filter((m) => re.test(m.Subject));
}
async function mailText(addr, re) {
  for (let i = 0; i < 20; i++) {
    const m = (await mails(addr, re))[0];
    if (m) return (await (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json()).Text;
    await sleep(250);
  }
  throw new Error(`no mail to ${addr} matching ${re}`);
}
/** The vault reminder a step sends to an address, '' if none. */
async function mailsAfter(box, run) {
  const re = /Password vault: .* Confirm/;
  const before = (await mails(box, re)).length;
  const sent = !/none waiting/.test(run());
  for (let i = 0; sent && i < 20; i++) {
    const m = await mails(box, re);
    if (m.length > before) return (await (await fetch(`${MAIL}/api/v1/message/${m[0].ID}`)).json()).Text;
    await sleep(250);
  }
  assert.ok(!sent, 'a reminder was sent');
  return '';
}
const decode = (s) => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'");
const local = (u) => DOLI + u.replace(/^https?:\/\/[^/]+/, '');
async function req(path, form) {
  const r = await fetch(local(path), { method: form ? 'POST' : 'GET', redirect: 'manual', ...(form ? { headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(form) } : {}) });
  return { status: r.status, text: await r.text(), location: r.headers.get('location') };
}
function formWith(html, marker) {
  const f = html.split('<form').slice(1).map((x) => x.split('</form>')[0]).find((x) => x.includes(marker));
  assert.ok(f, `a form with ${marker}`);
  return Object.fromEntries([...f.matchAll(/<input type="hidden" name="([^"]+)" value="([^"]*)"/g)].map((m) => [m[1], decode(m[2])]));
}
const newService = (ref, label, targets) => {
  const r = ac('save', JSON.stringify({ ref, label, mode: 'request', approvals_needed: 1, approver_roles: 'crafting-boss', requires: '["membership"]', active: 1, targets: JSON.stringify(targets) }));
  assert.equal(r.ok, true, r.error);
  return r.id;
};
const statuses = (member) => Object.fromEntries(ac('grants', member).map((g) => [g.target, g.status]));

const mine = [];
const saved = {};
const NAMES = ['ONBOARDING_SECURITY_EMAIL', 'ONBOARDING_PURCHASE_MIN_SECONDS', 'ONBOARDING_LITELLM_URL', 'ONBOARDING_LITELLM_KEY', 'ONBOARDING_LITELLM_TEAM', 'ONBOARDING_VAULTWARDEN_URL', 'ONBOARDING_VAULTWARDEN_CLIENT_ID', 'ONBOARDING_VAULTWARDEN_KEY', 'ONBOARDING_DISCORD_CHANNEL'];
for (const k of NAMES) saved[k] = tick('discord', 'const', k);
try {
  step('settings, a member with no account, and an approver');
  await ak({ reset: true });
  await sv({ reset: true });
  const set = {
    ONBOARDING_ACCESS: '1', ONBOARDING_AUTHENTIK_URL: 'http://authentik:9000', ONBOARDING_AUTHENTIK_TOKEN: 'sandbox-authentik-token', ONBOARDING_AUTHENTIK_GROUPS: '',
    ONBOARDING_LITELLM_URL: 'http://services:9100', ONBOARDING_LITELLM_KEY: 'sandbox-litellm-key', ONBOARDING_LITELLM_TEAM: 'sandbox-team',
    ONBOARDING_VAULTWARDEN_URL: 'http://services:9100', ONBOARDING_VAULTWARDEN_CLIENT_ID: 'organization.sandbox', ONBOARDING_VAULTWARDEN_KEY: 'sandbox-vault-key',
    ONBOARDING_PURCHASE_MIN_SECONDS: '2', ONBOARDING_DISCORD_CHANNEL: '', ONBOARDING_SECURITY_EMAIL: `aa-boss-${stamp}@example.org`,
  };
  for (const [k, v] of Object.entries(set)) konst(k, v);
  const email = `aa-will-${stamp}@example.org`;
  const boss = set.ONBOARDING_SECURITY_EMAIL;
  pu('member', boss, `AAB${short}`, 'Boss', `Approver${stamp}`);
  const will = pu('member', email, `AAW${short}`, 'Will', `Member${stamp}`);
  assert.equal(ac('litellmtest').ok, true);
  assert.equal(ac('vaultwardentest').ok, true);
  const llm = newService(`aa-llm-${short}`, 'AI gateway', [{ type: 'authentik', group: 'cgw-litellm' }, { type: 'litellm', key: 'member' }]);
  const vault = newService(`aa-vault-${short}`, 'Password vault', [{ type: 'authentik', group: 'cgw-vaultwarden' }, { type: 'vaultwarden', org: 'cgw' }]);
  mine.push(llm, vault);
  // Nobody holds the approver role, so the security owner (the boss) decides.
  const approveLink = (r) => ac('approverlink', r.rowid, boss, 'approve');

  step('Approve pressed the moment the page opens: the page holds it and sends it once');
  for (const s of [vault, llm]) assert.equal(ac('submit', will, s, 'Please').ok, true);
  const requests = ac('requests', will);
  const first = requests.find((r) => Number(r.fk_service) === Number(vault));
  const second = requests.find((r) => Number(r.fk_service) === Number(llm));
  assert.deepEqual(ac('approvers', `aa-llm-${short}`, email), [boss]);
  let page = await req(approveLink(first));
  const script = page.text.match(/<script>([\s\S]*?)<\/script>/)[1];
  const handlers = {};
  const timers = [];
  let clock = 1000;
  vm.runInNewContext(script, { Date: { now: () => clock }, document: { addEventListener: (n, f) => (handlers[n] = f) }, window: { addEventListener: () => {} }, setTimeout: (f, ms) => timers.push([f, ms]), location: {} });
  const button = {};
  let sent = 0;
  const theForm = { dataset: {}, querySelector: () => button, submit: () => sent++ };
  let stopped = 0;
  const press = () => handlers.submit({ target: theForm, preventDefault: () => stopped++ });
  clock += 300;
  press();
  press();
  assert.equal(stopped, 2, 'held, and the second press ignored');
  assert.equal(button.disabled, true);
  assert.equal(timers.length, 1);
  assert.ok(timers[0][1] >= 1700 && timers[0][1] <= 1800, `sent after the rest of the 2 seconds (${timers[0][1]})`);
  timers[0][0]();
  assert.equal(sent, 1);
  await sleep(2100);
  let done = await req(PAGE, formWith(page.text, 'name="t"'));
  assert.match(done.location, /res=approved/);

  step('the second approval gives out the same sign-up link');
  page = await req(approveLink(second));
  await sleep(2100);
  done = await req(PAGE, formWith(page.text, 'name="t"'));
  assert.match(done.location, /res=approved/);
  const linkIn = (t) => t.match(/https?:\/\/\S+itoken=\S+/)[0];
  const mail1 = await mailText(email, new RegExp(`${first.ref}: approved`));
  const mail2 = await mailText(email, new RegExp(`${second.ref}: approved`));
  assert.equal(linkIn(mail1), linkIn(mail2), 'one link, whichever email they open');
  assert.equal((await ak()).invitations.length, 1);
  assert.match(mail1.replace(/\s+/g, ' '), /Use single sign-on/);
  for (const t of [mail1, mail2, (await req(ac('memberlink', will))).text]) assert.match(t.replace(/\s+/g, ' '), /ready within 15 minutes of signing up/);
  assert.match(mail2, /API key: show it to yourself/);
  let out = await sv();
  assert.equal(out.vault[email], undefined, 'the vault waits until there is an account to open it with');
  assert.deepEqual(out.keys.map((k) => [k.key_alias, k.team_id]), [[`member-${will}`, 'sandbox-team']]);
  assert.ok(!mail2.includes(out.keys[0].key), 'the key is not in the email');
  assert.deepEqual(statuses(will), { 'authentik:cgw-vaultwarden': 'invited', 'vaultwarden:cgw': 'invited', 'authentik:cgw-litellm': 'invited', 'litellm:member': 'active' });

  step('the member shows themselves the key, before having an account; a new one replaces it');
  const memberLink = mail2.match(/https?:\/\/\S+access\.php\?m=\S+/)[0];
  page = await req(memberLink);
  await sleep(2100);
  const show = async (html) => {
    const r = await req(PAGE, formWith(html, 'name="do" value="key"'));
    assert.equal(r.status, 200);
    assert.match(r.text, /this is the only time it is shown/);
    for (const id of ['showkey', 'copykey']) assert.ok(r.text.includes(`id="${id}"`), id);
    return r.text.match(/data-api-key value="([^"]+)"/)[1];
  };
  const key1 = await show(page.text);
  assert.equal((await sv()).keys[0].key, key1, 'the key shown is the one that works');
  const key2 = await show(page.text);
  out = await sv();
  assert.notEqual(key1, key2);
  assert.deepEqual(out.keys.map((k) => k.key), [key2], 'still one key');
  assert.ok(!JSON.stringify(ac('log', will)).includes('sk-'), 'no key in the log');
  const signup = await req(PAGE, formWith(page.text, 'name="do" value="signup"'));
  assert.equal(signup.location, linkIn(mail1), 'Create your account goes to the same link');

  step('nobody else can show a key: not another member, not without the service');
  const eve = pu('member', `aa-eve-${stamp}@example.org`, `AAE${short}`, 'Eve', `Other${stamp}`);
  const evePage = await req(ac('memberlink', eve));
  assert.ok(!evePage.text.includes('value="key"'));
  await sleep(2100);
  const forged = await req(PAGE, { ...formWith(evePage.text, `name="service" value="${llm}"`), do: 'key', service: String(llm) });
  assert.ok(!forged.text.includes('data-api-key'));
  assert.equal((await sv()).keys.length, 1);

  step('they sign up: the group the link did not carry is added, and one email says so');
  assert.match(ac('settle'), /0 done/, 'no account yet: nothing happens');
  await ak({ enroll: { invitation: (await ak()).invitations[0].pk, username: `will${short}` } });
  assert.deepEqual((await ak()).groups['cgw-litellm'], [], 'the link carried the vault only');
  assert.match(ac('settle'), /1 done/);
  const groups = (await ak()).groups;
  assert.deepEqual(groups['cgw-litellm'], [`will${short}`]);
  assert.deepEqual(groups['cgw-vaultwarden'], [`will${short}`]);
  assert.ok(Object.values(statuses(will)).every((s) => s === 'active'), JSON.stringify(statuses(will)));
  assert.match(await mailText(email, /Your account is ready/), /AI gateway/);
  assert.equal((await sv()).vault[email], 'invited', 'now the vault invites them');
  assert.match(ac('settle'), /0 done/);
  assert.equal((await mails(email, /Your account is ready/)).length, 1, 'told once');
  assert.equal((await sv()).keys[0].key, key2, 'their key was left alone');

  step('taken away: the key is deleted and the vault revoked; given back again');
  for (const s of [llm, vault]) assert.equal(ac('revoke', will, s, 'pause', 'lapse').ok, true);
  out = await sv();
  assert.equal(out.keys.length, 0);
  assert.equal(out.vault[email], 'revoked');
  for (const s of [llm, vault]) assert.equal(ac('grant', will, s).ok, true);
  out = await sv();
  assert.equal(out.keys.length, 1);
  assert.equal(out.vault[email], 'invited');

  step('LiteLLM down: kept as an error and tried again');
  assert.equal(ac('revoke', will, llm, 'pause', 'lapse').ok, true);
  await sv({ fail: { status: 503, times: 1 } });
  assert.equal(ac('grant', will, llm).ok, false);
  assert.match(ac('log', will)[0].detail, /LiteLLM answered 503.*will try again/);
  assert.match(ac('retry'), /[1-9]\d* fixed/);
  assert.equal(statuses(will)['litellm:member'], 'active');
  step('the vault helper: makes its account, waits for its one Confirm, then lets members in by itself');
  await sv({ reset: true });
  const invite = (org, token) => `http://services:9100/#/accept-organization/?organizationId=${org}&organizationUserId=33333333-3333-4333-8333-333333333333&email=vaulthelper%40example.org&organizationName=Members&token=${token}`;
  const ORG = '11111111-1111-4111-8111-111111111111';
  assert.match(ac('helperjoin', 'http://services:9100/#/login'), /not an invitation link/);
  assert.match(ac('helperjoin', invite(ORG, 'sandbox-invite').replace('services:9100', 'elsewhere')), /not from/);
  konst('ONBOARDING_VAULTWARDEN_CLIENT_ID', `organization.${ORG}`);
  assert.match(ac('helperjoin', invite(ORG, 'sandbox-invite')), /main organization/);
  konst('ONBOARDING_VAULTWARDEN_CLIENT_ID', '');
  assert.match(ac('helperjoin', invite(ORG, 'wrong')), /not made/);
  assert.equal(ac('helperjoin', invite(ORG, 'sandbox-invite')), '');
  assert.equal(ac('helpersealed'), true, 'its keys are encrypted in the database');
  assert.match(ac('vaultwardentest').lines[0], /not confirmed yet/);
  await sv({ member: { email: 'vaulthelper@example.org', status: 2 } });
  const helper = ac('helperstatus');
  assert.equal(helper.ok, true, helper.error);
  assert.deepEqual(Object.values(helper.collections), ['Wifi and doors']);
  const member = async (e) => (await sv()).members.find((m) => m.email === e);
  assert.equal(ac('grant', will, vault).ok, true);
  let inVault = await member(email);
  assert.deepEqual([inVault.status, inVault.type, inVault.collections.length, inVault.collections[0].readOnly], [0, 2, 1, true]);
  assert.match(ac('confirmvault'), /0 confirmed$/, 'not before they accept');
  await sv({ member: { email, accepted: true } });
  await sv({ fail: { status: 503, times: 1 } });
  assert.match(ac('confirmvault'), /0 confirmed, not reachable/);
  assert.match(ac('confirmvault'), /1 confirmed$/);
  inVault = await member(email);
  assert.equal(inVault.canRead, true, 'they hold the key that opens the shared passwords');
  assert.match(JSON.stringify(ac('log', will)), /can now see the shared passwords/);
  assert.match(ac('confirmvault'), /0 confirmed$/);
  assert.equal(ac('revoke', will, vault, 'pause', 'lapse').ok, true);
  assert.equal((await member(email)).status, -1);
  assert.match(ac('confirmvault'), /0 confirmed$/);
  assert.equal(ac('grant', will, vault).ok, true);
  assert.equal((await member(email)).status, 2, 'back without a new invitation');

  step('Finance and Admin in the main vault: asked for one by one, only by someone who has the vault');
  konst('ONBOARDING_VAULTWARDEN_CLIENT_ID', 'organization.sandbox');
  const secret = (name, requires) => {
    const r = ac('save', JSON.stringify({ ref: `aa-${name.toLowerCase()}-${short}`, label: `${name} passwords`, mode: 'request', approvals_needed: 1, approver_roles: 'crafting-boss', requires: JSON.stringify(requires), active: 1, targets: JSON.stringify([{ type: 'vaultgroup', group: name }]) }));
    return r;
  };
  assert.match(secret('Finance', ['service:no-such-one']).error, /no other service/);
  const needs = ['membership', `service:aa-vault-${short}`];
  const finance = secret('Finance', needs).id;
  const admin = secret('Admin', needs).id;
  mine.push(finance, admin);
  assert.match(ac('submit', eve, finance, 'Please').message, /You need Password vault first/);
  const ask = async (member, service) => {
    assert.equal(ac('submit', member, service, 'Doing the books').ok, true);
    const r = ac('requests', member).find((x) => Number(x.fk_service) === Number(service));
    page = await req(approveLink(r));
    await sleep(2100);
    done = await req(PAGE, formWith(page.text, 'name="t"'));
    assert.match(done.location, /res=approved/);
    return (await req(done.location)).text;
  };
  konst('ONBOARDING_SECURITY_EMAIL', boss);
  assert.ok(!(await mailsAfter(boss, () => ac('remindvault'))).includes(email), 'the helper confirms in its own vault: no reminder');
  assert.match(await ask(will, finance), /press Confirm for them here: <a href="http:\/\/services:9100\/#\/organizations\/sandbox\/members"/, 'the approver gets a link for the one step left');
  assert.deepEqual((await sv()).groups, { 'dolibarr-finance': { name: 'Finance', members: [`dolibarr-m${will}`] } }, 'Finance only, not Admin');
  assert.match(await mailText(email, /approved/), /Finance passwords: if the vault emails you/);
  step('the daily reminder to press Confirm, until it is marked done');
  let nag = await mailsAfter(boss, () => ac('remindvault'));
  assert.ok(nag.includes(email) && nag.includes('/#/organizations/sandbox/members'), 'names them, with the vault link');
  assert.ok((await mailsAfter(boss, () => ac('remindvault'))).includes(email), 'again the next day');
  const doneLink = nag.match(new RegExp(`\\S+access\\.php\\?v=${will}&\\S+`))[0];
  assert.equal((await req(doneLink.replace(`v=${will}`, `v=${eve}`))).status, 403, 'only for that person');
  page = await req(doneLink);
  assert.match(page.text, /I've confirmed them/);
  assert.ok((await mailsAfter(boss, () => ac('remindvault'))).includes(email), 'opening the link alone changes nothing');
  await sleep(2100);
  done = await req(PAGE, formWith(page.text, 'name="t"'));
  assert.match((await req(done.location)).text, /marked as confirmed/);
  assert.ok(!(await mailsAfter(boss, () => ac('remindvault'))).includes(email), 'then never again');
  assert.ok(!/press Confirm/.test(await ask(will, admin)), 'not said again');
  assert.equal(ac('grant', eve, finance).ok, true);
  let g = (await sv()).groups;
  assert.deepEqual(g['dolibarr-finance'].members, [`dolibarr-m${will}`, `dolibarr-m${eve}`], 'the one before stays in');
  await sv({ fail: { status: 503, times: 1 } });
  assert.equal(ac('revoke', will, finance, 'remove', 'admin').ok, false);
  assert.equal(ac('revoke', will, finance, 'remove', 'admin').ok, true);
  g = (await sv()).groups;
  assert.deepEqual([g['dolibarr-finance'].members, g['dolibarr-admin'].members], [[`dolibarr-m${eve}`], [`dolibarr-m${will}`]], 'only Finance is taken away');
  assert.equal((await sv()).vault[email], 'invited', 'they stay in the main vault');
  // Eve never had the vault, so the nightly check (e2e-access-requests.mjs) would warn them.
  assert.equal(ac('revoke', eve, finance, 'remove', 'admin').ok, true);
  assert.deepEqual((await sv()).groups['dolibarr-finance'].members, []);
  console.log('\nAll access automation checks passed.');
} finally {
  for (const id of mine) ac('save', JSON.stringify({ ...ac('services').find((s) => Number(s.rowid) === Number(id)), active: 0 }), id);
  for (const [k, v] of Object.entries(saved)) konst(k, v);
  ac('helperforget');
  konst('ONBOARDING_ACCESS', '0');
}
