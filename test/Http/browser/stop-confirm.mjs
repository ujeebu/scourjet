// Stop's confirm while the stream re-renders the controls (the bug: the confirm held a form the page had
// already replaced, so confirming sent nothing), and Stop's look beside its neighbours.
//   replaced: open Stop's confirm (#wb-chips, the command center), replace both controls regions as the stream does,
//             confirm: exactly one stop POST, and the state shows stopped; the same from the status line's Stop.
//   vanished: the form is gone and nothing replaces it: confirm sends nothing and the page says the search changed.
//   look:     Stop is as tall as Pause in both places, its caption centred, at 1440 and 390 px.
// Usage: node stop-confirm.mjs <chrome> <origin> <profileDir> <ccReplaced> <ctlReplaced> <vanished> <look> [--shots=<dir>]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, ccId, ctlId, goneId, lookId] = args.filter(a => !a.startsWith('--shots='));
const out = {};
let b = null;
const until = (expr, ms = 20000) => waitFor(() => b.js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
async function shot(name) {
  if (!shots) return;
  await until(settled, 5000);
  const r = await b.send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function go(id, w, h = 900) {
  await b.send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
  const load = b.once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await b.send('Page.navigate', { url: `${origin}/datasets/${id}` });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  await until(`!!window.sjConfirm && !!document.querySelector('#wb-chips .cc-cmd[data-cmd="stop"]') && ${settled}`);
}
// A click the way a person makes it (a trusted event at the button's centre).
async function click(sel) {
  const q = JSON.stringify(sel);
  // Where it is once the layout holds still, and only when it is the topmost thing at that point.
  const at = () => b.js(`(() => { const e = document.querySelector(${q}); if (!e) return null; const r = e.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
    const t = document.elementFromPoint(x, y); return t && (t === e || e.contains(t)) ? [x, y] : null; })()`);
  let last = '', r = null;
  await waitFor(async () => { await b.js(`document.querySelector(${q}) && document.querySelector(${q}).scrollIntoView({ block: 'center' })`); r = await at(); const k = JSON.stringify(r); const ok = r && k === last; last = k; return ok; }, 'a steady ' + sel, 20000, 100).catch(async e => { throw new Error(e.message + ' ' + await b.js(`(e => { const r = e.getBoundingClientRect(); const t = document.elementFromPoint(r.left + r.width/2, r.top + r.height/2); return JSON.stringify([r.left, r.top, innerWidth, innerHeight, t && t.outerHTML.slice(0, 200)]); })(document.querySelector(${q}))`)); });
  await b.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: r[0], y: r[1] });
  for (const type of ['mousePressed', 'mouseReleased']) await b.send('Input.dispatchMouseEvent', { type, x: r[0], y: r[1], button: 'left', clickCount: 1 });
}
const stopPosts = [];
// What the stream does to the controls: the same markup, drawn again, so every form on it is a new element.
const redraw = `(() => { for (const id of ['wb-chips', 'wb-ctl']) { const el = document.getElementById(id); if (!el) continue;
  const t = document.createElement('template'); t.innerHTML = el.outerHTML.trim(); const n = t.content.firstElementChild; el.replaceWith(n); window.htmx && htmx.process(n); } return true; })()`;
const posts = () => stopPosts.filter(p => p.id === current).length;
let current = '';

async function replaced(id, sel, name, viaJs) {
  current = id;
  await go(id, 1440);
  // The status line's controls sit in the frame's hidden store while the command center is on: its Stop is submitted from script.
  if (viaJs) await b.js(`document.querySelector(${JSON.stringify(sel)}).click()`); else await click(sel);
  if (!(await until(`!document.getElementById('sj-confirm').hidden`))) throw new Error('no confirm for ' + name + ' ' + await b.js(`JSON.stringify({hidden: document.getElementById('sj-confirm').hidden, el: (e => { const r = e.getBoundingClientRect(); const t = document.elementFromPoint(r.left + r.width/2, r.top + r.height/2); return [r.left, r.top, r.width, r.height, t && t.outerHTML.slice(0, 80)]; })(document.querySelector(${JSON.stringify(sel)}))})`));
  const held = await b.js(`document.querySelector(${JSON.stringify(sel)}).closest('form').isConnected`);
  await b.js(redraw);
  await click('#sj-confirm-ok');
  const stopped = await until(`(document.getElementById('wb-state') || {}).dataset && document.getElementById('wb-state').dataset.status !== 'running'`, 30000);
  await new Promise(r => setTimeout(r, 600));   // a second POST, if there were one, would have been sent by now
  out[name] = { held, posts: posts(), stopped, status: await b.js(`document.getElementById('wb-state').dataset.status`), pill: await b.js(`document.getElementById('wb-state').dataset.pill`),
    stopGone: await b.js(`!document.querySelector('#wb-chips .cc-cmd[data-cmd="stop"]')`) };
}

