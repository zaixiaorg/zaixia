/**
 * 在下 · 扩展弹窗逻辑
 * 作者：Holin
 */

const $ = (s) => document.querySelector(s);
const DEFAULTS = { port: 18930, takeover: true, sniff: true };

let tabId = -1;
let found = [];

const fmtSize = (n) => {
  if (!n || n < 1024) return n ? n + ' B' : '未知大小';
  const u = ['KB', 'MB', 'GB', 'TB'];
  let v = n / 1024, i = 0;
  while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
  return (v >= 100 ? v.toFixed(0) : v.toFixed(1)) + ' ' + u[i];
};

const fmtSpeed = (bps) => {
  if (!bps || bps < 1024) return '0 B/s';
  const u = ['KB/s', 'MB/s', 'GB/s'];
  let v = bps / 1024, i = 0;
  while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
  return (v >= 100 ? v.toFixed(0) : v.toFixed(1)) + ' ' + u[i];
};

const nameOf = (url) => {
  try {
    const u = new URL(url);
    const last = decodeURIComponent(u.pathname.split('/').filter(Boolean).pop() || u.hostname);
    return last.length > 52 ? last.slice(0, 49) + '…' : last;
  } catch { return url.slice(0, 52); }
};

async function send(msg) {
  return new Promise((res) => chrome.runtime.sendMessage(msg, (r) => res(r || {})));
}

async function refreshStats() {
  const r = await send({ type: 'online' });
  const dot = $('#dot');
  if (!r.online) {
    dot.className = 'dot off';
    $('#state').textContent = '未连接 · 请先启动软件';
    $('#speed').textContent = '—';
    $('#running').textContent = '—';
    $('#total').textContent = '—';
    return;
  }
  dot.className = 'dot ok';
  $('#state').textContent = '已连接 · 127.0.0.1';
  const d = r.data || {};
  $('#speed').textContent = fmtSpeed(d.speed || 0);
  $('#running').textContent = (d.downloading || 0) + ' 个';
  $('#total').textContent = (d.total || 0) + ' 个';
}

function renderList() {
  const ul = $('#list');
  ul.innerHTML = '';
  $('#empty').hidden = found.length > 0;
  $('#all').hidden = found.length === 0;
  for (const f of found) {
    const li = document.createElement('li');

    const ico = document.createElement('div');
    ico.className = 'ico';
    // 徽标只放 3~4 个字符，"torrent" 这种长后缀会顶破格子
    ico.textContent = (f.ext || '?').slice(0, 4);

    const meta = document.createElement('div');
    meta.className = 'meta';
    const b = document.createElement('b');
    b.textContent = nameOf(f.url);
    const i = document.createElement('i');
    i.textContent = fmtSize(f.size) + (f.type ? ' · ' + f.type : '');
    meta.append(b, i);

    const btn = document.createElement('button');
    btn.textContent = '下载';
    btn.onclick = async () => {
      btn.disabled = true;
      btn.textContent = '…';
      const r = await send({ type: 'push', urls: [f.url] });
      btn.textContent = r.ok ? '已发送' : '失败';
      setTimeout(() => { btn.disabled = false; btn.textContent = '下载'; }, 1600);
    };

    li.append(ico, meta, btn);
    ul.append(li);
  }
}

async function boot() {
  const c = await chrome.storage.local.get(DEFAULTS);
  $('#takeover').checked = c.takeover !== false;
  $('#sniff').checked = c.sniff !== false;

  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  tabId = tab?.id ?? -1;
  if (tabId >= 0) {
    const r = await send({ type: 'found', tabId });
    found = r.list || [];
  }
  renderList();
  await refreshStats();
}

$('#go').onclick = async () => {
  const url = $('#url').value.trim();
  if (!url) return;
  const btn = $('#go');
  btn.disabled = true;
  const r = await send({ type: 'push', urls: [url] });
  btn.textContent = r.ok ? '已发送' : '失败';
  if (r.ok) $('#url').value = '';
  setTimeout(() => { btn.disabled = false; btn.textContent = '下载'; }, 1500);
  if (!r.ok) $('#state').textContent = r.first || '发送失败';
  await refreshStats();
};

$('#url').addEventListener('keydown', (e) => {
  if (e.key === 'Enter') $('#go').click();
});

$('#all').onclick = async () => {
  if (!found.length) return;
  const btn = $('#all');
  btn.disabled = true;
  btn.textContent = '发送中…';
  const r = await send({ type: 'push', urls: found.map((f) => f.url) });
  btn.textContent = `已发送 ${r.ok}/${r.total}`;
  setTimeout(() => { btn.disabled = false; btn.textContent = '全部交给在下'; }, 1800);
  await refreshStats();
};

$('#clear').onclick = async () => {
  await send({ type: 'clear', tabId });
  found = [];
  renderList();
};

$('#takeover').onchange = (e) => chrome.storage.local.set({ takeover: e.target.checked });
$('#sniff').onchange = (e) => chrome.storage.local.set({ sniff: e.target.checked });

boot();
setInterval(refreshStats, 2000);
