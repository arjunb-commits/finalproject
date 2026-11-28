// All server calls. Returns {ok, status, data|error}; never throws, so the UI can report failures truthfully.
// Connectivity: a network failure or a 503/504 marks the server "offline"; any answer below 500 marks it "online".
// The app subscribes with onNet() to show the "not saved" notice and to recover when the server returns.
export const net = { offline: false };
const subs = [];
export const onNet = fn => { subs.push(fn); };
function setOffline(off) { if (net.offline !== off) { net.offline = off; subs.forEach(f => f(off)); } }

export async function api(path, body) {
  const opt = body === undefined
    ? { credentials: 'same-origin' }
    : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
  let res;
  try { res = await fetch('api/' + path, opt); }
  catch (e) { setOffline(true); return { ok: false, status: 0, error: { code: 'network', message: 'Cannot reach the server.' } }; }
  let j;
  try { j = await res.json(); }
  catch (e) { j = { ok: false, error: { code: 'bad_response', message: 'The server sent an unexpected reply.' } }; }
  setOffline(res.status === 503 || res.status === 504);
  return { ...j, status: res.status };
}

/** True when a failed call is worth retrying later (server unreachable or database down), not a rejected request. */
export const retryable = r => !r.ok && (r.status === 0 || r.status === 503 || r.status === 504);
