// End-to-end test of training requests against the sandbox stack: the Zone Boss
// and appointed trainers, Thursday training nights, paying from the member tab,
// on Venmo and on Givebutter, trainers taking a night's requests on Discord
// (combined, several tools a night), no trainer in time, a trainer dropping out, the
// trainee moving and cancelling, "not ready yet", shop orientation recorded with
// the first training, the qualified() check, and that a trainer nobody
// asked for hears nothing on open night.
//
//   node e2e-requests.mjs   (after e2e-spot.mjs, same stack)
import { composeExec } from './lib.mjs';
import { deflateSync, crc32 } from 'node:zlib';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const ts = Date.now();

async function post(url, init) {
  try {
    return await fetch(url, init);
  } catch (e) {
    if (e.cause?.code !== 'UND_ERR_SOCKET') throw e;
    return fetch(url, init);
  }
}
async function api(action, body = {}) {
  const r = await post(`${DOLI}/custom/onboarding/public/api.php?action=${action}`, { method: 'POST', headers: { 'content-type': 'application/json', 'X-Onboarding-Key': KEY }, body: JSON.stringify(body) });
  const text = await r.text();
  try { return { status: r.status, ...JSON.parse(text) }; } catch { throw new Error(`${action}: HTTP ${r.status}: ${text.slice(0, 600)}`); }
}
const tick = (...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim().split('\n').pop();
const bk = (...args) => tick('booking', ...args);
const show = (ref) => JSON.parse(bk('show', ref));
const sql = (q) => composeExec(['db', 'mariadb', '-udolidbuser', '-pdolidbpass', 'dolidb', '-N', '-e', q], { encoding: 'utf8' }).trim();
const mock = async (path, body = {}) => (await post(`${MOCK}${path}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) })).json();
const pay = (email, amount, fee = 0) => mock('/control/pay', { email, amount, fee, frequency: 'once', campaign: 'TRAINING', first_name: 'Pay', last_name: 'Er' });
async function mails(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}&limit=200`)).json();
  return r.messages || [];
}
const subjects = async (addr) => (await mails(addr)).map((m) => m.Subject);
const heard = async (addr, text) => (await subjects(addr)).some((s) => s.includes(text));
async function lastText(addr, includes) {
  const m = (await mails(addr)).find((x) => x.Subject.includes(includes));
  assert.ok(m, `no email to ${addr} with "${includes}": ${JSON.stringify(await subjects(addr))}`);
  return (await (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json()).Text;
}
// Set a browser up for the member tab, as the website does: a code by email, then its token.
async function browser(addr) {
  const before = (await subjects(addr)).filter((s) => s.startsWith('Member tab code: ')).length;
  const { ticket } = await api('tabcode', { email: addr });
  for (let i = 0; i < 40; i++) {
    const codes = (await subjects(addr)).filter((s) => s.startsWith('Member tab code: '));
    if (codes.length > before) {
      const v = await api('tabverify', { ticket, code: codes[0].slice('Member tab code: '.length), label: 'Test browser' });
      assert.equal(v.ok, true, JSON.stringify(v));
      return v.token;
    }
    await new Promise((r) => setTimeout(r, 250));
  }
  throw new Error(`no code mailed to ${addr}`);
}
const local = (link) => link.replace(/^https?:\/\/[^/]+\/training\/link\//, `${DOLI}/custom/onboarding/public/booking.php`).replace(/^https?:\/\/[^/]+/, DOLI);
const page = async (link) => (await fetch(local(link))).text();
async function press(link, fields) {
  const [url, query] = local(link).split('?');
  const body = new URLSearchParams(query);
  body.delete('a');
  for (const [k, v] of Object.entries(fields)) body.set(k, v);
  return (await fetch(url, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body })).text();
}
function png(size = 32) {
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0); body.copy(out, 4); out.writeUInt32BE(crc32(body), body.length + 4);
    return out;
  };
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(size, 0); ihdr.writeUInt32BE(size, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((size * 3 + 1) * size);
  for (let i = 0; i < raw.length; i++) raw[i] = i % (size * 3 + 1) === 0 ? 0 : Math.floor(Math.random() * 256);
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]).toString('base64');
}
const step = (name) => console.log(`\n== ${name}`);
const minutesUntil = (iso) => Math.round((Date.parse(iso) - Date.now()) / 60000);
const docs = async () => (await api('docs')).docs;
async function signAll(token, needs) {
  const d = await docs();
  for (const doc of needs) {
    const r = await api('sign', { token, doc, name: 'Signer Person', version: d[doc].version, signature: png(48), ip: '203.0.113.7', birthdate: '1990-05-01' });
    assert.equal(r.ok, true, JSON.stringify(r));
  }
}
async function ready(email, first = 'Tess', last = 'Trainee') {
  const t = await api('trainee', { email });
  if (t.kind === 'new') assert.equal((await api('traineenew', { email, firstname: first, lastname: last, discord: '', ip: '203.0.113.7' })).ok, true);
  const p = await api('trainee', { email });
  if (p.needs.length) {
    assert.equal((await api('signlink', { email })).sent, true);
    const token = ((await lastText(email, 'Sign to book')).match(/#s=([a-f0-9]{48})/) || [])[1];
    assert.ok(token, 'signing link in the email');
    await signAll(token, p.needs);
  }
  return api('trainee', { email });
}
const discord = async (body) => (await post(`${MOCK}/control/discord`, body ? { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) } : {})).json();
const asks = async (title, userId) => (await discord()).calls.filter((c) => c.type === 'ask' && c.card.title.includes(title) && (!userId || c.person?.user_id === userId));
const lastAsk = async (title, userId) => { const a = await asks(title, userId); assert.ok(a.length, `a "${title}" card for ${userId}`); return a[a.length - 1]; };
const decide = (token, user, action, reason = '') => api('discorddecide', { token, user, action, reason });

const saw = `e2e-saw-${ts}`;
const sawName = `E2E saw ${ts}`;
const bea = `bea-${ts}@example.test`;
const tom = `tom-${ts}@example.test`;
const mo = `rmo-${ts}@example.test`;
const nina = `rnina-${ts}@example.test`;
const pat = `rpat-${ts}@example.test`;
const quinn = `rquinn-${ts}@example.test`;
const kid = `rkid-${ts}@example.test`;
const BEA_ID = '666666666666666601';
const TOM_ID = '666666666666666602';

step('setup: a Woodworking Boss, a member to appoint, a saw, shop orientation, Discord');
const beaId = Number(tick('purchase', 'member', bea, `CGW-B${ts % 1000}`, 'Bea', 'Boss'));
tick('purchase', 'member', tom, `CGW-O${ts % 1000}`, 'Tom', 'Trainer');
const moId = Number(tick('purchase', 'member', mo, `CGW-N${ts % 1000}`, 'Mo', 'Member'));
tick('purchase', 'member', pat, `CGW-A${ts % 1000}`, 'Pat', 'Member');
const quinnId = Number(tick('purchase', 'member', quinn, `CGW-Q${ts % 1000}`, 'Quinn', 'Member'));
tick('purchase', 'member', kid, `CGW-K${ts % 1000}`, 'Kid', 'Member');
tick('purchase', 'roletags');
tick('purchase', 'tag', bea, 'woodworking-boss');
assert.equal(JSON.parse(bk('tool', JSON.stringify({ ref: saw, label: sawName, zone: 'Woodworking', fee: 20, member_discount: 50, seats: 2, minutes: 60, min_age: 18, wiki_url: 'https://wiki.example.test/saw', bookable: 1, active: 1 }))).ok, true);
assert.equal(JSON.parse(bk('tool', JSON.stringify({ ref: 'orientation', label: 'Shop orientation', zone: '', fee: 0, seats: 10, minutes: 30, gate: 0, bookable: 0, active: 1 }))).ok, true);
await discord({ reset: true });
tick('purchase', 'const', 'ONBOARDING_DISCORD_URL', 'http://givebutter:8090/api/discord/notify');
tick('purchase', 'const', 'ONBOARDING_DISCORD_CHANNEL', '123456789012345678');
tick('purchase', 'const', 'ONBOARDING_DISCORD_TRAINING_CHANNEL', '223456789012345678');
tick('purchase', 'const', 'ONBOARDING_VENMO_HANDLE', '@CGW-Test');
assert.equal(tick('discord', 'set', bea, 'discord_id', BEA_ID), 'ok');
assert.equal(tick('discord', 'set', tom, 'discord_id', TOM_ID), 'ok');

step('trainers: the Boss trains without being appointed; she appoints Tom');
let trainers = JSON.parse(bk('trainers', saw));
assert.deepEqual(trainers.map((t) => [t.email, t.how]), [[bea, 'Zone Boss']]);
assert.equal(JSON.parse(bk('appoint', saw, tom)).ok, true, 'nobody is trained on it yet, so Tom need not be');
assert.equal(JSON.parse(bk('appoint', saw, tom)).ok, false, 'not twice');
trainers = JSON.parse(bk('trainers', saw));
assert.deepEqual(trainers.map((t) => t.how).sort(), ['Zone Boss', 'appointed']);
assert.equal(sql(`SELECT COUNT(*) FROM llx_categorie_member cm JOIN llx_categorie c ON c.rowid = cm.fk_categorie WHERE c.label = 'Trainer: ${sawName}'`), '2', 'both get the trainer tag');

step('catalog and dates: requestable, Thursdays at 6 PM from a day ahead, closed days skipped');
const cat = (await api('catalog', { have: 0 })).catalog;
const entry = cat.tools.find((t) => t.id === saw);
assert.equal(entry.requests, true);
assert.equal(entry.min_age, 18);
assert.equal(cat.night.weekday, 4);
assert.ok(!cat.tools.some((t) => t.id === 'orientation'), 'orientation is not requested on its own');
const dates = (await api('dates', { tool: saw })).dates;
assert.ok(dates.length >= 4, `about six weeks of Thursdays: ${dates.length}`);
for (const d of dates) {
  assert.equal(d.slot, 0);
  assert.ok(minutesUntil(d.start) >= 24 * 60, `a day ahead at least: ${d.start}`);
  assert.match(d.label, /^Thursday .* 6:00 PM$/, d.label);
}
const far = dates.filter((d) => minutesUntil(d.start) > 49 * 60);
const [A, B, C] = far;
const startTs = (d) => String(Math.round(Date.parse(d.start) / 1000));
// The shop's day (6 PM in Missouri is already the next day in UTC).
const shopDay = (d) => new Date(Date.parse(d.start) - 6 * 3600e3).toISOString().slice(0, 10);
bk('close', shopDay(C));
assert.ok(!(await api('dates', { tool: saw })).dates.some((d) => d.start === C.start), 'a closed open night cannot be requested');
const D = far[3];

step('a member pays from their tab: too little first, then enough');
await ready(mo, 'Mo', 'Member');
// Typing Mo's email is not enough: no browser, a made-up token or another member's browser.
const quinnTab = await browser(quinn);
for (const tab_token of [undefined, '', 'f'.repeat(64), quinnTab]) {
  const no = await api('book', { email: mo, tool: saw, slot: 0, start: A.start, pay: 'tab', tab_token });
  assert.equal(no.error, 'device', JSON.stringify(no));
  assert.equal(no.status, 403);
  assert.ok(!('balance' in no), 'says nothing about the tab');
}
const moTab = await browser(mo);
let r = await api('book', { email: mo, tool: saw, slot: 0, start: A.start, pay: 'tab', tab_token: moTab });
assert.equal(r.error, 'tab_short', JSON.stringify(r));
assert.equal(r.amount, 10);
const moStart = r.balance; // the starting credit, given at the latest when a browser is set up
tick('tab', 'adjust', String(moId), '15', 'Top-up for the test');
r = await api('book', { email: mo, tool: saw, slot: 0, start: A.start, pay: 'tab', tab_token: moTab });
assert.equal(r.ok, true, JSON.stringify(r));
assert.equal(r.paid, true);
assert.equal(r.balance, moStart + 5);
const moRef = r.ref;
let b = show(moRef);
assert.equal(b.status, 'paid');
assert.equal(b.source, 'request');
assert.equal(b.pay_method, 'tab');
assert.equal(b.fk_trainer, null);
assert.ok(b.asked_at, 'trainers asked');
assert.ok(await heard(mo, `Training request received: ${sawName}`));
assert.match(await lastText(mo, 'Training request received'), /being reviewed for availability/);
assert.equal((await asks('Training request', BEA_ID)).length, 1, 'Bea asked');
assert.equal((await asks('Training request', TOM_ID)).length, 1, 'Tom asked');
assert.equal((await lastAsk('Training request', TOM_ID)).channel, '223456789012345678', 'in #training');
assert.match((await lastAsk('Training request', TOM_ID)).card.description, /needs shop orientation first/);
assert.equal((await api('book', { email: mo, tool: saw, slot: 0, start: B.start, pay: 'tab' })).error, 'already');

step('a non-member pays on Venmo; the payment names the request');
await ready(nina, 'Nina', 'New');
assert.equal((await api('book', { email: nina, tool: saw, slot: 0, start: A.start, pay: 'tab' })).error, 'tab_member');
r = await api('book', { email: nina, tool: saw, slot: 0, start: A.start, pay: 'venmo' });
assert.equal(r.ok, true, JSON.stringify(r));
assert.equal(r.amount, 20);
assert.equal(r.venmo, '@CGW-Test');
assert.equal(r.note, r.ref);
const ninaRef = r.ref;
assert.equal(show(ninaRef).status, 'held');
assert.equal(JSON.parse(bk('venmo', `For ${ninaRef.replace('-', ' ')} training - Payment from Nina New`, '19', '90000000001')), '', 'too little is not matched');
assert.match(JSON.parse(bk('venmo', `${ninaRef} training - Payment from Nina New`, '20', '90000000002')), /paid/);
assert.equal(show(ninaRef).status, 'paid');
const tomCard = await lastAsk('Training request', TOM_ID);
assert.match(tomCard.card.description, /1 person want/);
assert.equal((await asks('Training request', TOM_ID)).length, 1, 'someone joining sends the trainers nothing new');

step('the night is full for this tool');
await ready(pat, 'Pat', 'Member');
assert.equal((await api('book', { email: pat, tool: saw, slot: 0, start: A.start, pay: 'givebutter' })).error, 'full');
assert.ok(!(await api('dates', { tool: saw })).dates.some((d) => d.start === A.start), 'and no longer offered');

step('Tom takes it: both are his, the Boss\'s card closes');
assert.equal((await decide(tomCard.token, BEA_ID, 'confirm')).status, 403, 'only the person asked');
r = await decide(tomCard.token, TOM_ID, 'confirm');
assert.match(r.text, /You are their trainer: 2 people/, JSON.stringify(r));
for (const ref of [moRef, ninaRef]) {
  b = show(ref);
  assert.equal(b.status, 'confirmed');
  assert.equal(b.trainer_email, tom);
}
assert.ok(await heard(mo, `Confirmed: ${sawName} training with Tom`));
assert.ok(await heard(nina, `Confirmed: ${sawName} training with Tom`));
assert.ok((await discord()).calls.some((c) => c.type === 'close' && c.items.some((i) => /Taken by Tom/.test(i.text))), 'the other cards lose their buttons');
const beaCard = await lastAsk('Training request', BEA_ID);
assert.match((await decide(beaCard.token, BEA_ID, 'confirm')).text, /^Already settled/, 'too late for Bea');
assert.equal(show(moRef).trainer_email, tom, 'still Tom\'s');

step('one person can ask for two trainings on one night');
const saw2 = `e2e-planer-${ts}`;
assert.equal(JSON.parse(bk('tool', JSON.stringify({ ref: saw2, label: `E2E planer ${ts}`, zone: 'Woodworking', fee: 0, seats: 2, minutes: 60, bookable: 1, active: 1 }))).ok, true);
assert.equal((await api('book', { email: nina, tool: saw2, slot: 0, start: A.start, pay: 'givebutter' })).paid, true);
assert.ok((await api('dates', { tool: saw2 })).dates.some((d) => d.start === A.start));

step('a request on Givebutter; no trainer takes it in time, so it is cancelled');
r = await api('book', { email: pat, tool: saw, slot: 0, start: B.start, pay: 'givebutter' });
assert.equal(r.ok, true, JSON.stringify(r));
const patRef = r.ref;
assert.match((await pay(pat, 10)).delivery.status, new RegExp(`booking ${patRef} paid`));
assert.equal(show(patRef).status, 'paid');
const byThen = minutesUntil(B.start) - 72 * 60;
if (byThen > 26 * 60) {
  tick('bookings', String(25 * 60));
  assert.equal(show(patRef).status, 'paid', 'a trainer has until three days before, not one day');
}
tick('purchase', 'const', 'ONBOARDING_TRAINING_REQUEST_BY_HOURS', '9000');
tick('bookings', String(25 * 60));
tick('purchase', 'const', 'ONBOARDING_TRAINING_REQUEST_BY_HOURS', '');
assert.equal(show(patRef).status, 'needs_new_date');
assert.match(await lastText(pat, 'is cancelled'), /No trainer was free to take it in time/);

step('Pat moves to another night: asked again, cancelled nothing');
const patLink = bk('link', patRef, 'trainee');
const patWas = show(patRef).session_start;
assert.match(await page(patLink), /a trainer then confirms/);
assert.match(await press(patLink, { do: 'pick', slot: '0', start: startTs(D) }), /The trainers have been asked/);
b = show(patRef);
assert.equal(b.status, 'paid');
assert.notEqual(b.session_start, patWas, 'on the new night');

step('Tom drops out more than a day ahead: back to waiting, Bea is asked, not Tom');
const tomAsksBefore = (await asks('Training request', TOM_ID)).length;
const trainerLink = bk('link', moRef, 'trainer');
assert.match(await press(trainerLink, { do: 'cant' }), /other trainers have been asked/);
for (const ref of [moRef, ninaRef]) assert.equal(show(ref).status, 'paid');
assert.ok(await heard(mo, 'Finding another trainer'));
assert.equal((await asks('Training request', TOM_ID)).length, tomAsksBefore, 'not Tom again');
const beaAgain = await lastAsk('Training request', BEA_ID);
assert.match(beaAgain.card.description, /2 people want/);
r = await decide(beaAgain.token, BEA_ID, 'confirm');
assert.match(r.text, /You are their trainer/, JSON.stringify(r));
assert.equal(show(moRef).trainer_email, bea);

step('a member cancels a tab-paid request: the fee goes straight back on the tab');
await ready(quinn, 'Quinn', 'Member');
const quinnStart = Number(tick('tab', 'balance', String(quinnId)));
tick('tab', 'adjust', String(quinnId), '10', 'Top-up for the test');
r = await api('book', { email: quinn, tool: saw, slot: 0, start: D.start, pay: 'tab', tab_token: quinnTab });
assert.equal(r.ok, true, JSON.stringify(r));
assert.equal(Number(tick('tab', 'balance', String(quinnId))), quinnStart);
assert.match(await press(bk('link', r.ref, 'trainee'), { do: 'refund' }), /back on your member tab/);
assert.equal(show(r.ref).status, 'refunded');
assert.equal(Number(tick('tab', 'balance', String(quinnId))), quinnStart + 10);
assert.ok(await heard(quinn, 'Refunded to your tab'));

step('too young for the saw');
await ready(kid, 'Kid', 'Member');
const born = `${new Date().getUTCFullYear() - 15}-01-01`;
sql(`UPDATE llx_adherent SET birth = '${born}' WHERE email = '${kid}'`);
sql(`UPDATE llx_onboarding_applicant SET birthdate = '${born}' WHERE email = '${kid}'`);
assert.equal((await api('book', { email: kid, tool: saw, slot: 0, start: D.start, pay: 'givebutter' })).error, 'age');

step('open night: a trainer nobody asked for hears nothing, at any hour');
// Tom is a trainer with no training that night (Bea took it).
const before = minutesUntil(A.start);
const cardsBefore = (await discord()).calls.filter((c) => c.type === 'ask').length;
const tomMailBefore = (await subjects(tom)).length;
for (const m of [-60, -30, -5, 5]) tick('bookings', String(before + m));
const cardsAfter = (await discord()).calls.filter((c) => c.type === 'ask').slice(cardsBefore);
assert.deepEqual(cardsAfter.filter((c) => c.person?.user_id === TOM_ID).map((c) => c.card.title), [], 'no cards to Tom');
assert.equal((await asks('Start a')).length, 0, 'no open-night cards to anyone');
assert.equal((await subjects(tom)).length, tomMailBefore, 'and no email to Tom instead');

step('after the night: Mo is trained (and oriented), Nina needs one more session');
const end = minutesUntil(A.start) + 60;
tick('bookings', String(end + 5));
const after = await lastAsk(`How did the ${sawName} training go?`, BEA_ID);
assert.deepEqual(after.card.buttons.map((x) => x.action), ['all'], 'one question for both of them');
assert.match(after.card.description, /Mo M[\s\S]*Nina N/);
tick('bookings', String(end + 65));
assert.equal((await asks(`How did the ${sawName} training go?`, BEA_ID)).length, 1, 'nothing an hour later');
assert.equal(JSON.parse(bk('qualified', mo, saw)).ok, false);
assert.equal(JSON.parse(bk('answer', moRef, 'trained', String(end + 10))).ok, true);
assert.equal(show(moRef).status, 'trained');
let q = JSON.parse(bk('qualified', mo, saw));
assert.equal(q.ok, true, JSON.stringify(q));
assert.match(String(q.trainer), /Bea/);
assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_training WHERE email = '${mo}' AND tool = 'Shop orientation' AND status = 'recorded'`), '1', 'orientation recorded with it');
assert.equal(JSON.parse(bk('answer', ninaRef, 'notyet', String(end + 11))).ok, true);
b = show(ninaRef);
assert.equal(b.status, 'needs_new_date');
assert.equal(b.answer, 'notyet');
assert.ok(await heard(nina, 'one more session'));
q = JSON.parse(bk('qualified', nina, saw));
assert.equal(q.ok, false);
const ninaPage = await page(bk('link', ninaRef, 'trainee'));
assert.ok(!/Cancel and refund me/.test(ninaPage), 'no refund after "not ready yet", a free new night instead');
assert.equal((await api('book', { email: mo, tool: saw, slot: 0, start: D.start, pay: 'tab' })).error, 'trained');
assert.equal(JSON.parse(bk('appoint', saw, nina)).ok, false, 'a trainer must be a current member');

step('one trainer takes two tools on one night; away nights; dropping out with nobody else');
{
  // Two tools only Bea trains on, free, so requests are paid at once.
  const p = saw2;
  const q = `e2e-router-${ts}`;
  assert.equal(JSON.parse(bk('tool', JSON.stringify({ ref: q, label: `E2E router ${ts}`, zone: 'Woodworking', fee: 0, seats: 3, minutes: 60, bookable: 1, active: 1 }))).ok, true);
  assert.deepEqual(JSON.parse(bk('trainers', p)).map((t) => t.email), [bea]);
  const offered = async (tool, d) => (await api('dates', { tool })).dates.some((x) => x.start === d.start);
  const N = far[4] || far[3];
  assert.equal(await offered(q, N), true);
  let x = await api('book', { email: quinn, tool: p, slot: 0, start: N.start, pay: 'givebutter' });
  assert.equal(x.paid, true, JSON.stringify(x));
  assert.equal(await offered(q, N), true, 'her other tool is still offered');
  const ask = await lastAsk('Training request', BEA_ID);
  const claim = ask.card.url;
  const y = await api('book', { email: pat, tool: q, slot: 0, start: N.start, pay: 'givebutter' });
  assert.equal(y.paid, true, JSON.stringify(y));
  assert.match((await decide((await lastAsk(`E2E router ${ts}`, BEA_ID)).token, BEA_ID, 'confirm')).text, /You are their trainer: 1 person/);
  assert.match((await decide(ask.token, BEA_ID, 'confirm')).text, /You are their trainer/);
  assert.match(await press(bk('link', x.ref, 'trainee'), { do: 'other', comment: 'Running late' }), /secretary has your message/);
  assert.equal(show(x.ref).status, 'confirmed', 'a note does not take them off the session');
  assert.ok(await heard(bea, 'A note from Quinn'));

  assert.match(await page(claim), /I can&#039;t make it any more|I can't make it any more/, 'the request link lets her drop out later');
  assert.equal(show(y.ref).status, 'confirmed', 'both tools are hers');
  const left = await press(claim, { do: 'away' });
  assert.equal((left.match(/training is cancelled: 1 trainee was/g) || []).length, 2, 'both trainings of that night');
  assert.equal(show(y.ref).status, 'needs_new_date');
  assert.equal(show(x.ref).status, 'needs_new_date', 'nobody else to ask');
  assert.equal(await heard(quinn, 'Finding another trainer'), false);
  assert.equal(await offered(p, N), false, 'and the night is not offered while she is away');
  const nights = ((await page(claim)).match(/href="([^"]*[?&](?:amp;)?n=\d+[^"]*)"/) || [])[1].replace(/&amp;/g, '&');
  assert.match(await page(nights), /You said you can/);
  assert.match(await press(nights, { do: 'back', start: startTs(N) }), /asked about .* again/);
  assert.equal(await offered(p, N), true);

  // Declining as the only trainer tells the trainee at once, and the secretary once.
  assert.match(await press(bk('link', x.ref, 'trainee'), { do: 'pick', slot: '0', start: startTs(N) }), /Moved/);
  const again = await lastAsk('Training request', BEA_ID);
  assert.match((await decide(again.token, BEA_ID, 'no')).text, /No other trainer is free/);
  assert.equal(show(x.ref).status, 'needs_new_date');
  // Never chose: one reminder after a week.
  const reminders = async () => (await subjects(quinn)).filter((s) => s.includes('new date or refund?')).length;
  tick('bookings', String(7 * 24 * 60 + 10));
  tick('bookings', String(8 * 24 * 60));
  assert.equal(await reminders(), 1);

  // One page for a whole session: one person by name, then everyone left at once.
  const G = B;
  const people = [`g1-${ts}@example.test`, `g2-${ts}@example.test`, `g3-${ts}@example.test`];
  const refs = [];
  for (const [i, e] of people.entries()) {
    await ready(e, `Gus${i}`, 'Group');
    const g = await api('book', { email: e, tool: q, slot: 0, start: G.start, pay: 'givebutter' });
    assert.equal(g.paid, true, JSON.stringify(g));
    refs.push(g.ref);
  }
  assert.match((await decide((await lastAsk('Training request', BEA_ID)).token, BEA_ID, 'confirm')).text, /3 people were told/);
  const ids = refs.map((ref) => show(ref).rowid);
  sql(`UPDATE llx_onboarding_booking SET session_start = DATE_SUB(session_start, INTERVAL ${Math.ceil(minutesUntil(G.start) / 60) + 2} HOUR) WHERE rowid IN (${ids.join(',')})`);
  tick('bookings', '0');
  const how = await lastAsk(`How did the E2E router ${ts} training go?`, BEA_ID);
  const link = bk('link', refs[0], 'trainer');
  let html = await page(link);
  assert.match(html, /All 3 came, and I trained them/);
  html = await press(link, { do: 'noshow', for: ids[1] });
  assert.match(html, /Marked as not shown/);
  assert.match(html, /All 2 came/, 'the others are still there to answer for');
  assert.deepEqual(refs.map((ref) => show(ref).status), ['confirmed', 'needs_new_date', 'confirmed']);
  assert.match(await press(link, { do: 'trained', for: ids[1] }), /already settled/);
  assert.match(await press(link, { do: 'trained', for: '1' }), /already settled/, 'a booking of another session is not reachable');
  assert.match((await decide(how.token, BEA_ID, 'all')).text, /Recorded as trained: 2 people/);
  assert.deepEqual(refs.map((ref) => show(ref).status), ['trained', 'needs_new_date', 'trained']);
  bk('close', shopDay(N));
  for (const ref of [p, q]) bk('tool', JSON.stringify({ ref, label: ref, zone: 'Woodworking', fee: 0, seats: 2, minutes: 60, bookable: 0, active: 0 }));
}

step('test mode: only the testers can book or hear anything');
{
  const counts = async () => Promise.all([bea, tom, pat].map(async (e) => (await mails(e)).length));
  const tester = `tester-${ts}@example.test`;
  const alias = tester.replace('@', '+one@');
  await ready(alias, 'Tess', 'Ter');
  tick('purchase', 'const', 'ONBOARDING_TRAINING_TESTERS', tester);
  const T = (await api('dates', { tool: saw })).dates.at(-1);
  for (const [action, body] of [['trainee', {}], ['signlink', {}], ['book', { tool: saw, slot: 0, start: T.start, pay: 'givebutter' }], ['spotstart', {}]]) {
    assert.equal((await api(action, { email: pat, ...body })).error, 'paused', `${action} is paused for others`);
  }
  assert.equal((await api('spotstart', { email: bea })).error, 'paused', 'a trainer who is not a tester too');
  const before = await counts();
  const asksBefore = (await asks('Training request', BEA_ID)).length + (await asks('Training request', TOM_ID)).length;
  r = await api('book', { email: alias, tool: saw, slot: 0, start: T.start, pay: 'venmo' });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.match(JSON.parse(bk('venmo', `${r.ref} training`, '20', `9${ts}`)), /paid/);
  assert.ok(await heard(alias, 'Training request received'), 'the tester, with a +tag, hears');
  tick('bookings', '0');
  assert.deepEqual(await counts(), before, 'no trainer or other trainee was emailed');
  assert.equal((await asks('Training request', BEA_ID)).length + (await asks('Training request', TOM_ID)).length, asksBefore, 'nor asked on Discord');
  tick('purchase', 'const', 'ONBOARDING_TRAINING_TESTERS', `${tester}, ${bea}`);
  bk('close', shopDay(T));
  assert.ok(await heard(alias, 'is cancelled'), 'a closed night still reaches the tester');
  tick('purchase', 'const', 'ONBOARDING_TRAINING_TESTERS', '');
  assert.equal((await api('trainee', { email: pat })).ok, true, 'open to everyone again');
}

step('tidy up: Discord off, orientation off, Bea no longer Boss');
assert.equal(JSON.parse(bk('tool', JSON.stringify({ ref: 'orientation', label: 'Shop orientation', zone: '', fee: 0, seats: 10, minutes: 30, gate: 0, bookable: 0, active: 0 }))).ok, true);
tick('purchase', 'untag', bea, 'woodworking-boss');
tick('purchase', 'const', 'ONBOARDING_DISCORD_URL', '');
tick('purchase', 'const', 'ONBOARDING_DISCORD_CHANNEL', '');
tick('purchase', 'const', 'ONBOARDING_DISCORD_TRAINING_CHANNEL', '');
tick('purchase', 'const', 'ONBOARDING_VENMO_HANDLE', '');
console.log('\nall training request checks passed');
