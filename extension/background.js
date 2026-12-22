/**
 * 在下 · 浏览器下载接管（MV3 service worker）
 * 作者：Holin
 *
 * 三件事：
 *   1. 右键把链接 / 视频 / 选中文字发给本机的「在下」（127.0.0.1:18930）
 *   2. 监听网页请求，嗅探 torrent / 媒体 / 压缩包这类可下载资源，徽标显示数量
 *   3. 接管浏览器原生下载：取消掉，改由「在下」下（按扩展名白名单，避免抢小图小文件）
 */

const DEFAULTS = { port: 18930, takeover: true, sniff: true };

/** 值得接管的下载类型。白名单而不是黑名单：宁可漏，也别把每张图片都抢走。 */
const TAKEOVER_EXT = [
  'torrent', 'zip', 'rar', '7z', 'tar', 'gz', 'iso', 'img', 'bin',
  'mkv', 'mp4', 'avi', 'mov', 'wmv', 'flv', 'webm', 'm4v',
  'exe', 'msi', 'apk', 'dmg', 'pkg', 'deb', 'rpm',
  'mp3', 'flac', 'wav', 'ape',
  'pdf', 'epub', 'mobi'
];

/** 嗅探展示的类型（比接管宽一点，只做提示不抢） */
const SNIFF_RE = new RegExp(
  '\\.(' + TAKEOVER_EXT.concat(['m3u8', 'mpd', 'ass', 'srt', 'docx', 'xlsx', 'pptx']).join('|') + ')([?#]|$)',
  'i'
);

const extOf = (url) => {
  try {
    const p = new URL(url).pathname;
    const m = p.match(/\.([a-z0-9]{1,5})$/i);
    return m ? m[1].toLowerCase() : '';
  } catch { return ''; }
};

async function cfg() {
  const s = await chrome.storage.local.get(DEFAULTS);
  return Object.assign({}, DEFAULTS, s);
}

async function base() {
  const c = await cfg();
  return `http://127.0.0.1:${c.port}`;
}

/** 探活：300ms 超时，避免浏览器下载被我们拖慢。结果缓存 4 秒。 */
let _aliveAt = 0;
let _alive = false;
async function alive() {
  const now = Date.now();
  if (now - _aliveAt < 4000) return _alive;
  _aliveAt = now;
  try {
    const ac = new AbortController();
    const t = setTimeout(() => ac.abort(), 300);
    const r = await fetch((await base()) + '/api/app/overview', { signal: ac.signal, cache: 'no-store' });
    clearTimeout(t);
    _alive = r.ok;
  } catch { _alive = false; }
  return _alive;
}

/** 统一走后端 /api/v1/tasks。返回 {ok, msg}，不抛异常，调用方只管提示。 */
async function pushTask(url, name) {
  if (!url) return { ok: false, msg: '空链接' };
  if (/^(blob|data|chrome|edge|about|javascript):/i.test(url)) {
    return { ok: false, msg: '这类链接无法交给下载器' };
  }
  try {
    const r = await fetch((await base()) + '/api/v1/tasks', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ req: { url }, opts: {} })
    });
    const j = await r.json();
    if (j && j.code !== 0) return { ok: false, msg: j.msg || ('错误码 ' + j.code) };
    return { ok: true, msg: '已加入下载' };
  } catch (e) {
    return { ok: false, msg: '连不上「在下」，确认软件已启动' };
  }
}

function toast(title, message) {
  try {
    chrome.notifications.create({
      type: 'basic',
      iconUrl: 'icons/icon128.png',
      title,
      message: message.length > 160 ? message.slice(0, 157) + '…' : message
    });
  } catch { /* 通知被系统禁用就算了 */ }
}

/* ------------------------------------------------------------ 右键菜单 */

chrome.runtime.onInstalled.addListener(() => {
  chrome.contextMenus.removeAll(() => {
    chrome.contextMenus.create({
      id: 'zx-link', title: '用「在下」下载此链接', contexts: ['link']
    });
    chrome.contextMenus.create({
      id: 'zx-media', title: '用「在下」下载此文件', contexts: ['video', 'audio', 'image']
    });
    chrome.contextMenus.create({
      id: 'zx-selection', title: '用「在下」下载选中的链接', contexts: ['selection']
    });
    chrome.contextMenus.create({ id: 'zx-sep', type: 'separator', contexts: ['page'] });
    chrome.contextMenus.create({
      id: 'zx-page', title: '把当前页交给「在下」', contexts: ['page']
    });
  });
});

