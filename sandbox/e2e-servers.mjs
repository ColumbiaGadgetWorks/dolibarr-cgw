// Server updates: only signed reports from a server with a key are kept; the
// chosen group is told about a server that stops reporting (and when it is
// back), and gets the weekly summary, which includes security updates.
//
//   node e2e-servers.mjs   (after e2e.mjs)
import { composeExec } from './lib.mjs';
import { createHmac } from 'node:crypto';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLIBARR_URL || 'http://localhost:8080';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const URL_ = `${DOLI}/custom/onboarding/public/server.php`;
const stamp = Date.now();
const REF = `nas-${stamp}`;
const step = (name) => console.log(`\n== ${name}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const tick = (...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const last = (o) => o.split('\n').pop();
const json = (...args) => JSON.parse(last(tick(...args)));
const setConst = (k, v) => tick('purchase', 'const', k, v);

async function mails(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return r.messages || [];
}
async function count(addr, subject, want) {
  // Mail arrives a moment after the request that sent it.
  let n = 0;
  for (let i = 0; i < 20; i++) {
    n = (await mails(addr)).filter((m) => m.Subject.includes(subject)).length;
    if (want === undefined || n >= want) return n;
    await sleep(250);
  }
  return n;
}
async function text(addr, subject) {
  for (let i = 0; i < 20; i++) {
    const m = (await mails(addr)).find((x) => x.Subject.includes(subject));
    if (m) return (await (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json()).Text;
    await sleep(250);
  }
  throw new Error(`no "${subject}" to ${addr}`);
}

async function send(report, { key, host = REF, time = Math.floor(Date.now() / 1000), method = 'POST' } = {}) {
  const raw = JSON.stringify(report);
  const sig = createHmac('sha256', key).update(`${time}.${raw}`).digest('hex');
  const r = await fetch(URL_, { method, headers: { 'content-type': 'application/json', 'X-Server-Host': host, 'X-Server-Time': String(time), 'X-Server-Signature': sig }, body: method === 'POST' ? raw : undefined });
  return { status: r.status, ...(await r.json()) };
}

step('a group is told; Discord is off');
const g = json('servers', 'group', String(stamp));
setConst('ONBOARDING_SERVERS_GROUP', String(g.group));
setConst('ONBOARDING_SERVERS_DISCORD', '0');
setConst('ONBOARDING_SERVERS_SILENT_DAYS', '3');
// This script runs the job 1 and 4 days ahead. The summary day is 3 days ahead, so those
// runs never send one of their own, whatever day the test runs on.
const today = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(new Date().toLocaleDateString('en-US', { timeZone: 'America/Chicago', weekday: 'short' }));
setConst('ONBOARDING_SERVERS_DAY', String(((today + 3) % 7) + 1));

step('a server with no key yet: its reports are refused');
const saved = json('servers', 'save', JSON.stringify({ ref: REF, label: `TrueNAS ${stamp}`, kind: 'truenas', note: 'test', active: 1 }));
assert.equal(saved.ok, true, JSON.stringify(saved));
assert.equal(json('servers', 'save', JSON.stringify({ ref: REF, label: 'Twin', kind: 'arch', note: '', active: 1 })).ok, false, 'an id is used once');
assert.equal(json('servers', 'save', JSON.stringify({ ref: 'Bad Id!', label: 'X', kind: 'arch', note: '', active: 1 })).ok, false);
assert.equal((await send({ pending: 1 }, { key: 'x'.repeat(48) })).status, 401);
assert.equal(json('servers', 'show', REF).state, 'new');

step('with its key: only its own signature, a fresh time, and POST');
const KEY = last(tick('servers', 'key', String(saved.id)));
assert.match(KEY, /^[0-9a-f]{48}$/);
assert.equal((await send({ pending: 1 }, { key: 'wrong-key-wrong-key-wrong-key-wrong-key' })).status, 401);
assert.equal((await send({ pending: 1 }, { key: KEY, time: Math.floor(Date.now() / 1000) - 3600 })).status, 401, 'an old report is refused');
assert.equal((await send({ pending: 1 }, { key: KEY, host: 'someone-else' })).status, 401, 'another server\'s name');
assert.equal((await send({ pending: 1 }, { key: KEY, method: 'GET' })).status, 405);

step('a report is kept and cleaned');
const r1 = await send({ os: 'TrueNAS-25.10.9', pending: 2, security: 0, reboot: false, important: ['TrueNAS 25.10.10 is available', '', 'x'.repeat(500)], apps: ['mariadb 1.1.30 -> 1.1.31'], last_update: 1797364778, note: 'bell\u0007 here' }, { key: KEY });
assert.equal(r1.status, 200, JSON.stringify(r1));
assert.match(r1.result, /kept: 2 updates waiting, 1 apps/);
let s = json('servers', 'show', REF);
assert.equal(s.state, 'updates');
assert.equal(s.data.important.length, 2, 'the empty line is dropped');
assert.ok(s.data.important[1].length <= 200, 'long lines are cut');
assert.equal(s.data.note, 'bell here', 'no control characters');
assert.equal(await count(g.email, 'Security updates on'), 0, 'nothing to say yet');

step('security updates: no notice of their own, they wait for the weekly summary');
assert.doesNotMatch((await send({ os: 'TrueNAS-25.10.9', pending: 1, security: 1, important: ['TrueNAS 25.10.10: fixes CVE-2026-1'] }, { key: KEY })).result, /told/);
assert.equal(json('servers', 'show', REF).state, 'security');
assert.deepEqual(json('servers', 'show', REF).flags, []);
await sleep(1000);
assert.equal((await mails(g.email)).length, 0, 'nobody is told right away');
assert.match(tick('servers', 'run', '0', 'force'), /weekly summary sent/);
const secDigest = await text(g.email, 'need');
assert.match(secDigest, new RegExp(`TrueNAS ${stamp} \\(${REF}\\): Security updates waiting`));
assert.match(secDigest, /CVE-2026-1[\s\S]*servers\.php/);
const digests = await count(g.email, 'need', 1);

step('a server that stops reporting: told once, and again when it is back');
await send({ os: 'TrueNAS-25.10.10', pending: 3, security: 0, apps: ['wiki 1 -> 2'] }, { key: KEY });
assert.match(tick('servers', 'run', '24'), /servers: \d+ checked|weekly/, 'one day later: still fine');
assert.equal(await count(g.email, `TrueNAS ${stamp} stopped reporting`), 0);
assert.match(tick('servers', 'run', String(4 * 24)), new RegExp(`${REF} silent`));
assert.equal(await count(g.email, `TrueNAS ${stamp} stopped reporting`, 1), 1);
assert.doesNotMatch(tick('servers', 'run', String(4 * 24 + 1)), new RegExp(`${REF} silent`), 'once');
assert.deepEqual(json('servers', 'show', REF).flags, ['silent']);
assert.match((await send({ os: 'TrueNAS-25.10.10', pending: 3 }, { key: KEY })).result, /told: back/);
assert.equal(await count(g.email, `TrueNAS ${stamp} is reporting again`, 1), 1);
assert.deepEqual(json('servers', 'show', REF).flags, []);

step('the weekly summary lists what is waiting');
assert.match(tick('servers', 'run', '0', 'force'), /weekly summary sent/);
assert.equal(await count(g.email, 'need', digests + 1), digests + 1);
const digest = await text(g.email, 'need');
assert.match(digest, new RegExp(`TrueNAS ${stamp} \\(${REF}\\): Updates waiting`));
assert.match(digest, /Updates waiting: 3/);

step('a server that is not checked: its reports are refused, nobody is told about it');
assert.equal(json('servers', 'save', JSON.stringify({ ref: REF, label: `TrueNAS ${stamp}`, kind: 'truenas', note: '', active: 0 }), String(saved.id)).ok, true);
assert.equal((await send({ pending: 1 }, { key: KEY })).status, 401);
assert.equal(json('servers', 'show', REF).state, 'off');

// Leave it checked and reporting for smoke-pages.sh.
json('servers', 'save', JSON.stringify({ ref: REF, label: `TrueNAS ${stamp}`, kind: 'truenas', note: '', active: 1 }), String(saved.id));
await send({ os: 'TrueNAS-25.10.10', pending: 0, security: 0, note: 'all current' }, { key: KEY });
setConst('ONBOARDING_SERVERS_GROUP', '');
setConst('ONBOARDING_SERVERS_DAY', '');
console.log('\nservers: all checks passed');
