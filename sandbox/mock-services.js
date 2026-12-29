// Stand-ins for the AI gateway (LiteLLM) and the password vault (Vaultwarden), for the
// sandbox and the automated test: only the calls class/provisioner/litellm.class.php
// and vaultwarden.class.php make, answered the way the real ones answer.
//
//   LiteLLM      GET /key/list?key_alias=   POST /key/generate   POST /key/delete
//                key sandbox-litellm-key, team sandbox-team
//   Vaultwarden  POST /identity/connect/token   POST /api/public/organization/import
//                client id organization.sandbox, key sandbox-vault-key
//                and what the vault helper calls (vaulthelper.class.php), with real encryption:
//                its organization's members are in members, invitation token sandbox-invite
//
// Control (for tests): GET /control shows keys, vault members and calls;
// POST /control {reset, fail: {status, times}, member: {email, ...changes}} (a public key is made for accepted: true)
const http = require('node:http');
const crypto = require('node:crypto');

const PORT = Number(process.env.PORT || 9100);
let state;
const ORG = '11111111-1111-4111-8111-111111111111';
const COLLECTION = '22222222-2222-4222-8222-222222222222';
const HELPER = '33333333-3333-4333-8333-333333333333';
const orgKey = crypto.randomBytes(64);
const privates = {}; // Members' private keys, to open what the helper hands them
const oaep = (key) => ({ key, padding: crypto.constants.RSA_PKCS1_OAEP_PADDING });
const publicKey = (b64) => crypto.createPublicKey({ key: Buffer.from(b64, 'base64'), format: 'der', type: 'spki' });
const seal = (t) => {
  const iv = crypto.randomBytes(16);
  const c = crypto.createCipheriv('aes-256-cbc', orgKey.subarray(0, 32), iv);
  const ct = Buffer.concat([c.update(t), c.final()]);
  return `2.${[iv, ct, crypto.createHmac('sha256', orgKey.subarray(32)).update(iv).update(ct).digest()].map((x) => x.toString('base64')).join('|')}`;
};
const reset = () => { state = { keys: [], vault: {}, groups: {}, calls: [], fail: { status: 0, times: 0 }, members: [{ id: HELPER, userId: 'helper', email: 'vaulthelper@example.org', type: 1, status: 0, collections: [], groups: [] }] }; };
reset();

const send = (res, code, obj) => {
  res.writeHead(code, { 'content-type': 'application/json' });
  res.end(JSON.stringify(obj));
};
async function text(req) {
  let d = '';
  for await (const c of req) d += c;
  return d;
}