chrome.contextMenus.onClicked.addListener(async (info, tab) => {
  let url = '';
  if (info.menuItemId === 'zx-link') url = info.linkUrl || '';
  else if (info.menuItemId === 'zx-media') url = info.srcUrl || '';
  else if (info.menuItemId === 'zx-selection') {
    const m = (info.selectionText || '').match(/https?:\/\/[^\s"'<>]+/);
    url = m ? m[0] : '';
  } else if (info.menuItemId === 'zx-page') url = tab?.url || '';
  if (!url) { toast('在下', '这里没有可下载的链接'); return; }
  const r = await pushTask(url);
  toast('在下', r.ok ? '已加入下载：' + url.slice(0, 80) : r.msg);
});

/* ------------------------------------------------------------ 浏览器下载接管 */

chrome.downloads.onCreated.addListener(async (item) => {
  const c = await cfg();
  if (!c.takeover) return;

  const url = item.finalUrl || item.url || '';
  const ext = extOf(url) || extOf(item.filename || '');
  if (!TAKEOVER_EXT.includes(ext)) return;       // 白名单外：留给浏览器
  if (item.byExtensionId) return;                 // 别的扩展发起的，不插手

  // 关键：先确认「在下」在跑。离线还去取消，等于把用户的下载弄丢了。
  if (!(await alive())) return;

  try {
    await chrome.downloads.cancel(item.id);
    await chrome.downloads.erase({ id: item.id });
  } catch { /* 已经开了头就算了，继续推给在下 */ }

  const r = await pushTask(url, item.filename);
  if (!r.ok) {
    // 推送失败就还回去让浏览器继续，别让用户两头落空
    try { chrome.downloads.download({ url, filename: item.filename }); } catch { }
  }
  toast('在下', r.ok
    ? '浏览器下载已转给「在下」：' + (item.filename || url).split(/[\\/]/).pop().slice(0, 60)
    : r.msg);
});

/* ------------------------------------------------------------ 网页资源嗅探 */

/** tabId -> [{url, size, ext, at}]，放 storage.session，service worker 休眠也不丢 */
async function getFound(tabId) {
  const key = 'found_' + tabId;
  const o = await chrome.storage.session.get(key);
  return o[key] || [];
}

async function addFound(tabId, item) {
  const list = await getFound(tabId);
  if (list.some((x) => x.url === item.url)) return;
  list.unshift(item);
  while (list.length > 30) list.pop();
  await chrome.storage.session.set({ ['found_' + tabId]: list });
  chrome.action.setBadgeText({ tabId, text: String(list.length) });
  chrome.action.setBadgeBackgroundColor({ tabId, color: '#2B6CF6' });
}

chrome.webRequest.onCompleted.addListener(
  async (info) => {
    if (info.tabId < 0 || info.statusCode >= 400) return;
    const c = await cfg();
    if (!c.sniff) return;
    if (!SNIFF_RE.test(info.url)) return;

    let size = 0;
    let type = '';
    for (const h of info.responseHeaders || []) {
      const n = h.name.toLowerCase();
      if (n === 'content-length') size = parseInt(h.value || '0', 10) || 0;
      if (n === 'content-type') type = h.value || '';
    }
    // 明显是网页/脚本的跳过，避免把 HTML 当成文件
    if (/^text\/html/i.test(type)) return;

    await addFound(info.tabId, {
      url: info.url,
      size,
      ext: extOf(info.url),
      type: type.split(';')[0],
      at: Date.now()
    });
  },
  { urls: ['<all_urls>'] },
  ['responseHeaders']
);

chrome.tabs.onRemoved.addListener(async (tabId) => {
  try { await chrome.storage.session.remove('found_' + tabId); } catch { }
});

/* ------------------------------------------------------------ 消息通道（popup 用） */

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  (async () => {
    if (msg.type === 'push') {
      const rs = [];
      for (const u of (msg.urls || [])) rs.push(await pushTask(u));
      const ok = rs.filter((r) => r.ok).length;
      reply({ ok, total: rs.length, first: rs[0]?.msg || '' });
      return;
    }
    if (msg.type === 'found') {
      reply({ list: await getFound(msg.tabId) });
      return;
    }
    if (msg.type === 'clear') {
      await chrome.storage.session.set({ ['found_' + msg.tabId]: [] });
      chrome.action.setBadgeText({ tabId: msg.tabId, text: '' });
      reply({ ok: true });
      return;
    }
    if (msg.type === 'online') {
      try {
        const r = await fetch((await base()) + '/api/app/overview', { cache: 'no-store' });
        const j = await r.json();
        reply({ online: j && j.code === 0, data: j?.data || null });
      } catch {
        reply({ online: false });
      }
      return;
    }
    reply({ ok: false, msg: 'unknown message' });
  })();
  return true; // 异步回复
});
