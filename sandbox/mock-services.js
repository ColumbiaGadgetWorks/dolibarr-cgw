// Stand-ins for the AI gateway (LiteLLM) and the password vault (Vaultwarden), for the
// sandbox and the automated test: only the calls class/provisioner/litellm.class.php
// and vaultwarden.class.php make, answered the way the real ones answer.
//
//   LiteLLM      GET /key/list?key_alias=   POST /key/generate   POST /key/delete
//                key sandbox-litellm-key, team sandbox-team
//   Vaultwarden  POST /identity/connect/token   POST /api/public/organization/import
//                client id organization.sandbox, key sandbox-vault-key
//
// Control (for tests): GET /control shows keys, vault members and calls;
// POST /control {reset, fail: {status, times}}
const http = require('node:http');
const crypto = require('node:crypto');

const PORT = Number(process.env.PORT || 9100);
let state;
const reset = () => { state = { keys: [], vault: {}, calls: [], fail: { status: 0, times: 0 } }; };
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
  if (url.pathname === '/identity/connect/token') {
    if (b.grant_type !== 'client_credentials' || b.scope !== 'api.organization' || b.client_id !== 'organization.sandbox' || b.client_secret !== 'sandbox-vault-key') return send(res, 400, { message: 'Incorrect client_secret' });
    return send(res, 200, { access_token: 'sandbox-vault-token', expires_in: 3600, token_type: 'Bearer', scope: 'api.organization' });
  }
  if (url.pathname === '/api/public/organization/import') {
    if (bearer !== 'sandbox-vault-token') return send(res, 401, { message: 'Invalid claim' });
    if (b.overwriteExisting !== false) return send(res, 500, { message: 'this would remove everyone else' });
    for (const m of b.members) state.vault[m.email] = m.deleted ? 'revoked' : 'invited';
    res.writeHead(200);
    return res.end();
  }
  return send(res, 404, { detail: 'Not found' });
}).listen(PORT, () => console.log(`fake LiteLLM and Vaultwarden on :${PORT}`));
