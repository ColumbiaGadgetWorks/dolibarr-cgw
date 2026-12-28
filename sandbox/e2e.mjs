// End-to-end test against the sandbox stack. Plays the part of the website
// Worker, walks one person from signup to paying member, then through a
// cancelled plan, reminders, lapse and rejoining.
//
//   docker compose up -d db dolibarr givebutter mail   (with MOCK_WEBHOOK_URL
//       pointing straight at Dolibarr, see .github/workflows/test.yml)
//   node e2e.mjs
import { composeExec } from './lib.mjs';
import { readFileSync } from 'node:fs';
import { deflateSync, crc32 } from 'node:zlib';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const email = `e2e-${Date.now()}@example.test`;

// Apache closes an idle keep-alive connection after 5 seconds. When a step spends
// longer than that in docker exec, the next request can go out on a connection
// that is closing and never reach Dolibarr; send it once more on a fresh one.
async function post(url, init) {
  try {
    return await fetch(url, init);
  } catch (e) {
    if (e.cause?.code !== 'UND_ERR_SOCKET') throw e;
    return fetch(url, init);
  }
}

async function api(action, body = {}, key = KEY) {
  const r = await post(`${DOLI}/custom/onboarding/public/api.php?action=${action}`, {
    method: 'POST',
    headers: { 'content-type': 'application/json', 'X-Onboarding-Key': key },
    body: JSON.stringify(body),
  });
  const text = await r.text();
  let json;
  try { json = JSON.parse(text); } catch { throw new Error(`${action}: HTTP ${r.status}, not JSON: ${text.slice(0, 600)}`); }
  return { status: r.status, ...json };
}
const mock = async (path, body = {}) => (await post(`${MOCK}${path}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) })).json();
const tickIn = (input, ...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8', input }).trim();
const tick = (...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const sql = (q) => composeExec(['db', 'mariadb', '-N', '-udolidbuser', '-pdolidbpass', 'dolidb', '-e', q], { encoding: 'utf8' }).trim();
const dumpOf = (who) => JSON.parse(tick('dump', who).split('\n').pop());
const dump = () => dumpOf(email);
async function mailTo(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).map((m) => m.Subject);
}

function png(size = 32) {
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0);
    body.copy(out, 4);
    out.writeUInt32BE(crc32(body), body.length + 4);
    return out;
  };
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(size, 0); ihdr.writeUInt32BE(size, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((size * 3 + 1) * size);
  for (let i = 0; i < raw.length; i++) raw[i] = i % (size * 3 + 1) === 0 ? 0 : Math.floor(Math.random() * 256);
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}

const step = (name) => console.log(`\n== ${name}`);

step('wrong key is refused');
assert.equal((await api('docs', {}, 'nope')).status, 401);

step('documents');
const docs = (await api('docs')).docs;
assert.ok(docs.waiver.version && docs.agreement.version);

step('step 1: details');
assert.equal((await api('start', { firstname: 'Ada', lastname: '', email })).status, 400);
const started = await api('start', { firstname: 'Ada', lastname: 'Tester', email, discord: 'ada#1', notify_events: true, notify_news: false, ip: '203.0.113.9' });
assert.equal(started.ok, true, JSON.stringify(started));
assert.match(started.token, /^[a-f0-9]{48}$/);
assert.equal(started.stage, 'details');
const token = started.token;

step('same email again gets no token');
const again = await api('start', { firstname: 'Eve', lastname: 'Else', email });
assert.equal(again.check_email, true);
assert.equal(again.token, undefined);
// The link already in hand keeps working: every email carries the same one.
assert.equal((await api('status', { token })).ok, true, 'asking again does not break the link');
const fresh = dump();
assert.equal(fresh.applicant.firstname, 'Ada', 'a second signup must not overwrite the first');
assert.equal(fresh.contact_fields.options_discord_handle, 'ada#1');
assert.equal(String(fresh.contact_fields.options_notify_events), '1');

step('resume link arrives by email');
let subjects = await mailTo(email);
assert.ok(subjects.length >= 2, `expected signup emails, got ${JSON.stringify(subjects)}`);
const list = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${email}`)}`)).json();
const body = await (await fetch(`${MAIL}/api/v1/message/${list.messages[0].ID}`)).json();
const t2 = (body.Text.match(/#t=([a-f0-9]{48})/) || [])[1];
assert.ok(t2, 'resume link with token in the email');
assert.equal(t2, token, 'the same link every time, so an older email still works');
const body2 = await (await fetch(`${MAIL}/api/v1/message/${list.messages[list.messages.length - 1].ID}`)).json();
assert.equal((body2.Text.match(/#t=([a-f0-9]{48})/) || [])[1], token, 'the first email too');

step('step 2: paperwork');
const signature = png(48).toString('base64');
assert.equal((await api('sign', { token: t2, doc: 'waiver', name: 'Ada Tester', version: 'old', signature })).status, 409);
assert.equal((await api('sign', { token: t2, doc: 'waiver', name: 'Ada Tester', version: docs.waiver.version })).error, 'signature', 'a drawn signature is required');
assert.equal((await api('sign', { token: t2, doc: 'waiver', name: 'Ada Tester', version: docs.waiver.version, ip: '203.0.113.9', signature })).waiver, true);
assert.equal(dump().member, null, 'only a contact until the paperwork is done');
assert.equal((await api('sign', { token: t2, doc: 'agreement', name: 'Ada Tester', version: docs.agreement.version, ip: '203.0.113.9', signature })).agreement, true);
assert.equal((await api('id', { token: t2, data: Buffer.from('this is definitely not an image, but it is long enough to pass the size check for sure, yes').toString('base64') })).status, 400);
const up = await api('id', { token: t2, data: png().toString('base64') });
assert.equal(up.id, true, JSON.stringify(up));
assert.equal(up.stage, 'payment');
let d = dump();
// The version signed is in the file names.
assert.ok(d.files.includes(`waiver-${docs.waiver.version}.pdf`), `signed PDF missing: ${d.files}`);
assert.ok(d.files.includes(`agreement-${docs.agreement.version}.txt`) && d.files.includes('id.png'), `files: ${d.files}`);
assert.ok(d.contact_fields.options_waiver_date, 'waiver date mirrored onto the contact');
assert.ok(d.files.includes(`waiver-${docs.waiver.version}-signature.png`), `drawn signature missing: ${d.files}`);
assert.equal(d.member.status, -1, 'ready to pay: a non-member (draft member), not yet a member');
assert.equal(d.member.subscriptions, 0);

step('the signed papers and the ID photo are on the member card');
assert.deepEqual(d.member_files.map((f) => f.replace(/\.\w+$/, '')).sort(), ['onboarding-id-photo', `onboarding-signed-agreement-${docs.agreement.version}`, `onboarding-signed-waiver-${docs.waiver.version}`], `member files: ${d.member_files}`);
const agreementCopy = d.member_files.find((f) => f.startsWith('onboarding-signed-agreement'));
tick('memberfiles', email); // anyone left over from an earlier run
assert.equal(tick('memberfiles', email), '0 files copied to member cards', 'copied once, not every day');
tick('memberfiles', email, 'drop', agreementCopy);
assert.ok(!dump().member_files.includes(agreementCopy), 'deleted from the member card stays deleted');
assert.ok(dump().files.some((f) => f.startsWith('agreement-')), 'the original stays');
assert.equal(tick('memberfiles', email, 'forget'), '3 files copied to member cards', 'members from before: copied by the daily job');
assert.equal(dump().member_files.length, 3);

step('a payment from an unknown email stays unmatched');
const strangerEmail = `stranger-${Date.now()}@example.test`;
const stranger = await mock('/control/pay', { email: strangerEmail, amount: 50 });
assert.match(stranger.delivery.status, /unmatched/);

step('a member from before the signup form is matched by name, then by email');
const oldEmail = `old-${Date.now()}@example.test`;
tick('purchase', 'member', oldEmail, '', 'Grace', 'Hopper');
const byName = await mock('/control/pay', { email: `gh-${Date.now()}@elsewhere.test`, amount: 50, first_name: 'Grace', last_name: 'Hopper' });
assert.match(byName.delivery.status, /applied to applicant/, byName.delivery.status);
assert.equal(dumpOf(oldEmail).member.subscriptions, 1);
const twice = await mock('/control/pay', { email: oldEmail, amount: 50, first_name: 'Grace', last_name: 'Hopper' });
assert.match(twice.delivery.status, /already recorded/, twice.delivery.status);
assert.equal(dumpOf(oldEmail).member.subscriptions, 1);
assert.ok(!(await mailTo(oldEmail)).some((s) => /welcome/i.test(s)), 'an existing member gets no welcome email');

step('an unmatched payment matches once the member is added');
tick('purchase', 'member', strangerEmail, '', 'Stan', 'Ger');
assert.equal(tick('retry'), '1');
assert.equal(dumpOf(strangerEmail).member.subscriptions, 1);
step('paying from a partner\'s address: the dues count, and only the member is written to');
{
  const n = Date.now();
  const own = `own-${n}@example.test`;
  const partner = `partner-${n}@example.test`;
  const oid = tick('purchase', 'member', own, '', 'Owen', `Own${n}`);
  const early = await mock('/control/pay', { email: partner, amount: 50, first_name: 'Pat', last_name: 'Ner' });
  assert.match(early.delivery.status, /unmatched/, early.delivery.status);
  sql(`UPDATE llx_adherent_extrafields SET givebutter_email = ' ${partner.toUpperCase()} ' WHERE fk_object = ${oid}`);
  assert.equal(tick('retry'), '1', 'the waiting payment matches once the card has the Givebutter email');
  assert.equal(dumpOf(own).member.subscriptions, 1);
  // On two cards it is anyone's guess: staff assign it.
  const both = `both-${n}@example.test`;
  for (const who of ['One', 'Two']) {
    const id = tick('purchase', 'member', `${who.toLowerCase()}-${n}@example.test`, '', who, `Shared${n}`);
    sql(`UPDATE llx_adherent_extrafields SET givebutter_email = '${both}' WHERE fk_object = ${id}`);
  }
  assert.match((await mock('/control/pay', { email: both, amount: 50, first_name: 'Bo', last_name: 'Th' })).delivery.status, /unmatched/);

  // Signed up with the partner's address, and staff put the member's own on the card later.
  const signup = `signup-${n}@example.test`;
  const mine = `mine-${n}@example.test`;
  const mid = tick('purchase', 'member', signup, '', 'Mick', `Mine${n}`);
  assert.match((await mock('/control/pay', { email: signup, amount: 50 })).delivery.status, /applied/);
  sql(`INSERT INTO llx_socpeople (entity, firstname, lastname, email, statut, datec, fk_user_creat) VALUES (1, 'Mick', 'Mine${n}', '${signup}', 1, NOW(), 1)`);
  sql(`UPDATE llx_onboarding_applicant SET fk_socpeople = (SELECT MAX(rowid) FROM llx_socpeople WHERE email = '${signup}') WHERE fk_adherent = ${mid}`);
  sql(`UPDATE llx_adherent SET email = '${mine}' WHERE rowid = ${mid}`);
  assert.equal(tick('contactemails'), '1', 'the contact that gets the email updates moves too');
  assert.equal(sql(`SELECT c.email FROM llx_socpeople c INNER JOIN llx_onboarding_applicant o ON o.fk_socpeople = c.rowid WHERE o.fk_adherent = ${mid}`), mine);
  assert.equal(tick('contactemails'), '0');
  // That payment was two months ago, and nothing came since.
  sql(`UPDATE llx_onboarding_payment p INNER JOIN llx_onboarding_applicant o ON o.rowid = p.fk_applicant SET p.transacted_at = NOW() - INTERVAL 60 DAY WHERE o.fk_adherent = ${mid}`);
  sql(`UPDATE llx_adherent SET datefin = NOW() - INTERVAL 20 DAY WHERE rowid = ${mid}`);
  tick('dues', 'run');
  assert.ok((await mailTo(mine)).length > 0, 'the dues email goes to the address on the card');
  assert.match((await mock('/control/pay', { email: signup, amount: 50 })).delivery.status, /applied/, 'payments from the old address still match');
  for (const quiet of [partner, both, signup]) assert.deepEqual(await mailTo(quiet), [], `nothing is sent to ${quiet}`);
}

step('PayPal members: reminders like Givebutter members, but only while the PayPal sync is up to date');
const ppEmail = `paypal-${Date.now()}@example.test`;
const ppId = tick('purchase', 'member', ppEmail, '', 'Pay', 'Pal');
tick('paypal', 'setup', ppId);
const paidTo = tick('paypal', 'end', ppId);
tick('paypal', 'fresh', 'off');
tick('dues', 'run');
assert.equal(tick('paypal', 'end', ppId), paidTo, 'the daily job leaves the end date alone');
assert.equal(JSON.parse(tick('dues', 'show', ppId)).state, 'active', 'not judged while the PayPal sync is not running');
tick('paypal', 'fresh', 'on');
tick('dues', 'run');
assert.equal(JSON.parse(tick('dues', 'show', ppId)).state, 'past_due', 'a PayPal payment that did not come is a payment problem');
assert.ok((await mailTo(ppEmail)).some((x) => /dues need attention/i.test(x)), 'and the member gets the reminder');
tick('paypal', 'fresh', 'off');

step('Givebutter dues recorded as a calendar month: no false lapse, the period runs to the next charge');
{
  const dayStr = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
  // Paid 28 days ago; the import recorded the month as ending 26 days ago.
  const bEmail = `bryan-${Date.now()}@example.test`;
  const bId = tick('purchase', 'member', bEmail, '', 'Bry', 'Morr');
  tick('dues', 'import', bId, '28');
  tick('dues', 'payment', bEmail, '28');
  assert.ok(Number(tick('retry')) >= 1, 'the Givebutter payment matches the member');
  let b = JSON.parse(tick('dues', 'show', bId));
  assert.ok(b.end >= dayStr(1) && b.end <= dayStr(4), `end date moved to the day before the next charge: ${b.end}`);
  assert.match(tick('dues', 'run'), /false payment problems cleared/);
  b = JSON.parse(tick('dues', 'show', bId));
  assert.equal(b.state, 'active', 'the false payment problem is cleared');
  assert.ok(!(await mailTo(bEmail)).some((x) => /attention|ended/i.test(x)), 'no reminder or lapse email');

  // The dues then simply run out (nothing cancelled, no payment comes): the job, run
  // every day until just before the grace period ends, sends one reminder for each of
  // days 3, 7 and 14, and never starts over.
  console.log(tick('dues', 'days', '1', '29'));
  assert.equal((await mailTo(bEmail)).filter((x) => /dues need attention/i.test(x)).length, 3, 'three reminders in a month, not one every other day');
  assert.equal(JSON.parse(tick('dues', 'show', bId)).state, 'past_due', 'still a payment problem');

  // A payment matched before this fix, with its short period: the daily job repairs it.
  const cEmail = `cal-${Date.now()}@example.test`;
  const cId = tick('purchase', 'member', cEmail, '', 'Cal', 'Endar');
  tick('dues', 'import', cId, '20');
  tick('dues', 'payment', cEmail, '20', 'matched');
  assert.match(tick('dues', 'run'), /[1-9]\d* dues periods lengthened/);
  const c = JSON.parse(tick('dues', 'show', cId));
  assert.ok(c.end >= dayStr(9) && c.end <= dayStr(12), `repaired end date: ${c.end}`);
  assert.equal(c.state, 'active');
}

step('CGW home page layout: the default reads cleanly, mistakes are named');
assert.match(tickIn(readFileSync(new URL('../home.default.yaml', import.meta.url), 'utf8'), 'home', 'check'), /^8 sections\s*$/);
const badLayout = tickIn('sections:\n  - title: X\n    show: numbers\n    numbers: [active_members, bogus]\n  - title: Y\n    show: list\n    list: nope\n', 'home', 'check');
assert.match(badLayout, /unknown number "bogus"/);
assert.match(badLayout, /"list:" must be one of/);
assert.match(tickIn('sections:\n  - title: X\n     show: attention\n', 'home', 'check'), /Line 3/);

step('module updates: the version on GitHub, and installing a downloaded copy with a backup');
const su = JSON.parse(tick('selfupdate', 'latest'));
assert.equal(su.latest, '9.9.9');
assert.match(su.installed, /^\d+\.\d+\.\d+$/);
assert.match(su.cannot, /cannot write/, 'the sandbox mounts the module read-only, so the button is replaced by the reason');
const inst = JSON.parse(tick('selfupdate', 'install'));
assert.equal(inst.ok, true, inst.message);
assert.equal(inst.installed, '9.9.9');
assert.equal(inst.from, su.installed);
assert.equal(inst.stale_gone, true, 'a file the new version lacks is removed');
assert.ok(inst.backups >= 1, 'the old copy is kept');
assert.equal(inst.bad.ok, false, 'something that is not a zip of the module changes nothing');

// Left for the staff page check in smoke-pages.sh.
assert.match((await mock('/control/pay', { email: `stranger-left-${Date.now()}@example.test`, amount: 50 })).delivery.status, /unmatched/);
step('a donation to another campaign is ignored');
assert.match((await mock('/control/pay', { email, amount: 500, campaign: 'DONATE' })).delivery.status, /ignored/);

step('step 3: dues payment');
const paid = await mock('/control/pay', { email, amount: 50, first_name: 'Ada', last_name: 'Tester' });
assert.match(paid.delivery.status, /applied/, paid.delivery.status);
let st = await api('status', { token: t2 });
assert.equal(st.stage, 'complete');
assert.equal(st.paid, true);
d = dump();
assert.equal(d.member.status, 1, 'member validated');
assert.equal(d.member.subscriptions, 1);
assert.equal(d.member.fields.options_payment_state, 'active');
assert.ok(d.member.fields.options_agreement_date, 'agreement date mirrored onto the member');
assert.equal(d.member.fields.options_payment_channel, 'Givebutter');

step('the same webhook delivered twice records dues once');
assert.match((await mock('/control/resend')).status, /duplicate/);
assert.equal(dump().member.subscriptions, 1);

step('hourly sync is harmless when nothing was missed');
console.log(tick('sync'));
assert.equal(dump().member.subscriptions, 1);

step('membership team was told');
assert.ok((await mailTo('membership-team@example.test')).some((s) => s.includes('New paying member')));

step('plan cancelled: reminders, then lapse');
assert.match((await mock(`/control/plan/${paid.plan.id}/cancel`)).delivery.status, /cancelled/);
assert.equal(dump().applicant.payment_state, 'cancelled');
const count = async () => (await mailTo(email)).filter((s) => s.includes('dues need attention')).length;
// The reminder clock starts when the paid month runs out, not at the cancellation.
const paidUntil = dump().member.paid_until;
assert.ok(paidUntil, 'the payment set a paid-through date');
const off = Math.ceil((Date.parse(paidUntil + 'T23:59:59Z') - Date.now()) / 86400000);
assert.ok(off >= 20, `paid through ${paidUntil}, about a month out`);
const day = (n) => String(off + n);
console.log(tick('daily', '4'));
assert.equal(await count(), 0, 'no reminder while the paid month lasts');
console.log(tick('daily', day(1)));
assert.equal(await count(), 0, 'no reminder before day 3');
console.log(tick('daily', day(4)));
assert.equal(await count(), 1);
console.log(tick('daily', day(4)));
assert.equal(await count(), 1, 'a reminder is never sent twice');
console.log(tick('daily', day(15)));
assert.equal(await count(), 2, 'days 7 and 14 coming due together send one email');
console.log(tick('daily', day(45)));
d = dump();
assert.equal(d.applicant.payment_state, 'lapsed');
assert.equal(d.member.status, 0, 'member terminated');
assert.equal(d.member.fields.options_payment_state, 'lapsed');
assert.ok((await mailTo(email)).some((s) => s.includes('has ended')));
assert.ok((await mailTo('membership-team@example.test')).some((s) => s.includes('Membership ended')));

step('paying again brings them back');
assert.match((await mock('/control/pay', { email, amount: 100 })).delivery.status, /applied/);
d = dump();
assert.equal(d.member.status, 1);
assert.equal(d.applicant.payment_state, 'active');
assert.equal(d.member.subscriptions, 2);

step('a payment missed by the webhook is picked up by the sync');
const email2 = `e2e-sync-${Date.now()}@example.test`;
assert.equal((await api('start', { firstname: 'Syd', lastname: 'Sync', email: email2 })).ok, true);
await mock('/control/pay', { email: email2, amount: 50, silent: true });
console.log(tick('sync'));
const d2 = JSON.parse(tick('dump', email2).split('\n').pop());
assert.equal(d2.applicant.payment_state, 'active');
assert.equal(d2.applicant.stage, 'details', 'paid without paperwork is not complete');

step('abandoned signup is cleaned up');
const email3 = `e2e-gone-${Date.now()}@example.test`;
assert.equal((await api('start', { firstname: 'Gia', lastname: 'Gone', email: email3 })).ok, true);
console.log(tick('daily', '31'));
assert.equal(JSON.parse(tick('dump', email3).split('\n').pop()).applicant, null);

step('Connect Givebutter: the webhook is created through the API and checked by its signature');
console.log(tick('connect', 'http://dolibarr/custom/onboarding/public/givebutter.php'));
const email4 = `e2e-direct-${Date.now()}@example.test`;
assert.equal((await api('start', { firstname: 'Dee', lastname: 'Direct', email: email4 })).ok, true);
assert.match((await mock('/control/pay', { email: email4, amount: 50 })).delivery.status, /^200 .*applied/);
assert.equal(dumpOf(email4).applicant.payment_state, 'active');
const forged = await fetch(`${DOLI}/custom/onboarding/public/givebutter.php`, { method: 'POST', headers: { Signature: 'forged' }, body: '{"event":"transaction.succeeded","data":{"id":"x"}}' });
assert.equal(forged.status, 401);
// Through the website there is no signature: the event is read back from
// Givebutter, so a made-up transaction finds nothing and is not applied.
const madeUp = await api('givebutter', { event: 'transaction.succeeded', data: { id: 'tx_made_up', email: email4, amount: 5000, status: 'succeeded' } });
assert.equal(madeUp.ok, false);
assert.equal(madeUp.status, 502);

step('email updates: a website signup becomes a tagged contact');
const contactOf = (who) => JSON.parse(tick('contact', who).split('\n').pop());
const sub1 = `e2e-news-${Date.now()}@example.test`;
assert.equal((await api('subscribe', { email: 'not an email' })).status, 400);
const s1 = await api('subscribe', { email: sub1.toUpperCase(), page: '/calendar/' });
assert.equal(s1.ok, true);
assert.equal(s1.result, 'added');
let c1 = contactOf(sub1);
assert.equal(c1.tagged, true);
assert.equal(c1.lastname, sub1, 'with no name, the address is the last name');
assert.equal(String(c1.fields.options_notify_news), '1');
assert.equal(String(c1.fields.options_notify_events), '1');
assert.match(c1.note, /\/calendar\//);
assert.equal((await api('subscribe', { email: sub1 })).result, 'already', 'signing up twice changes nothing');
assert.equal(contactOf(sub1).contacts, 1);

step('email updates: an existing contact is tagged, not duplicated');
assert.equal((await api('subscribe', { email: email2 })).result, 'tagged');
assert.equal(contactOf(email2).contacts, 1);
assert.ok(dumpOf(email2).contact_fields, 'the member keeps their contact card');

step('email updates: signing up again after unsubscribing resubscribes');
tick('unsubscribe', sub1);
assert.equal(contactOf(sub1).unsubscribed, true);
assert.equal((await api('subscribe', { email: sub1 })).result, 'tagged');
assert.equal(contactOf(sub1).unsubscribed, false);

step('email updates: a join signup with a notify box ticked is on the list, and stays after cleanup');
const sub2 = `e2e-joinnews-${Date.now()}@example.test`;
tick('unsubscribe', sub2); // opted out before: ticking the box is a fresh request
assert.equal(contactOf(sub2).unsubscribed, true);
assert.equal((await api('start', { firstname: 'Nia', lastname: 'News', email: sub2, notify_news: true })).ok, true);
let c2 = contactOf(sub2);
assert.equal(c2.tagged, true);
assert.equal(c2.unsubscribed, false);
assert.equal(String(c2.fields.options_notify_news), '1');
assert.ok(!Number(c2.fields.options_notify_events), 'only the ticked box is set');
console.log(tick('daily', '31'));
assert.equal(dumpOf(sub2).applicant, null, 'the abandoned signup is gone');
assert.equal(contactOf(sub2).tagged, true, 'but the contact stays on the list');

step('start over: an unpaid signup at the payment step is thrown away');
const quit = `e2e-quit-${Date.now()}@example.test`;
const q = await api('start', { firstname: 'Quinn', lastname: 'Quitter', email: quit });
for (const doc of ['waiver', 'agreement']) {
  assert.equal((await api('sign', { token: q.token, doc, name: 'Quinn Quitter', version: docs[doc].version, signature })).ok, true);
}
assert.equal((await api('id', { token: q.token, data: png().toString('base64') })).stage, 'payment');
const qd = dumpOf(quit);
assert.equal(qd.member.status, -1);
const sqlCount = (sql) => Number(composeExec(['db', 'mariadb', '-N', '-udolidbuser', '-pdolidbpass', 'dolidb', '-e', sql], { encoding: 'utf8' }).trim());
assert.equal((await api('cancel', { token: q.token })).ok, true);
assert.equal(dumpOf(quit).applicant, null);
assert.equal(sqlCount(`SELECT COUNT(*) FROM llx_adherent WHERE rowid = ${qd.member.id}`), 0, 'the draft member is gone');
assert.equal(contactOf(quit).id, 0, 'the contact is gone');
assert.equal((await api('status', { token: q.token })).status, 404, 'the token no longer works');
assert.equal((await api('start', { firstname: 'Quinn', lastname: 'Again', email: quit })).token?.length, 48, 'the same email can start fresh');

step('start over: a signup that asked for updates keeps its contact on the list');
const quit2 = `e2e-quit2-${Date.now()}@example.test`;
const q2 = await api('start', { firstname: 'Rae', lastname: 'Reader', email: quit2, notify_events: true });
assert.equal((await api('cancel', { token: q2.token })).ok, true);
assert.equal(contactOf(quit2).tagged, true);

step('start over: refused once dues are paid');
const paidEmail = `e2e-paid-${Date.now()}@example.test`;
const p1 = await api('start', { firstname: 'Pia', lastname: 'Paid', email: paidEmail });
assert.match((await mock('/control/pay', { email: paidEmail, amount: 50 })).delivery.status, /applied/);
const refused = await api('cancel', { token: p1.token });
assert.equal(refused.status, 409);
assert.equal(refused.error, 'paid');
assert.ok(dumpOf(paidEmail).applicant, 'still there');

// ---------------------------------------------------------------- training fees
{
// A training as a finished booking records it; the bookings themselves are in e2e-training.mjs.
const train = (amount, zone, tool, trainer, who = email) => Number(tick('training', 'record', JSON.stringify({ email: who, firstname: 'Ada', lastname: 'Tester', tool, zone, amount, fk_trainer: trainer, trainer_name: 'Pia Paid' })));
const training = (...args) => tick('training', ...args);
const balance = (type, key) => Number(training('balance', type, String(key)));
const pia = dumpOf(paidEmail).member.id;
const adaId = dumpOf(email).member.id;
const subsBefore = dumpOf(email).member.subscriptions;

step('training fee: split between the zone budget and the trainer');
const t1 = train(20, 'Machining', 'Lathe', pia);
assert.ok(t1 > 0);
assert.equal(balance('zone', 'Machining'), 10);
assert.equal(balance('trainer', pia), 10);
assert.equal(dumpOf(email).member.subscriptions, subsBefore, 'a training fee is not dues');

step('training payment with no booking: kept once for the secretary, nobody credited');
const stray = await mock('/control/pay', { email, amount: 20, frequency: 'once', campaign: 'TRAINING', first_name: 'Ada', last_name: 'Tester' });
assert.match(stray.delivery.status, /paid without a booking/, stray.delivery.status);
assert.ok((await mailTo('membership-team@example.test')).includes('Training payment without a booking'));
assert.match((await mock('/control/resend')).status, /duplicate/);
assert.equal(balance('trainer', pia), 10);
assert.equal((await api('trainingstart', { email })).status, 404, 'the old pay-after-training registration is gone');

step('training fee: the trainee is tagged, and found by the lookup');
assert.equal(sqlCount(`SELECT COUNT(*) FROM llx_categorie_member cm JOIN llx_categorie c ON c.rowid = cm.fk_categorie WHERE c.label = 'Trained: Lathe' AND cm.fk_member = ${adaId}`), 1);
const look = await api('trainings', { email: email.toUpperCase() });
assert.deepEqual(look.trainings.map((t) => [t.tool, t.zone]), [['Lathe', 'Machining']]);
assert.deepEqual((await api('trainings', { email: 'nobody@example.test' })).trainings, []);
assert.equal((await api('trainings', { email }, 'nope')).status, 401);

train(10, 'Woodworking', 'Table saw', pia);
train(20, 'Woodworking', 'Table saw', pia);
assert.equal(balance('trainer', pia), 25);

step('training credit: reaching the threshold asks for approval');
train(20, 'Digital Fab', 'Laser cutter', pia);
train(20, 'Digital Fab', 'Laser cutter', pia);
assert.equal(balance('trainer', pia), 45);
assert.equal(sqlCount(`SELECT COUNT(*) FROM llx_onboarding_credit WHERE fk_adherent = ${pia}`), 0, 'not yet');
train(10, 'Digital Fab', '3D printer', pia);
assert.equal(balance('trainer', pia), 50);
const credit = sqlCount(`SELECT rowid FROM llx_onboarding_credit WHERE fk_adherent = ${pia} AND status = 'pending'`);
assert.ok(credit > 0, 'a dues credit is waiting');
assert.ok((await mailTo('membership-team@example.test')).some((s) => s === 'Dues credit to approve: Pia Paid'));

step('training credit: approving takes it off their credit and names the dues payment to refund');
assert.match(training('approve', String(credit)), /Refund .*50.* of Givebutter transaction tx_\d+/);
assert.equal(balance('trainer', pia), 0);
assert.equal(training('approve', String(credit)), 'That credit is not waiting for approval.');
assert.match(training('refunded', String(credit)), /Marked refunded/);
assert.ok((await mailTo(paidEmail)).includes('A month of dues refunded for your training'));

step('training: voiding takes the shares back out');
const before = balance('zone', 'Machining');
assert.equal(training('void', String(t1)), 'voided');
assert.equal(balance('zone', 'Machining'), before - 10);
assert.equal(balance('trainer', pia), -10);
assert.equal(training('void', String(t1)), 'not voided');
assert.deepEqual((await api('trainings', { email })).trainings.map((t) => t.tool).sort(), ['3D printer', 'Laser cutter', 'Table saw']);
assert.equal(sqlCount(`SELECT COUNT(*) FROM llx_categorie_member cm JOIN llx_categorie c ON c.rowid = cm.fk_categorie WHERE c.label = 'Trained: Lathe' AND cm.fk_member = ${adaId}`), 0, 'Lathe tag removed');

step('training fee from someone with no member record is still recorded');
const walkIn = `e2e-walkin-${Date.now()}@example.test`;
assert.ok(train(5, 'Crafting', 'Sewing machine', pia, walkIn) > 0);
assert.deepEqual((await api('trainings', { email: walkIn })).trainings.map((t) => t.tool), ['Sewing machine']);

}

step('deadline reminders: weekly from the start date until done, one escalation, next year\'s copy');
{
  const ds = String(Date.now());
  const ids = JSON.parse(tick('deadline', 'setup', ds));
  const taskOf = (spec) => Number(tick('deadline', 'task', JSON.stringify({ project: ids.project, ...spec })));
  const show = (id) => JSON.parse(tick('deadline', 'show', String(id)))[0];
  const run = (days) => tick('deadlines', String(days));
  const treasurer = `treasurer-${ds}@example.test`;
  const label = `File taxes ${ds}`;
  const id = taskOf({ label, description: '<p>Form 990-N at irs.gov</p>', start: 3, due: 30, remind_every: 7, escalate_days: 10, escalate_group: ids.group, repeat_yearly: 1, assign: [ids.treasurer] });
  const lonely = taskOf({ label: `Nobody assigned ${ds}`, start: 0, due: 30, remind_every: 7 });

  assert.match(run(0), /nobody assigned/, 'a task without people is reported');
  assert.equal((await mailTo(treasurer)).length, 0, 'nothing before the start date');
  run(3);
  const first = await mailTo(treasurer);
  assert.equal(first.length, 1, 'first reminder on the start date');
  assert.match(first[0], new RegExp(`^Reminder: ${label} \\(due `));
  run(5);
  assert.equal((await mailTo(treasurer)).length, 1, 'not again two days later');
  run(10);
  assert.equal((await mailTo(treasurer)).length, 2, 'again a week later');
  assert.equal((await mailTo(`president-${ds}@example.test`)).length, 0, 'no escalation yet');
  run(20);
  assert.equal((await mailTo(treasurer)).length, 3);
  const escalated = await mailTo(`president-${ds}@example.test`);
  assert.equal(escalated.length, 1, 'the group is told');
  assert.match(escalated[0], new RegExp(`^Not done yet: ${label} \\(due `));
  assert.equal((await mailTo(`quiet${ds}@example.test`)).length, 0);
  assert.equal((await mailTo(`secretary-${ds}@example.test`)).length, 1, 'everyone in the group');
  run(21);
  assert.equal((await mailTo(`president-${ds}@example.test`)).length, 1, 'escalated once');

  step('deadline reminders: the link in the email marks the task complete');
  const msgs = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${treasurer}`)}`)).json();
  const text = (await (await fetch(`${MAIL}/api/v1/message/${msgs.messages[0].ID}`)).json()).Text;
  assert.ok(text.includes('Form 990-N at irs.gov'), 'description in the email');
  const link = (text.match(/https?:\/\/\S+public\/task\.php\?\S+/) || [])[0];
  assert.ok(link, 'mark-complete link in the email');
  const local = link.replace(/^https?:\/\/[^/]+/, DOLI);
  assert.equal((await fetch(local.replace(/k=\w+/, 'k=0000'))).status, 403, 'a changed link is refused');
  assert.match(await (await fetch(local)).text(), /Mark this task complete\?/);
  assert.equal(Number(show(id).progress), 0, 'opening the link changes nothing');
  const [url, query] = local.split('?');
  const post = () => fetch(url, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: query }).then((r) => r.text());
  assert.match(await post(), /Marked complete/);
  assert.equal(Number(show(id).progress), 100);
  assert.match(await post(), /Already complete/);
  run(30);
  assert.equal((await mailTo(treasurer)).length, 3, 'no reminders once done');

  step('deadline reminders: a finished yearly task gets next year\'s copy, once');
  const copies = JSON.parse(tick('deadline', 'find', label));
  assert.equal(copies.length, 2);
  const [was, next] = copies;
  const plusYear = (d) => `${Number(d.slice(0, 4)) + 1}${d.slice(4, 10)}`;
  assert.equal(next.dateo.slice(0, 10), plusYear(was.dateo));
  assert.equal(next.datee.slice(0, 10), plusYear(was.datee));
  assert.equal(Number(next.progress), 0);
  assert.deepEqual(next.assigned, was.assigned, 'same people');
  assert.equal(next.remind_every, '7');
  assert.equal(String(next.escalate_group), String(ids.group));
  run(31);
  assert.equal(JSON.parse(tick('deadline', 'find', label)).length, 2, 'copied once');
  assert.ok(show(lonely), 'the unassigned task is still there');
}

console.log('\nALL PASSED');