try {
  b = await launch(chrome, profile);
  await b.send('Page.enable');
  await b.send('Network.enable');
  await b.send('Page.addScriptToEvaluateOnNewDocument', { source: "try { localStorage.setItem('sj-onboard-dismissed', '1'); } catch (e) {}" });
  b.on(d => { if (d.method === 'Network.requestWillBeSent' && d.params.request.method === 'POST' && /\/search\/stop$/.test(d.params.request.url)) stopPosts.push({ id: (d.params.request.url.match(/datasets\/([^/]+)\//) || [])[1], url: d.params.request.url }); });

  await replaced(ccId, '#wb-chips .cc-cmd[data-cmd="stop"]', 'cc');
  await replaced(ctlId, '#wb-ctl .btn.stop', 'ctl', true);

  // Gone, and nothing takes its place (the run ended meanwhile): nothing is sent, the page says so.
  current = goneId;
  await go(goneId, 1440);
  await click('#wb-chips .cc-cmd[data-cmd="stop"]');
  await until(`!document.getElementById('sj-confirm').hidden`);
  await b.js(`document.querySelectorAll('form[data-confirm]').forEach(f => f.remove())`);
  await click('#sj-confirm-ok');
  const said = await until(`(t => t && !t.hidden && /changed/.test(t.textContent))(document.getElementById('sj-toast'))`, 5000);
  await new Promise(r => setTimeout(r, 600));
  out.vanished = { posts: posts(), said, text: await b.js(`(document.getElementById('sj-toast') || {}).textContent || ''`), status: await b.js(`document.getElementById('wb-state').dataset.status`) };

  // Stop beside its neighbours: the same height, the caption in the middle.
  out.look = {};
  for (const w of [1440, 390]) {
    await go(lookId, w);
    await until(`!!document.querySelector('#wb-ctl .btn.stop')`);
    await b.js(`(() => { const st = document.createElement('style'); st.textContent = '.cc-kept { display: block !important; position: fixed; right: 12px; top: 70px; z-index: 50; background: #fff; padding: 8px; border: 1px solid #ccc }'; document.head.append(st); })()`);   // show the status line's controls, to measure and draw them
    out.look[w] = await b.js(`(() => {
      const box = e => { const r = e.getBoundingClientRect(); return { h: Math.round(r.height * 10) / 10, top: r.top, bottom: r.bottom }; };
      const cap = e => { const rg = document.createRange(); rg.selectNodeContents(e); const t = rg.getBoundingClientRect(), r = e.getBoundingClientRect();
        const cs = getComputedStyle(e); const inner = [r.top + parseFloat(cs.borderTopWidth) + parseFloat(cs.paddingTop), r.bottom - parseFloat(cs.borderBottomWidth) - parseFloat(cs.paddingBottom)];
        return Math.round(Math.abs((t.top + t.bottom) / 2 - (r.top + r.bottom) / 2) * 10) / 10; };
      const q = s => document.querySelector(s);
      const cc = [...document.querySelectorAll('#wb-chips .cc-cmd')].filter(e => e.getClientRects().length), stopCc = q('#wb-chips .cc-cmd[data-cmd="stop"]');
      const ctlStop = q('#wb-ctl .btn.stop'), pause = q('#wb-ctl .btn:not(.stop)');
      return { ccStop: box(stopCc), ccOthers: cc.filter(e => e !== stopCc).map(e => box(e).h), ccOff: cap(stopCc),
        ctlVisible: ctlStop.getClientRects().length > 0, ctlStop: box(ctlStop), ctlPause: pause && pause.getClientRects().length ? box(pause) : null, ctlOff: cap(ctlStop),
        css: [ctlStop, pause, stopCc].filter(Boolean).map(e => { const c = getComputedStyle(e), f = e.closest('form'), fc = getComputedStyle(f); return { cls: e.className, h: c.height, pad: c.paddingTop + ' ' + c.paddingBottom, lh: c.lineHeight, fs: c.fontSize, d: c.display, ai: c.alignItems, mh: c.minHeight, form: fc.display + ' ' + Math.round(f.getBoundingClientRect().height) }; }) }; })()`);
    await shot(`running-${w}`);
    // While its request is out (Stopping…), as tall as before.
    out.look[w].busy = await b.js(`(() => { const a = document.querySelector('#wb-chips .cc-cmd[data-cmd="stop"]'), c = document.querySelector('#wb-ctl .btn.stop'), p = document.querySelector('#wb-chips .cc-cmd[data-cmd="pause"]');
      sjBusy.start(a, 'Stopping…'); sjBusy.start(c, 'Stopping…');
      const h = e => Math.round(e.getBoundingClientRect().height * 10) / 10;
      return { cc: h(a), ccPause: h(p), ctl: h(c), ctlPause: h(document.querySelector('#wb-ctl .btn:not(.stop)')) }; })()`);
    await shot(`running-${w}-stopping`);
    // The confirm itself: its Stop and Keep running are as tall as each other.
    await b.js(`document.querySelectorAll('.is-busy').forEach(sjBusy.stop)`);
    await click('#wb-chips .cc-cmd[data-cmd="stop"]');
    await until(`!document.getElementById('sj-confirm').hidden`);
    out.look[w].confirm = await b.js(`(() => { const r = e => { const x = e.getBoundingClientRect(); return { h: Math.round(x.height * 10) / 10, top: Math.round(x.top) }; };
      const o = document.getElementById('sj-confirm-ok'), c = document.getElementById('sj-confirm-cancel'); return { ok: r(o), cancel: r(c), okText: o.textContent, okCls: o.className, cancelCls: c.className }; })()`);
    await shot(`confirm-${w}`);
    await click('#sj-confirm-cancel');
  }
  console.log(JSON.stringify(out));
} catch (e) {
  console.log(JSON.stringify({ error: e.message, out }));
} finally {
  if (b) await b.close();
}
