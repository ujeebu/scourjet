// What the browser drivers (export-download.mjs, setup-apply.mjs and the others here) share: headless
// Chrome on a fresh profile, its first page over the DevTools protocol, and waits that end on an
// event or a condition, never on a fixed delay. Each wait has a deadline sized for a loaded machine
// (the regression gate runs its checks side by side, often beside a second gate or a live pass);
// one that passes throws an error naming what it waited for, so the test fails saying why instead
// of reading a page that was not ready. No dependencies: Node's own fetch and WebSocket.
import { spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';

// --proxy-server to a closed port: the browser reaches the test's own server (loopback is never
// proxied) and nothing else. Chrome fetches things for itself while a test runs, which
// --disable-background-networking does not stop: its Optimization Guide asks Google which models
// to download and fetches each (18 MB and more) from optimizationguide-pa.googleapis.com/downloads
// through the download manager, so it lands in the directory a test set for its downloads, as
// downloads.html (or downloads.html.crdownload, cut off). Whether one lands depends on how long
// Chrome lives and on Google's answer: a loaded machine, a slower test, a third file.
// --password-store=basic: no system keyring. Otherwise Chrome asks the desktop's Secret Service
// over D-Bus for the key of its cookie store and, where nothing answers (a server, a CI box), holds
// the page's first request until D-Bus gives up, up to 25 s later; how long depends on what other
// Chromes on the machine asked before, so it varies with the load.
const FLAGS = ['--headless=new', '--no-sandbox', '--disable-gpu', '--no-first-run', '--disable-extensions',
  '--disable-background-networking', '--proxy-server=http://127.0.0.1:9', '--password-store=basic'];

// A Chrome this driver started never outlives it, however it ends (timeout sends SIGTERM).
const started = new Set();
process.on('exit', () => { for (const p of started) { try { p.kill('SIGKILL'); } catch (e) {} } });
process.on('SIGTERM', () => process.exit(143));

/** Polls fn (sync or async) until it returns something truthy, and returns that; throws after ms. */
export async function until(fn, what, ms = 30000, every = 50) {
  const end = Date.now() + ms;
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() >= end) throw new Error(`waited ${ms / 1000} s for ${what}`);
    await sleep(every);
  }
}

/** Resolves as p does, or throws (naming what) when ms pass first. */
export async function within(p, what, ms) {
  let t;
  const late = new Promise((_, rej) => { t = setTimeout(() => rej(new Error(`waited ${ms / 1000} s for ${what}`)), ms); });
  try { return await Promise.race([p, late]); } finally { clearTimeout(t); }
}

/** One DevTools connection: { send, js, on, once, close }. */
async function connect(wsUrl) {
  const ws = new WebSocket(wsUrl);
  await within(new Promise((res, rej) => {
    ws.addEventListener('open', res, { once: true });
    ws.addEventListener('error', () => rej(new Error('the DevTools connection failed')), { once: true });
  }), 'the DevTools connection', 30000);
  let id = 0;
  const waiters = new Map(), listeners = new Set();
  ws.addEventListener('message', m => {
    const d = JSON.parse(m.data);
    if (d.id && waiters.has(d.id)) { const w = waiters.get(d.id); waiters.delete(d.id); d.error ? w.rej(new Error(w.method + ': ' + d.error.message)) : w.res(d.result); return; }
    if (d.method) for (const f of [...listeners]) f(d);
  });
  ws.addEventListener('close', () => { for (const w of waiters.values()) w.rej(new Error('the DevTools connection closed')); waiters.clear(); });
  const send = (method, params = {}) => new Promise((res, rej) => { const n = ++id; waiters.set(n, { res, rej, method }); ws.send(JSON.stringify({ id: n, method, params })); });
  const js = async (expr) => {
    const r = await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true });
    if (r.exceptionDetails) throw new Error('page script: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
    return r.result.value;
  };
  const on = (fn) => { listeners.add(fn); return () => listeners.delete(fn); };
  // The next such event, taken before the action that causes it.
  const once = (method, test, ms, what) => {
    let off;
    const p = within(new Promise(res => { off = on(d => { if (d.method === method && (!test || test(d.params))) res(d.params); }); }), what || method, ms)
      .finally(() => off());
    p.catch(() => {});   // taken before it is awaited: a deadline passing meanwhile is no unhandled rejection
    return p;
  };
  return { send, js, on, once, close: () => { try { ws.close(); } catch (e) {} } };
}

/**
 * Starts Chrome and connects to its first page: { send, js, on, once, browser, close }, the page's
 * connection (send a command, js an expression's value with promises awaited, on every event,
 * once the next event of a kind) plus browser, the connection to the browser itself (what no one
 * page sees: Browser.* downloads, targets), and close(), which ends Chrome and waits for its exit.
 */
export async function launch(chrome, profile) {
  const proc = spawn(chrome, [...FLAGS, '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'], { stdio: 'ignore' });
  started.add(proc);
  let exited = null;
  const gone = new Promise(r => proc.once('exit', (code, signal) => { exited = signal || String(code); started.delete(proc); r(); }));
  const conns = [];
  // Asked to quit (Browser.close), Chrome removes its own lock and socket files; a killed one
  // leaves its socket folder in TMPDIR. Killed when it has not exited 10 s later.
  const close = async () => {
    if (conns.length && exited === null) {
      conns[0].send('Browser.close').catch(() => {});
      await within(gone, 'Chrome to quit', 10000).catch(() => {});
    }
    for (const c of conns) c.close();
    if (exited === null) proc.kill('SIGKILL');
    await within(gone, 'Chrome to exit', 15000).catch(() => {});
  };
  const alive = () => { if (exited !== null) throw new Error('Chrome exited (' + exited + ') before it was ready'); };
  try {
    // Chrome writes the port and the browser's own path once its DevTools server listens; a read
    // can catch the file half written.
    const [port, path] = await until(() => {
      alive();
      try { const [p, b] = readFileSync(profile + '/DevToolsActivePort', 'utf8').split('\n'); return /^\d+$/.test(p) && /^\/devtools\/browser\//.test(b || '') ? [p, b] : null; } catch (e) { return null; }
    }, 'Chrome to listen (DevToolsActivePort)', 60000);
    const target = await until(async () => {
      alive();
      try { return (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find(t => t.type === 'page'); } catch (e) { return null; }
    }, "Chrome's first page", 30000, 100);
    const browser = await connect(`ws://127.0.0.1:${port}${path.trim()}`);
    conns.push(browser);
    const page = await connect(target.webSocketDebuggerUrl);
    conns.push(page);
    return { ...page, browser, close };
  } catch (e) {
    await close();
    throw e;
  }
}
