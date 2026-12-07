// The generic browser driver of the browser tests (BrowserFlows::runFlows), and of the UX audit's harness: headless Chrome
// over the DevTools protocol (./cdp.mjs), offline. It opens each flow's page at each of its widths and plays its steps.
//   node flows.mjs <chrome> <plan.json>
// plan.json: { origin, cookie?, profile, out?, report?, flows: [{ name, path, widths?: [[w, h], ...], media?, steps: [...] }] }
// (media: the flow's prefers-color-scheme, 'light' by default or 'dark')
// Steps:
//   {js}                      runs an expression in the page (its promise awaited)
//   {click: sel, after?}      clicks the element (scrolled into view), then waits for htmx to settle
//   {wait: expr, ms?}         waits until the expression is true (an error in the report when it never is)
//   {type: text}              types into the focused element; {key: name, shift?, after?}; {tab: n, shift?}
//   {focus: sel}; {hover: sel}; {scroll: sel, to: 'top'|'bottom'|number}; {pause: ms}
//   {drag: sel, dx, dy?, after?}  presses the mouse on the element's centre (scrolled into view), moves it by dx, dy in
//                             steps, and lets go: real pointer events, so pointer capture works
//   {wheel: sel, dx?, dy?, after?} turns the mouse wheel over the element's centre (not scrolled into view first)
//   {shot: name}              a screenshot <out>/<name>-<width>.png (only when the plan names an out folder)
//   {probe: name, js}         records the expression's value as probes[<name>-<width>] (js2 or probeJs are read too)
//   {axe: name, rules: [id]}  records the violations of those axe rules (the vendored axe-core) as probes[<name>-<width>]
//   {copy: name}              records the dashes and exclamation marks in the text of #cc and #details, with a little of
//                             the text around each, as probes[<name>-<width>] (none: [])
//   {go: path|true}           opens a page (true: the flow's own again, a reload), at the same width
//   {spawn: [argv...]}        starts a process (a fixture that writes while the page is open); ended with the driver
// The report ({probes, errors, pageErrors, console, shots}) is printed as JSON, and written to plan.report when given (a
// plan of the UX audit's harness, with out and tag: to <out>/../report-<tag>.json, where its old driver wrote it).
import { writeFileSync, mkdirSync, readFileSync } from 'node:fs';
import { spawn as start } from 'node:child_process';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, planPath] = process.argv.slice(2);
const plan = JSON.parse(readFileSync(planPath, 'utf8'));
if (plan.out) mkdirSync(plan.out, { recursive: true });
const report = { shots: [], probes: {}, errors: [], pageErrors: [], console: [] };
const axeSource = readFileSync(new URL('./third-party/axe-core/axe.min.js', import.meta.url), 'utf8');
const children = new Set();
process.on('exit', () => { for (const c of children) { try { c.kill('SIGKILL'); } catch (e) {} } });
let browser = null, send, js, once;
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
const until = (expr, ms = 15000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const sleep = ms => new Promise(r => setTimeout(r, ms));
const codes = { Enter: 13, Escape: 27, Tab: 9, ArrowDown: 40, ArrowUp: 38, ArrowLeft: 37, ArrowRight: 39, Home: 36, End: 35, ' ': 32 };
async function key(k, shift = false) {
  const base = { key: k, code: k, windowsVirtualKeyCode: codes[k] || 0, modifiers: shift ? 8 : 0 };
  await send('Input.dispatchKeyEvent', k === 'Enter' ? { type: 'keyDown', text: '\r', unmodifiedText: '\r', ...base } : { type: 'rawKeyDown', ...base });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
}
async function go(path, w, h) {
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
  const load = once('Page.loadEventFired', null, 60000, 'load ' + path);
  const nav = await send('Page.navigate', { url: plan.origin + path });
  if (nav.errorText) throw new Error('navigate ' + path + ': ' + nav.errorText);
  await load;
  await until(settled, 10000);
  await until(`document.fonts ? document.fonts.status === 'loaded' : true`, 5000);
  await sleep(350);
}
async function shot(name, w) {
  if (!plan.out) return;
  await until(settled, 8000);
  await sleep(250);
  const file = `${plan.out}/${name}-${w}.png`;
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(file, Buffer.from(r.data, 'base64'));
  report.shots.push(file);
}
// The text of the command center and the views, with every dash and exclamation mark in it and a little text around each.
const COPY = `(() => {
  const out = [];
  for (const id of ['cc', 'details']) {
    const t = (document.getElementById(id) || {}).textContent || '';
    for (const m of t.matchAll(/[\\u2014\\u2013!]/g)) out.push(id + ': ' + t.slice(Math.max(0, m.index - 30), m.index + 30).replace(/\\s+/g, ' ').trim());
  }
  return out;
})()`;
async function axe(rules) {
  if (!(await js(`typeof window.axe === 'object'`))) await js(axeSource + '\n;true');
  return js(`axe.run(document, { runOnly: { type: 'rule', values: ${JSON.stringify(rules)} }, resultTypes: ['violations'] })
    .then(r => r.violations.map(v => ({ id: v.id, impact: v.impact, nodes: v.nodes.map(n => n.target.join(' ') + ' :: ' + (n.failureSummary || '').split('\\n').slice(1, 2).join(' ').slice(0, 160)) })))`);
}
async function step(s, w, h, flow) {
  if (s.probe) { report.probes[`${s.probe}-${w}`] = await js(s.js || s.js2 || s.probeJs); return; }
  if (s.axe) { report.probes[`${s.axe}-${w}`] = await axe(s.rules || []); return; }
  if (s.copy) { report.probes[`${s.copy}-${w}`] = await js(COPY); return; }
  if (s.go) { await go(s.go === true ? flow.path : s.go, w, h); return; }
  if (s.spawn) {
    const [cmd, ...args] = s.spawn;
    const c = start(cmd, args, { stdio: ['ignore', 'ignore', 'pipe'] });
    let err = '';
    c.stderr.on('data', d => { err += d; });
    c.on('exit', code => { children.delete(c); if (code) report.errors.push(`${flow.name}@${w}: ${cmd} ended ${code}: ${err.slice(0, 300)}`); });
    children.add(c);
    return;
  }
  if (s.js) return js(s.js);
  if (s.click) {
    const ok = await js(`(() => { const e = document.querySelector(${JSON.stringify(s.click)}); if (!e) return false; e.scrollIntoView({block:'center'}); e.click(); return true; })()`);
    if (!ok) report.errors.push(`${flow.name}@${w}: no ${s.click}`);
    await sleep(s.after ?? 400); await until(settled, 10000); return;
  }
  if (s.wait) { const ok = await until(s.wait, s.ms || 15000); if (!ok) report.errors.push(`${flow.name}@${w}: waited for ${s.wait}`); return; }
  if (s.focus) { await js(`(() => { const e = document.querySelector(${JSON.stringify(s.focus)}); if (e) { e.focus(); return true; } return false; })()`); return; }
  if (s.type !== undefined) { await send('Input.insertText', { text: s.type }); await sleep(150); return; }
  if (s.key) { await key(s.key, !!s.shift); await sleep(s.after ?? 300); return; }
  if (s.tab) { for (let i = 0; i < s.tab; i++) await key('Tab', !!s.shift); await sleep(200); return; }
  if (s.scroll) {
    await js(`(() => { const e = document.querySelector(${JSON.stringify(s.scroll)}); if (!e) return; const t = ${JSON.stringify(s.to)}; e.scrollTop = t === 'bottom' ? e.scrollHeight : (t === 'top' ? 0 : Number(t)); })()`);
    await sleep(250); return;
  }
  if (s.hover) {
    const box = await js(`(() => { const e = document.querySelector(${JSON.stringify(s.hover)}); if (!e) return null; e.scrollIntoView({block:'center'}); const r = e.getBoundingClientRect(); return {x: r.left + r.width/2, y: r.top + r.height/2}; })()`);
    if (box) await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: box.x, y: box.y });
    await sleep(300); return;
  }
  if (s.drag) {
    const at = await js(`(() => { const e = document.querySelector(${JSON.stringify(s.drag)}); if (!e) return null; e.scrollIntoView({block:'center', inline:'center'}); const r = e.getBoundingClientRect(); return {x: r.left + r.width/2, y: r.top + r.height/2}; })()`);
    if (!at) { report.errors.push(`${flow.name}@${w}: no ${s.drag}`); return; }
    const dx = Number(s.dx || 0), dy = Number(s.dy || 0), held = { button: 'left', buttons: 1 };
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: at.x, y: at.y });
    await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: at.x, y: at.y, clickCount: 1, ...held });
    for (let i = 1; i <= 8; i++) await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: at.x + dx * i / 8, y: at.y + dy * i / 8, ...held });
    await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: at.x + dx, y: at.y + dy, clickCount: 1, ...held });
    await sleep(s.after ?? 300); return;
  }
  if (s.wheel) {
    const at = await js(`(() => { const e = document.querySelector(${JSON.stringify(s.wheel)}); if (!e) return null; const r = e.getBoundingClientRect(); return {x: r.left + r.width/2, y: r.top + r.height/2}; })()`);
    if (!at) { report.errors.push(`${flow.name}@${w}: no ${s.wheel}`); return; }
    await send('Input.dispatchMouseEvent', { type: 'mouseWheel', x: at.x, y: at.y, deltaX: Number(s.dx || 0), deltaY: Number(s.dy || 0) });
    await sleep(s.after ?? 400); return;
  }
  if (s.pause) { await sleep(s.pause); return; }
  if (s.shot) return shot(s.shot, w);
  report.errors.push(`${flow.name}@${w}: unknown step ${JSON.stringify(s)}`);
}