http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://localhost');
  const raw = await text(req);
  const form = (req.headers['content-type'] || '').includes('form-urlencoded');
  let b = {};
  try { b = form ? Object.fromEntries(new URLSearchParams(raw)) : JSON.parse(raw || '{}'); } catch { return send(res, 400, { detail: 'bad body' }); }
  if (url.pathname === '/control') {
    if (b.reset) reset();
    if (b.fail) state.fail = b.fail;
    if (b.member) {
      const m = state.members.find((x) => x.email === b.member.email);
      if (b.member.accepted) {
        const pair = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
        privates[m.id] = pair.privateKey;
        m.publicKey = pair.publicKey.export({ format: 'der', type: 'spki' }).toString('base64');
        m.status = 1;
      } else Object.assign(m, b.member);
    }
    return send(res, 200, state);
  }
  state.calls.push(`${req.method} ${url.pathname}`);
  if (state.fail.times > 0) {
    state.fail.times--;
    return send(res, state.fail.status, { detail: 'Simulated failure' });
  }
  const bearer = (req.headers.authorization || '').replace(/^Bearer /, '');
  if (url.pathname.startsWith('/key/')) {
    if (bearer !== 'sandbox-litellm-key') return send(res, 401, { error: { message: 'Authentication Error, Invalid proxy server token passed' } });
    if (url.pathname === '/key/list') {
      const a = url.searchParams.get('key_alias');
      const keys = state.keys.filter((k) => !a || k.key_alias === a).map(({ key, ...k }) => k);
      return send(res, 200, { keys, total_count: keys.length, current_page: 1, total_pages: 1 });
    }
    if (url.pathname === '/key/generate') {
      if (b.team_id !== 'sandbox-team') return send(res, 401, { error: { message: 'User does not belong to team' } });
      if (state.keys.some((k) => k.key_alias === b.key_alias)) return send(res, 400, { error: { message: `Key with alias '${b.key_alias}' already exists.` } });
      const key = `sk-${crypto.randomBytes(12).toString('hex')}`;
      state.keys.push({ key, token: crypto.createHash('sha256').update(key).digest('hex'), key_alias: b.key_alias, team_id: b.team_id, models: b.models, metadata: b.metadata });
      return send(res, 200, { key, key_alias: b.key_alias });
    }
    if (url.pathname === '/key/delete') {
      state.keys = state.keys.filter((k) => !b.keys.includes(k.token));
      return send(res, 200, { deleted_keys: b.keys });
    }
  }
  const helper = state.members[0];
  if (url.pathname === '/identity/accounts/register/finish') {
    if (b.orgInviteToken !== 'sandbox-invite' || b.organizationUserId !== HELPER || b.email !== helper.email || helper.publicKey) return send(res, 400, { message: 'Registration not allowed or user already exists' });
    Object.assign(helper, { publicKey: b.userAsymmetricKeys.publicKey, hash: b.masterPasswordHash });
    return send(res, 200, { object: 'registerFinish' });
  }
  if (url.pathname === '/identity/connect/token' && (b.grant_type === 'password' || b.scope === 'api')) {
    const good = b.grant_type === 'password' ? b.username === helper.email && b.password === helper.hash : b.client_id === 'user.helper' && b.client_secret === 'sandbox-helper-key';
    return good && b.device_identifier ? send(res, 200, { access_token: 'sandbox-helper-token' }) : send(res, 400, { message: 'Incorrect client_secret' });
  }
  if (bearer === 'sandbox-helper-token') {
    const path = url.pathname.replace(`/api/organizations/${ORG}`, '');
    const call = `${req.method} ${path}`;
    if (call === 'GET /api/accounts/profile') {
      return send(res, 200, { id: 'helper', organizations: [{ id: ORG, name: 'Sandbox members', status: helper.status, type: helper.type, key: helper.publicKey ? `4.${crypto.publicEncrypt(oaep(publicKey(helper.publicKey)), orgKey).toString('base64')}` : '' }] });
    }
    if (call === 'POST /api/accounts/api-key') return send(res, b.masterPasswordHash === helper.hash ? 200 : 400, { apiKey: 'sandbox-helper-key' });
    if (call === `POST /users/${HELPER}/accept`) { helper.status = 1; return send(res, 200, {}); }
    if (helper.status !== 2) return send(res, 401, { message: 'The current user is not member of the organization' });
    if (call === 'GET /collections') return send(res, 200, { data: [{ id: COLLECTION, name: seal('Wifi and doors') }] });
    if (call === 'GET /users') return send(res, 200, { data: state.members });
    if (call === 'POST /users/invite') {
      for (const email of b.emails) state.members.push({ id: crypto.randomUUID(), userId: crypto.randomUUID(), email, type: b.type, status: 0, collections: b.collections, groups: b.groups });
      return send(res, 200, {});
    }
    const user = path.match(/^\/api\/users\/([^/]+)\/public-key$/);
    if (user) {
      const m = state.members.find((x) => x.userId === user[1]);
      return m && m.publicKey ? send(res, 200, { publicKey: m.publicKey }) : send(res, 404, { message: 'User has no public_key' });
    }
    const one = path.match(/^\/users\/([^/]+)(?:\/(revoke|restore|reinvite|confirm))?$/);
    const m = one && state.members.find((x) => x.id === one[1]);
    if (m) {
      if (!one[2]) Object.assign(m, { collections: b.collections, groups: b.groups });
      if (one[2] === 'revoke') Object.assign(m, { was: m.status, status: -1 });
      if (one[2] === 'restore') m.status = m.was;
      if (one[2] === 'reinvite') m.reinvited = (m.reinvited || 0) + 1;
      if (one[2] === 'confirm') {
        if (m.status !== 1) return send(res, 400, { message: 'User in invalid state' });
        const got = crypto.privateDecrypt(oaep(privates[m.id]), Buffer.from(b.key.slice(2), 'base64'));
        Object.assign(m, { status: 2, canRead: got.equals(orgKey) });
      }
      return send(res, 200, {});
    }
  }
  if (url.pathname === '/identity/connect/token') {
    if (b.grant_type !== 'client_credentials' || b.scope !== 'api.organization' || b.client_id !== 'organization.sandbox' || b.client_secret !== 'sandbox-vault-key') return send(res, 400, { message: 'Incorrect client_secret' });
    return send(res, 200, { access_token: 'sandbox-vault-token', expires_in: 3600, token_type: 'Bearer', scope: 'api.organization' });
  }
  if (url.pathname === '/api/public/organization/import') {
    if (bearer !== 'sandbox-vault-token') return send(res, 401, { message: 'Invalid claim' });
    if (b.overwriteExisting !== false) return send(res, 500, { message: 'this would remove everyone else' });
    for (const m of b.members) state.vault[m.email] = m.deleted ? 'revoked' : 'invited';
    // Like the real one: a group's members become exactly the list sent.
    for (const g of b.groups) state.groups[g.externalId] = { name: g.name, members: g.memberExternalIds };
    res.writeHead(200);
    return res.end();
  }
  return send(res, 404, { detail: 'Not found' });
}).listen(PORT, () => console.log(`fake LiteLLM and Vaultwarden on :${PORT}`));
