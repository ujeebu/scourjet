// Clicks the workbook's export links in headless Chrome against a real server (php -S, started by
// ExportDownloadBrowserTest) and records what the browser itself did: every download it began and
// finished, in any of its pages (Browser.setDownloadBehavior), the page's address before and after,
// the busy state and the message. Chrome and the waits: cdp.mjs; every wait ends on an event or a
// condition, never on a fixed delay.
// Usage: node export-download.mjs <chrome> <workbookUrl> <profileDir> <downloadDir>
import { launch, until } from './cdp.mjs';

const [chrome, url, profile, downloads] = process.argv.slice(2);
const out = { downloads: [] };
let page = null;
try {
  page = await launch(chrome, profile);
  const { send, js, once, browser } = page;
  browser.on(d => {
    if (d.method === 'Browser.downloadWillBegin') out.downloads.push({ url: d.params.url, name: d.params.suggestedFilename, guid: d.params.guid, state: 'begun' });
    if (d.method === 'Browser.downloadProgress' && d.params.state !== 'inProgress') {
      const dl = out.downloads.find(x => x.guid === d.params.guid); if (dl) { dl.state = d.params.state; dl.bytes = d.params.receivedBytes; }
    }
  });
  await browser.send('Browser.setDownloadBehavior', { behavior: 'allow', downloadPath: downloads, eventsEnabled: true });
  await send('Page.enable'); await send('Runtime.enable');
  const loaded = once('Page.loadEventFired', null, 90000, 'the workbook to load');
  const nav = await send('Page.navigate', { url });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await loaded;
  // Loaded, with the app's scripts in place (sj.js handles the export click) and the Done strip shown.
  await until(() => js(`document.readyState === 'complete' && !!window.sjBusy && !!window.sjBusy.download && !!document.querySelector('#wb-strip a[data-export-link]')`),
    "the workbook's scripts and its Done strip", 30000);
  out.before = await js('location.href');

  const q = (selector) => `document.querySelector(${JSON.stringify(selector)})`;
  const exportOnce = async (selector, label) => {
    const n = out.downloads.length;
    out[label + 'Busy'] = await js(`(() => { const a = ${q(selector)}; a.click(); return a.className + '|' + a.textContent.trim() + '|' + a.getAttribute('href'); })()`);
    // The browser's download, begun and then finished (or failed: recorded as such, for the test to say).
    await until(() => out.downloads.length > n && out.downloads[n].state !== 'begun', 'the ' + label + ' download to finish', 90000);
    // The busy state ends when the page sees the answer's sj_dl cookie (or after its own minute).
    await until(async () => !(await js(`${q(selector)}.classList.contains('is-busy')`)), 'the ' + label + ' link to stop being busy', 90000);
    out[label + 'After'] = await js(`({ cls: ${q(selector)}.className, toast: (document.getElementById('sj-toast') || {}).textContent || '', href: location.href })`);
  };
  await exportOnce('#wb-strip a[data-export-link]', 'strip');
  // The success message leaves by itself (after 4 s); the next one is then the Excel export's own.
  await until(() => js(`(document.getElementById('sj-toast') || {}).hidden !== false`), 'the first message to leave', 30000);
  await js(`(document.getElementById('sj-toast') || {}).textContent = ''`);
  await js(`document.querySelector('[data-menu-target="#export-menu"]').click()`);
  await until(() => js(`!document.getElementById('export-menu').hidden`), 'the Export menu to open', 15000);
  await exportOnce('#export-menu a[data-export-fmt="xlsx"]', 'xlsx');
} catch (e) { out.error = String(e && e.stack || e); }
console.log(JSON.stringify(out));
if (page) await page.close();
process.exit(0);