try {
  browser = await launch(chrome, plan.profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') report.pageErrors.push((d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text);
    if (d.method === 'Runtime.consoleAPICalled' && ['error', 'warning'].includes(d.params.type)) report.console.push(d.params.args.map(a => a.value || a.description).join(' '));
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
  if (plan.cookie) await send('Network.setCookie', { name: 'sj_session', value: plan.cookie, url: plan.origin, httpOnly: true, sameSite: 'Lax' });
  for (const f of plan.flows) {
    for (const [w, h] of f.widths || [[1440, 900], [390, 844]]) {
      try {
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: f.media === 'dark' ? 'dark' : 'light' }] });
        await go(f.path, w, h);
        for (const s of f.steps) await step(s, w, h, f);
      } catch (e) { report.errors.push(`${f.name}@${w}: ${e.message}`); }
    }
  }
} catch (e) {
  report.errors.push('fatal: ' + e.message);
} finally {
  if (browser) await browser.close();
  for (const c of children) { try { c.kill('SIGKILL'); } catch (e) {} }
  const file = plan.report || (plan.out && plan.tag ? `${plan.out}/../report-${plan.tag}.json` : '');
  if (file) writeFileSync(file, JSON.stringify(report, null, 2));
  process.stdout.write(JSON.stringify(report) + '\n');
}
