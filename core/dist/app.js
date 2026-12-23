/* 在下 Zaixia 前端控制台
   作者：Holin
   单文件无框架，直接对接 /api/v1 与 /api/app */

const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

/* ---------------- 主题 ---------------- */
const THEME_KEY = 'zaixia.theme';
function applyTheme(name) {
  const root = document.documentElement;
  if (!name || name === 'light') root.removeAttribute('data-theme');
  else root.setAttribute('data-theme', name);
  try { localStorage.setItem(THEME_KEY, name || 'light'); } catch { /* 隐私模式忽略 */ }
  // 通知外壳同步标题栏配色（浏览器里打开时不存在该对象，忽略）
  try { window.chrome?.webview?.postMessage({ type: 'theme', name: name || 'light' }); } catch { /* ignore */ }
  // 兜底通道：落到数据目录，外壳按文件轮询，不依赖 WebView2 的 IPC
  fetch('/api/app/theme', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ name: name || 'light' }),
  }).catch(() => { /* 内核未就绪时忽略 */ });
  $$('.theme-dot').forEach((b) => b.classList.toggle('on', b.dataset.theme === (name || 'light')));
}

const state = {
  tasks: [],
  filter: 'all',
  query: '',
  selected: null,
  overview: {},
  config: null,
  settings: {},
  speeds: [],
  peak: 0,
  connected: false,
  drawerLoading: false,
  peers: {},
};

/* ---------------- 基础工具 ---------------- */
const ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ESC_MAP[c]);

function fmtSize(n) {
  n = Number(n) || 0;
  if (n <= 0) return '0 B';
  const u = ['B', 'KB', 'MB', 'GB', 'TB'];
  let i = 0;
  while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
  return (i === 0 ? n.toFixed(0) : n.toFixed(n >= 100 ? 0 : n >= 10 ? 1 : 2)) + ' ' + u[i];
}

function fmtSpeed(n) {
  const v = fmtSize(n).split(' ');
  return { value: v[0], unit: v[1] + '/s' };
}

function fmtEta(task) {
  if (task.status === 'done') return '已完成';
  if (task.status === 'pause') return '已暂停';
  if (task.status === 'error') return '—';
  const total = totalOf(task);
  const got = task.progress?.downloaded || 0;
  const spd = task.progress?.speed || 0;
  if (task.status !== 'running' || !total) return '—';
  if (spd <= 0) return '等数据';
  const rest = Math.max(0, total - got);
  const s = Math.round(rest / spd);
  // 中文短单位比 "22m42" 好读，尤其对不习惯 m/h 简写的人
  if (s < 60) return s + ' 秒';
  if (s < 3600) return `${Math.floor(s / 60)} 分 ${String(s % 60).padStart(2, '0')} 秒`;
  return `${Math.floor(s / 3600)} 小时 ${Math.floor((s % 3600) / 60)} 分`;
}

function fmtDuration(sec) {
  sec = Math.max(0, Math.floor(sec));
  const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60);
  if (h > 0) return `${h} 小时 ${m} 分`;
  if (m > 0) return `${m} 分`;
  return `${sec} 秒`;
}

function fmtTime(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (isNaN(d)) return '—';
  const p = (x) => String(x).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

const totalOf = (t) => Number(t?.meta?.res?.size) || 0;
const gotOf = (t) => Number(t?.progress?.downloaded) || 0;
const pctOf = (t) => {
  const total = totalOf(t), got = gotOf(t);
  if (t.status === 'done') return 100;
  if (!total) return 0;
  return Math.min(100, (got / total) * 100);
};

const PROTO = {
  http: { cls: 'http', txt: 'HTTP' },
  https: { cls: 'http', txt: 'HTTP' },
  bt: { cls: 'bt', txt: 'BT' },
  magnet: { cls: 'bt', txt: 'BT' },
  hls: { cls: 'hls', txt: 'HLS' },
  ftp: { cls: 'ftp', txt: 'FTP' },
  ed2k: { cls: 'ed2k', txt: 'ED2K' },
};
const protoOf = (t) => PROTO[(t.protocol || '').toLowerCase()] || { cls: 'ed2k', txt: (t.protocol || '?').slice(0, 4).toUpperCase() };

const STATUS_TAG = {
  running: ['run', '下载中'],
  wait: ['wait', '排队中'],
  pause: ['pause', '已暂停'],
  done: ['done', '已完成'],
  error: ['err', '失败'],
  ready: ['wait', '待启动'],
};

// 每个任务上一次"有速度"的时间，用来区分"刚开始连"和"真的卡住找源"。
// 不能用已下载字节数判断：BT 的 downloaded 是分片粒度、ED2K 要整块落盘才计入，
// 有速度但字节没涨是常态，照那个判断会把正在下的任务错标成"寻找源中"。
const stallMark = new Map();
const STALL_MS = 12000;

function speedIdle(t) {
  const now = Date.now();
  if ((t.progress?.speed || 0) > 0) {
    stallMark.set(t.id, { at: now });
    return false;
  }
  const prev = stallMark.get(t.id);
  if (!prev) { stallMark.set(t.id, { at: now }); return false; }
  return now - prev.at >= STALL_MS;
}

// 一行任务的状态判定：把内核的 status 翻译成用户真能看懂的一句话。
// 只说「下载中」等于没说，所以能带数字的都带上：卡了多久、有没有源。
function taskState(t) {
  const total = totalOf(t);
  if (t.status === 'running' && total === 0) {
    const btLike = ['bt', 'magnet'].includes((t.protocol || '').toLowerCase());
    return { cls: 'seek', text: btLike ? '取元数据' : '解析中' };
  }
  if (t.status === 'running') {
    if ((t.progress?.speed || 0) > 0) return { cls: 'run', text: '下载中' };
    if (speedIdle(t)) {
      // 0 源是硬信息：真的是没人做种，不是软件在拖
      const peer = state.peers?.[t.id];
      if (peer && peer.total === 0) return { cls: 'seek', text: '暂无源' };
      const prev = stallMark.get(t.id);
      const sec = prev ? Math.round((Date.now() - prev.at) / 1000) : 12;
      return { cls: 'seek', text: sec < 60 ? `等源 ${sec}s` : `等源 ${Math.round(sec / 60)} 分` };
    }
    return { cls: 'run', text: '连接中' };
  }
  const tag = STATUS_TAG[t.status] || ['pause', t.status];
  return { cls: tag[0], text: tag[1] };
}

const toast = (msg, kind = '') => {
  const el = document.createElement('div');
  el.className = 'toast-item ' + kind;
  el.textContent = msg;
  $('#toast').appendChild(el);
  setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .3s'; }, 2200);
  setTimeout(() => el.remove(), 2600);
};

/* ---------------- 接口 ---------------- */
async function api(path, { method = 'GET', body } = {}) {
  const opt = { method, headers: {} };
  if (body !== undefined) {
    opt.headers['Content-Type'] = 'application/json';
    opt.body = JSON.stringify(body);
  }
  const r = await fetch(path, opt);
  const txt = await r.text();
  let j;
  try { j = JSON.parse(txt); }
  catch { throw new Error('接口异常：' + (txt || r.status).toString().slice(0, 120)); }
  if (j.code !== 0) throw new Error(j.msg || '错误码 ' + j.code);
  return j.data;
}

/* ---------------- 加载 ---------------- */
async function loadTasks() {
  try {
    const data = await api('/api/v1/tasks');
    state.tasks = Array.isArray(data) ? data : [];
    render();
  } catch (e) {
    toast(e.message, 'err');
  }
}

async function loadOverview() {
  try {
    state.overview = await api('/api/app/overview');
    renderStats();
  } catch (e) { /* 静默 */ }
}

async function loadConfig() {
  try {
    state.config = await api('/api/v1/config');
  } catch (e) {
    toast('读取配置失败：' + e.message, 'err');
  }
}

/* ---------------- 渲染 ---------------- */
function visibleTasks() {
  const q = state.query.trim().toLowerCase();
  return state.tasks.filter((t) => {
    if (state.filter !== 'all' && t.status !== state.filter) return false;
    if (!q) return true;
    const hay = [t.name, t.meta?.req?.url, t.meta?.res?.name, t.id].join(' ').toLowerCase();
    return hay.includes(q);
  }).sort((a, b) => {
    const rank = { running: 0, wait: 1, ready: 1, pause: 2, error: 3, done: 4 };
    const d = (rank[a.status] ?? 5) - (rank[b.status] ?? 5);
    if (d !== 0) return d;
    return new Date(b.createdAt) - new Date(a.createdAt);
  });
}

function render() {
  const list = $('#list');
  const rows = visibleTasks();

  if (!rows.length) {
    list.innerHTML = `
      <div class="empty">
        <img class="empty-mark" src="/logo.png" alt="">
        <div class="empty-title">${state.query ? '没有匹配的任务' : '当前列表暂无任务'}</div>
        ${state.query
          ? '<div class="empty-sub">换个关键词再试</div>'
          : '<div class="empty-hint">点击 <button class="empty-plus" id="empty-plus" title="新建任务"><svg><use href="#i-plus"/></svg></button> 开始下载</div>'}
      ${state.query ? '' : `
        <div class="empty-quick">
          <button type="button" class="qk" data-act="link"><b>链接下载</b><span>HTTP / 网盘分享</span></button>
          <button type="button" class="qk" data-act="magnet"><b>磁力 / 种子</b><span>magnet: 或 .torrent</span></button>
          <button type="button" class="qk" data-act="clip"><b>从剪贴板</b><span>读当前复制内容</span></button>
          <button type="button" class="qk" data-act="store"><b>插件市场</b><span>网盘与站点解析</span></button>
        </div>`}
      </div>`;
    const ep = $('#empty-plus');
    if (ep) ep.onclick = () => { showComposer(true); };
    list.querySelectorAll('.empty-quick .qk').forEach((b) => {
      b.onclick = () => onQuickAction(b.dataset.act);
    });
    renderCounts();
    return;
  }

  list.innerHTML = rows.map(rowHTML).join('');
  renderCounts();
  if (state.selected) {
    const cur = state.tasks.find((t) => t.id === state.selected);
    if (cur) renderDrawer(cur);
    else closeDrawer();
  }
  scanNewTasks();
}

function rowHTML(t) {
  const p = protoOf(t);
  const pct = pctOf(t);
  const total = totalOf(t);
  const got = gotOf(t);
  const st = taskState(t);
  const spd = fmtSpeed(t.progress?.speed || 0);
  const notRunning = t.status !== 'running';
  const idle = notRunning || (t.progress?.speed || 0) <= 0;
  const base = t.status === 'done' ? 'done' : t.status === 'error' ? 'err' : t.status === 'pause' ? 'paused' : '';
  const barCls = [base, st.cls === 'run' ? 'run' : ''].filter(Boolean).join(' ');
  const running = t.status === 'running' || t.status === 'wait';
  const sel = state.selected === t.id ? ' selected' : '';
  // 源数量是"慢"的第一归因：0 源和 20 源都显示「下载中」等于什么都没说
  const peer = state.peers?.[t.id];
  let peerTxt = '';
  let peerCls = '';
  if (peer) {
    if (peer.total === 0) { peerTxt = '未连到源'; peerCls = ' none'; }
    else {
      peerTxt = peer.seeders > 0
        ? `连到 ${peer.active} 源 · ${peer.seeders} 做种`
        : `连到 ${peer.active} / ${peer.total} 源`;
      peerCls = peer.active > 0 ? ' hot' : '';
    }
  }

  const sizeTxt = total > 0
    ? `已下 <b>${fmtSize(got)}</b> / ${fmtSize(total)}`
    : '等待服务器返回文件大小';
  const pctTxt = `${pct.toFixed(1)}<small>%</small>`;

  return `
  <div class="row${sel}" data-id="${esc(t.id)}" data-st="${esc(t.status)}">
    <span class="proto ${p.cls}" title="${esc(t.protocol)}">${esc(p.txt.slice(0, 2))}</span>
    <div class="cell-name">
      <div class="name-line">
        <span class="name-text" title="${esc(t.name)}">${esc(t.name)}</span>
        <span class="tag ${st.cls}" data-role="state">${st.text}</span>
      </div>
      <div class="bar ${barCls}"><b style="width:${pct.toFixed(1)}%"></b></div>
      <div class="name-meta">
        <span data-role="size">${sizeTxt}</span><i>·</i>
        <span>${esc((t.protocol || '').toUpperCase())}</span>
        <span data-role="peer-slot">${peerTxt ? `<i>·</i><span class="mt-peer${peerCls}">${peerTxt}</span>` : ''}</span>
      </div>
    </div>
    <div class="pct" data-role="pct">${pctTxt}</div>
    <div class="spd${notRunning ? ' idle' : idle ? ' zero' : ''}" data-role="spd">${notRunning
      ? '—'
      : `${spd.value}<small>${idle ? 'B/s' : spd.unit}</small>`}</div>
    <div class="eta${fmtEta(t) === '—' ? ' idle' : ''}" data-role="eta">${fmtEta(t)}</div>
    <div class="ops">
      ${running
        ? `<button class="icon-btn" data-act="pause" title="暂停"><svg><use href="#i-pause"/></svg></button>`
        : `<button class="icon-btn" data-act="continue" title="继续"><svg><use href="#i-play"/></svg></button>`}
      <button class="icon-btn" data-act="folder" title="打开所在目录"><svg><use href="#i-folder"/></svg></button>
      <button class="icon-btn danger" data-act="delete" title="删除任务（含文件）"><svg><use href="#i-trash"/></svg></button>
    </div>
  </div>`;
}

function renderCounts() {
  const c = { all: state.tasks.length, running: 0, wait: 0, pause: 0, done: 0, error: 0 };
  state.tasks.forEach((t) => { if (c[t.status] !== undefined) c[t.status]++; });
  $('#c-all').textContent = c.all;
  $('#c-downloading').textContent = c.running;
  $('#c-wait').textContent = c.wait;
  $('#c-pause').textContent = c.pause;
  $('#c-done').textContent = c.done;
  $('#c-error').textContent = c.error;

  // 失败任务攒着不处理最烦，底部直接给一个「全部重试」的出口
  const chip = $('#fail-chip');
  if (chip) {
    chip.hidden = c.error === 0;
    if (c.error) $('#fail-n').textContent = c.error;
  }
}

// 拉取正在跑的 BT / ED2K 任务的可用源数量
async function loadPeers() {
  try {
    const data = await api('/api/app/peers');
    state.peers = data || {};
    paintPeers();
  } catch { /* 内核未就绪时静默 */ }
}

function paintPeers() {
  $$('.row').forEach((row) => {
    const slot = row.querySelector('[data-role="peer-slot"]');
    if (!slot) return;
    const peer = state.peers[row.dataset.id];
    if (!peer) { slot.innerHTML = ''; return; }
    if (!peer.total) {
      // 0 源必须显式说出来，否则「下载中 0 B/s」看起来像软件卡了
      slot.innerHTML = '<i>·</i><span class="mt-peer none">未连到源</span>';
      return;
    }
    const txt = peer.seeders > 0
      ? `连到 ${peer.active} 源 · ${peer.seeders} 做种`
      : `连到 ${peer.active} / ${peer.total} 源`;
    slot.innerHTML = `<i>·</i><span class="mt-peer${peer.active > 0 ? ' hot' : ''}">${txt}</span>`;
  });
}

function renderStats() {
  const o = state.overview || {};
  const spd = fmtSpeed(o.speed || 0);
  $('#speed-main').textContent = spd.value;
  $('#speed-unit').textContent = spd.unit;
  $('#speed-cap').textContent = `${o.downloading || 0} 个任务并行 · 并发上限 ${o.maxRunning || 0}`;
  $('#free-txt').textContent = o.diskFree ? fmtSize(o.diskFree) : '—';
  $('#done-bytes').textContent = fmtSize(o.doneBytes || 0);
  $('#dir-txt').textContent = shortPath(o.downloadDir || '');
  $('#dir-txt').title = o.downloadDir || '';
  $('#stat-tasks').textContent = `${o.total || 0} 任务`;
  $('#stat-uptime').textContent = '运行 ' + fmtDuration(o.uptimeSec || 0);
  if (o.diskFree) {
    // 用可用空间占比做一个温和的视觉反馈（盘越大条越长，避免满格）
    const ratio = Math.min(1, (o.diskFree || 0) / (1024 ** 4));
    $('#free-meter').style.width = (ratio * 100).toFixed(1) + '%';
  }
  if ((o.speed || 0) > state.peak) {
    state.peak = o.speed || 0;
    $('#stat-peak').textContent = '峰值 ' + fmtSpeed(state.peak).value + ' ' + fmtSpeed(state.peak).unit;
  }
}

function shortPath(p) {
  if (!p) return '—';
  if (p.length <= 22) return p;
  return p.slice(0, 9) + '…' + p.slice(-11);
}

/* ---------------- 详情抽屉 ---------------- */
function openDrawer(id) {
  state.selected = id;
  $('#app').classList.add('drawer-open');
  const t = state.tasks.find((x) => x.id === id);
  if (t) renderDrawer(t);
  $$('.row').forEach((r) => r.classList.toggle('selected', r.dataset.id === id));
}

function closeDrawer() {
  state.selected = null;
  $('#app').classList.remove('drawer-open');
  $$('.row').forEach((r) => r.classList.remove('selected'));
}

async function renderDrawer(t) {
  const pct = pctOf(t);
  const tag = STATUS_TAG[t.status] || ['pause', t.status];
  const files = t.meta?.res?.files || [];
  const url = t.meta?.req?.url || '';

  let statsHTML = '<div class="seg"><i></i></div>';
  try {
    const st = await api(`/api/v1/tasks/${encodeURIComponent(t.id)}/status`);
    const conns = st?.stats?.runtime?.connections || st?.stats?.runtime?.Connections;
    if (Array.isArray(conns) && conns.length) {
      statsHTML = conns.map((c) => {
        const ratio = c.total ? Math.min(1, (c.downloaded || 0) / c.total) : (c.completed ? 1 : 0);
        return `<div style="display:flex;align-items:center;gap:8px;margin-bottom:5px">
          <span style="font:10px var(--mono);color:var(--muted);width:20px">${(c.retryTimes ? 'R' : '')}</span>
          <div class="bar" style="flex:1;margin:0"><b style="width:${(ratio * 100).toFixed(1)}%"></b></div>
          <span style="font:10px var(--mono);color:var(--muted)">${(ratio * 100).toFixed(0)}%</span>
        </div>`;
      }).join('');
    }
  } catch (e) { /* 忽略 */ }

  $('#drawer-body').innerHTML = `
    <div class="drawer-head">
      <div class="drawer-title">${esc(t.name)}</div>
      <button class="close-x" id="drawer-close"><svg width="14" height="14"><use href="#i-x"/></svg></button>
    </div>

    <div>
      <div class="big-pct">${pct.toFixed(1)}<small>%</small></div>
      <div class="bar" style="margin-top:10px;height:3px"><b style="width:${pct.toFixed(1)}%"></b></div>
      <div class="kv" style="margin-top:8px"><span>${tag[1]}</span><span>${fmtSize(gotOf(t))} / ${fmtSize(totalOf(t))}</span></div>
    </div>

    <div class="sect">
      <div class="sect-title">实时</div>
      <div class="chips">
        <div class="chip"><div class="chip-k">下载速率</div><div class="chip-v">${fmtSpeed(t.progress?.speed || 0).value} ${fmtSpeed(t.progress?.speed || 0).unit}</div></div>
        <div class="chip"><div class="chip-k">剩余时间</div><div class="chip-v">${fmtEta(t)}</div></div>
        <div class="chip"><div class="chip-k">已用时</div><div class="chip-v">${fmtDuration((t.progress?.used || 0) / 1e9)}</div></div>
        <div class="chip"><div class="chip-k">上传</div><div class="chip-v">${fmtSpeed(t.progress?.uploadSpeed || 0).value} ${fmtSpeed(t.progress?.uploadSpeed || 0).unit}</div></div>
      </div>
    </div>

    <div class="sect">
      <div class="sect-title">分片 / 连接</div>
      ${statsHTML}
    </div>

    <div class="sect">
      <div class="sect-title">来源</div>
      <div style="font:11px var(--mono);color:var(--text-2);word-break:break-all;line-height:1.6">${esc(url || '—')}</div>
      <div class="chips" style="margin-top:10px">
        <div class="chip"><div class="chip-k">协议</div><div class="chip-v">${esc((t.protocol || '').toUpperCase())}</div></div>
        <div class="chip"><div class="chip-k">文件数</div><div class="chip-v">${files.length || 1}</div></div>
        <div class="chip"><div class="chip-k">创建</div><div class="chip-v" style="font-size:11px">${fmtTime(t.createdAt)}</div></div>
        <div class="chip"><div class="chip-k">完成</div><div class="chip-v" style="font-size:11px">${fmtTime(t.doneAt)}</div></div>
      </div>
    </div>

    ${t.error ? `<div class="sect"><div class="sect-title">失败原因</div><div class="err-box">${esc(t.error.detail || t.error.code)}</div></div>` : ''}

    ${files.length > 1 ? `<div class="sect"><div class="sect-title">文件清单（${files.length}）</div>
      <div style="max-height:180px;overflow:auto">${files.slice(0, 200).map((f) => `<div class="file-item"><span title="${esc(f.name)}">${esc(f.name)}</span><span>${fmtSize(f.size)}</span></div>`).join('')}</div>
    </div>` : ''}

    <div class="sect">
      <div class="sect-title">操作</div>
      <div class="drawer-ops">
        ${t.status === 'running' || t.status === 'wait'
          ? `<button class="btn" data-act="pause"><svg><use href="#i-pause"/></svg>暂停</button>`
          : `<button class="btn" data-act="continue"><svg><use href="#i-play"/></svg>继续</button>`}
        ${t.status === 'error' ? `<button class="btn" data-act="continue"><svg><use href="#i-retry"/></svg>重试</button>` : ''}
        <button class="btn" data-act="reveal"><svg><use href="#i-folder"/></svg>定位文件</button>
        <button class="btn" data-act="copy"><svg><use href="#i-copy"/></svg>复制链接</button>
        <button class="btn" data-act="delete" style="color:var(--red);border-color:rgba(242,85,90,.4)"><svg><use href="#i-trash"/></svg>删除</button>
      </div>
    </div>
  `;

  $('#drawer-close').onclick = closeDrawer;
  $$('#drawer-body [data-act]').forEach((b) => {
    b.onclick = () => doAction(b.dataset.act, t);
  });
}

/* ---------------- 剪贴板嗅探 ----------------
   系统剪贴板每 1.2 秒看一次，识别下载类链接后浮出询问条。
   只认三类：磁力、电驴、以及"扩展名像文件"或"域名是网盘"的 http(s) 链接，
   宁可漏也不误弹。 */
const SNIFF_FILE_EXT = /\.(zip|rar|7z|tar|gz|tgz|bz2|xz|iso|exe|msi|apk|dmg|pkg|deb|rpm|pdf|mp4|mkv|avi|mov|wmv|flv|webm|mp3|flac|wav|ape|epub|mobi|azw3|doc|docx|xls|xlsx|ppt|pptx|psd|torrent)$/i;
const SNIFF_SHARE_HOST = /(^|\.)(lanzou[a-z]*\.com|lanrar\.com|123pan\.com|123684\.com|pan\.baidu\.com|yun\.baidu\.com|pan\.quark\.cn|aliyundrive\.com|alipan\.com|cloud\.189\.cn|caiyun\.139\.com|weiyun\.com)$/i;

const sniff = { last: '', shown: '', ignored: new Set(), hideTimer: 0 };

function sniffExtract(text) {
  const s = String(text || '').trim();
  if (!s || s.length > 2000) return '';
  const mm = /magnet:\?xt=urn:btih:[A-Za-z0-9]{8,}[^\s"'<>]*/i.exec(s);
  if (mm) return mm[0];
  const ed = /ed2k:\/\/[^\s"'<>]+/i.exec(s);
  if (ed) return ed[0];
  if (!/^(https?|ftp):\/\/\S+$/i.test(s)) return '';
  try {
    const u = new URL(s);
    if (SNIFF_FILE_EXT.test(u.pathname) || SNIFF_SHARE_HOST.test(u.hostname)) return s;
  } catch { /* 不是合法 URL */ }
  return '';
}

function showSniff(link) {
  sniff.shown = link;
  $('#sniff-url').textContent = link;
  $('#sniff-url').title = link;
  $('#sniff').classList.add('show');
  clearTimeout(sniff.hideTimer);
  sniff.hideTimer = setTimeout(hideSniff, 15000);
}

function hideSniff() {
  clearTimeout(sniff.hideTimer);
  $('#sniff').classList.remove('show');
}

async function pollClipboard() {
  let txt = '';
  try { txt = await api('/api/app/clipboard'); } catch { return; }
  txt = String(txt || '').trim();
  if (!txt || txt === sniff.last) return;
  sniff.last = txt;
  if (sniff.ignored.has(txt)) return;
  const link = sniffExtract(txt);
  if (!link || link === sniff.shown) return;
  showSniff(link);
}

/* ---------------- 建任务 ----------------
 * 必须先走 /resolve 再建任务。
 * 直接带 req 建任务会跳过解析阶段，插件（GitHub 加速、网盘）就永远不会被调用。
 */
function taskOpts(dir) {
  const opts = dir ? { path: dir, name: '', selectFiles: [], extra: null } : {};
  // 单任务限速：刚从主输入区填过就带上，留空跟随全局
  const n = parseFloat($('#task-speed') && $('#task-speed').value) || 0;
  if (n > 0) opts.speedLimit = Math.round(n * parseInt($('#task-speed-unit').value, 10));
  return opts;
}

// 判断链接是不是某个站点（含子域）。直接对整条 URL 用 (^|\.)host 正则会漏掉
// https://pan.baidu.com 这种——"pan" 前面是斜杠不是点，必须解析出 hostname 再比。
function urlHost(u) {
  try { return new URL(u).hostname.toLowerCase(); } catch (e) { return ''; }
}

function isSite(u, ...domains) {
  const h = urlHost(u);
  if (!h) return false;
  return domains.some((d) => h === d || h.endsWith('.' + d));
}

async function createTask(url, dir, preselect) {
  let res = null;
  let rid = '';
  let failMsg = '';

  // 百度：匿名解析在官方侧已关闭，粘分享链接必然失败。别让用户等几十秒看红字，
  // 直接给转存 + 授权的引导。已经填过 Refresh Token 的放行，走正常解析。
  if (isSite(url, 'baidu.com') && !(await baiduHasToken())) {
    showBaiduGuide();
    return { peeked: true };
  }

  // 夸克分享链接：内核 resolve 会去试转存，没 Cookie 时要空转十几秒才报错。
  // 匿名 peek 一秒就能列出目录，所以没配 Cookie 时先给内容，别让人干等。
  if (/\/s\/[a-zA-Z0-9]+/.test(url) && isSite(url, 'quark.cn') && !(await quarkHasCookie())) {
    const ok = await showQuarkPeek(url, '夸克分享：先看内容，配好 Cookie 再取直链');
    if (ok) return { peeked: true };
  }

  try {
    const r = await api('/api/v1/resolve', { method: 'POST', body: { req: { url } } });
    rid = (r && r.id) || '';
    res = r && r.res;
  } catch (e) {
    failMsg = (e && e.message) || '';
    res = null; // 解析失败就直接建，不让用户卡住
  }

  // 兜底：链接格式没被上面的正则覆盖、但确实是夸克且解析失败，也走预览
  if (failMsg && isSite(url, 'quark.cn') && /cookie|提取码|Token|转存/i.test(failMsg)) {
    const ok = await showQuarkPeek(url, failMsg);
    if (ok) return { peeked: true };
  }

  const opts = taskOpts(dir);
  let files = (res && Array.isArray(res.files)) ? res.files.filter(f => f && f.req && f.req.url) : [];
  // 多文件（网盘整包、多文件种子）先让用户勾选，别默认把几十上百 GB 全拉开
  if (files.length > 1) {
    const chosen = await pickFilesFrom(files, (res && res.name) || '', preselect);
    if (!chosen) return { peeked: true }; // 用户取消，别继续建任务
    files = chosen;
  }
  if (files.length) {
    for (const f of files) {
      const o = Object.assign({}, opts);
      if (files.length === 1) o.name = res.name || f.name || '';
      await api('/api/v1/tasks', {
        method: 'POST',
        body: { req: { url: f.req.url, labels: f.req.labels || null }, opts: o },
      });
    }
  } else {
    await api('/api/v1/tasks', { method: 'POST', body: { req: { url }, opts } });
  }
  // 解析阶段占住的资源按 id 释放，避免连接挂在缓存里
  if (rid) {
    try { await api('/api/v1/resolve/' + rid, { method: 'DELETE' }); } catch (e) { /* 已消费则忽略 */ }
  }
  return { peeked: false };
}

/* ---------------- 夸克分享预览 ---------------- */
// 没配 Cookie 时，先用匿名接口把分享里的目录和文件列出来，
// 用户看到体积再决定要不要去配置——比一句“未配置 Cookie”有用得多。
// 顺手支持勾选：配完 Cookie 回来自动接着下勾中的那几个，不用再粘一次链接。
let peekUrl = '';
let peekFiles = [];
let peekSel = new Set();
let pendingQuark = null; // { url, names } 等 Cookie 配好之后接力

async function showQuarkPeek(url, reason) {
  peekUrl = url;
  peekFiles = [];
  peekSel = new Set();
  $('#qkpeek-note').textContent = reason || '';
  $('#qkpeek-title').textContent = '正在读取分享目录…';
  $('#qkpeek-sum').textContent = '';
  $('#qkpeek-sel').textContent = '';
  $('#qkpeek-list').innerHTML = '<div class="qk-empty">读取中…</div>';
  $('#qkpeek').classList.add('show');

  let data;
  try {
    const r = await api('/api/app/quark/peek?url=' + encodeURIComponent(url));
    data = r;
  } catch (e) {
    $('#qkpeek-title').textContent = '读取失败';
    $('#qkpeek-list').innerHTML = '<div class="qk-empty">' + esc(e.message) + '</div>';
    return false;
  }
  $('#qkpeek-title').textContent = data.title || '夸克分享';
  $('#qkpeek-sum').textContent =
    (data.count || 0) + ' 个文件 · 共 ' + fmtSize(data.size || 0) +
    (data.truncated ? '（列表过长，仅显示前 300 项）' : '');
  peekFiles = (data.files || []).filter((f) => !f.isDir);
  $('#qkpeek-list').innerHTML = (data.files || []).map((f) => f.isDir
    ? `<div class="qk-row dir"><span class="qk-ck-ph"></span>
        <span class="qk-name">${esc(f.path || '')}${esc(f.name)}</span>
        <span class="qk-size">目录</span></div>`
    : `<label class="qk-row qk-pick">
        <input type="checkbox" class="qk-ck" data-name="${esc(f.name)}">
        <span class="qk-name">${esc(f.path || '')}${esc(f.name)}</span>
        <span class="qk-size">${fmtSize(f.size || 0)}</span>
      </label>`).join('') || '<div class="qk-empty">这个分享里没有可读文件</div>';
  updatePeekSel();
  return true;
}

function updatePeekSel() {
  const picked = peekFiles.filter((f) => peekSel.has(f.name));
  const sz = picked.reduce((s, f) => s + (Number(f.size) || 0), 0);
  $('#qkpeek-sel').textContent = picked.length
    ? '已选 ' + picked.length + ' 项 · ' + fmtSize(sz)
    : '';
  $('#qkpeek-cfg').textContent = picked.length
    ? '配好 Cookie 就下这 ' + picked.length + ' 项'
    : '配置 Cookie 后下载';
}

// 从插件列表里按正则挑一个（identity 形如 author@name）
async function findExt(re) {
  try {
    const list = await api('/api/v1/extensions');
    const arr = Array.isArray(list) ? list : [];
    return arr.find((e) => re.test(e.identity || e.name || '')) || null;
  } catch (e) { return null; }
}

// 插件的 settings 是 [{name,value}] 数组，别当对象用
function extVal(settings, name) {
  const arr = Array.isArray(settings) ? settings : [];
  const hit = arr.find((s) => s && String(s.name).toLowerCase() === String(name).toLowerCase());
  return hit && hit.value != null ? String(hit.value).trim() : '';
}

// 夸克插件是否已填 Cookie（填了就别拦，直接走内核下载）
async function quarkHasCookie() {
  const ext = await findExt(/quark/i);
  return ext ? !!extVal(ext.settings, 'cookie') : false;
}

// 百度插件是否已填 Refresh Token
async function baiduHasToken() {
  const ext = await findExt(/baiduwp|baidu/i);
  return ext ? !!extVal(ext.settings, 'refreshToken') : false;
}

function showBaiduGuide() { $('#bdguide').classList.add('show'); }

/* ---------------- 多文件选择 ---------------- */
// 网盘整包动辄几十上百 GB，种子也常是多文件。默认全选但把总量摊开，
// 让老板一眼看到“这一下要拉 X GB”，再决定勾哪几个。
let pkItems = [];
let pkResolve = null;

function pickFilesFrom(files, title, preselect) {
  return new Promise((resolve) => {
    pkResolve = resolve;
    const hasPre = Array.isArray(preselect) && preselect.length > 0;
    pkItems = files.map((f) => {
      const name = String(f.name || '');
      let on;
      if (hasPre) {
        // 从夸克预览带过来的选择：按文件名对，含子串也算（网盘的 path 前缀不一致）
        on = preselect.some((n) => n && (name === n || name.includes(n) || n.includes(name)));
      } else {
        // 默认勾小文件（≤1 GB），大块头留给人自己点——避免一上来就拉几百 GB
        on = (Number(f.size) || 0) <= (1 << 30);
      }
      return { f, on };
    });
    if (!pkItems.some((x) => x.on)) pkItems.forEach((x) => { x.on = true; });
    $('#pk-title').textContent = title ? '选择要下载的内容 · ' + title : '选择要下载的内容';
    const total = files.reduce((s, f) => s + (Number(f.size) || 0), 0);
    $('#pk-sum').textContent = files.length + ' 个文件 · 合计 ' + fmtSize(total) +
      (hasPre ? ' · 已按预览里的勾选预选' : '');
    renderPick();
    $('#pickfiles').classList.add('show');
  });
}

function renderPick() {
  $('#pk-list').innerHTML = pkItems.map((it, i) => `
    <label class="qk-row pk-row">
      <input type="checkbox" data-i="${i}" ${it.on ? 'checked' : ''}>
      <span class="qk-name">${esc(it.f.path || '')}${esc(it.f.name || '')}</span>
      <span class="qk-size">${fmtSize(it.f.size || 0)}</span>
    </label>`).join('');
  const picked = pkItems.filter((x) => x.on);
  const sz = picked.reduce((s, x) => s + (Number(x.f.size) || 0), 0);
  $('#pk-count').textContent = '已选 ' + picked.length + ' 项 · ' + fmtSize(sz);
  $('#pk-all').checked = picked.length === pkItems.length && pkItems.length > 0;
  $('#pk-ok').disabled = picked.length === 0;
}

function closePick(result) {
  $('#pickfiles').classList.remove('show');
  const r = pkResolve;
  pkResolve = null;
  if (r) r(result);
}

function fmtSize(n) {
  n = Number(n) || 0;
  if (n <= 0) return '0 B';
  const u = ['B', 'KB', 'MB', 'GB', 'TB'];
  let i = 0;
  while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
  return n.toFixed(n >= 100 || i === 0 ? 0 : 1) + ' ' + u[i];
}

// 在已安装插件里找夸克，直接跳到它的配置面板
async function gotoCookieConfig() {
  // 记住勾选，等 Cookie 存好之后自动接着下
  if (peekUrl && peekSel.size) {
    pendingQuark = { url: peekUrl, names: [...peekSel] };
  }
  await gotoCfgByRe(/quark/i, '还没装夸克插件，先去市场装一个');
}

async function gotoBaiduConfig() {
  await gotoCfgByRe(/baiduwp|baidu/i, '还没装百度网盘插件，先去市场装一个');
}

async function gotoCfgByRe(re, notFoundMsg) {
  try {
    const ext = await findExt(re);
    if (!ext) { toast(notFoundMsg, 'err'); return; }
    $('#qkpeek').classList.remove('show');
    $('#bdguide').classList.remove('show');
    await openExtConfig(ext.identity);
  } catch (e) { toast(e.message, 'err'); }
}

async function addSniffed() {
  const url = sniff.shown;
  if (!url) return;
  hideSniff();
  const dir = state.config?.downloadDir || '';
  try {
    const r = await createTask(url, dir);
    if (r && r.peeked) return;
    toast('已加入下载', 'ok');
    await loadTasks();
    await loadOverview();
  } catch (e) {
    toast(e.message, 'err');
  }
}

/* ---------------- 操作 ---------------- */
// 删除是唯一不可逆动作（会连磁盘文件一起删），做两段式确认
const pendingDelete = { id: null, at: 0 };

async function doAction(act, t) {
  try {
    switch (act) {
      case 'pause':
        await api(`/api/v1/tasks/${encodeURIComponent(t.id)}/pause`, { method: 'PUT' });
        break;
      case 'continue':
        await api(`/api/v1/tasks/${encodeURIComponent(t.id)}/continue`, { method: 'PUT' });
        break;
      case 'delete': {
        const now = Date.now();
        if (pendingDelete.id !== t.id || now - pendingDelete.at > 3500) {
          pendingDelete.id = t.id;
          pendingDelete.at = now;
          toast('再次点击删除即可确认：任务记录与已下载文件会一并移除', 'err');
          return;
        }
        pendingDelete.id = null;
        await api(`/api/v1/tasks/${encodeURIComponent(t.id)}?force=true`, { method: 'DELETE' });
        state.tasks = state.tasks.filter((x) => x.id !== t.id);
        if (state.selected === t.id) closeDrawer();
        toast('任务与文件已删除', 'ok');
        render();
        break;
      }
      case 'folder':
        await api('/api/app/open', { method: 'POST', body: { path: t.meta?.opts?.path || state.overview.downloadDir || '' } });
        break;
      case 'reveal':
        await api('/api/app/reveal', { method: 'POST', body: { taskId: t.id } });
        break;
      case 'copy':
        await navigator.clipboard.writeText(t.meta?.req?.url || '');
        toast('链接已复制', 'ok');
        break;
    }
  } catch (e) {
    toast(e.message, 'err');
  }
}

/* ---------------- 新建任务 ---------------- */
function showComposer(show) {
  $('#composer').classList.toggle('show', show);
  if (show) { $('#url-input').focus(); $('#url-input').select(); }
}

// 空态四个快捷入口：都有真动作，不做纯装饰
async function onQuickAction(act) {
  if (act === 'link' || act === 'magnet') {
    showComposer(true);
    return;
  }
  if (act === 'clip') {
    try {
      const txt = (await api('/api/app/clipboard')) || '';
      const u = String(txt).trim().split(/\s+/).find((s) => /^https?:\/\//i.test(s) || /^magnet:/i.test(s)) || '';
      if (!u) { toast('剪贴板里没有可下载的链接', 'err'); return; }
      $('#url-input').value = u;
      showComposer(true);
    } catch (e) {
      toast(e.message, 'err');
    }
    return;
  }
  if (act === 'store') openStore();
}

async function submitNew() {
  const raw = $('#url-input').value.trim();
  if (!raw) return;
  const urls = raw.split(/\s+/).filter(Boolean);
  const dir = state.config?.downloadDir || '';
  try {
    for (const u of urls) {
      const r = await createTask(u, dir);
      if (r && r.peeked) return; // 已弹出分享预览，别再报“已入队”
    }
    toast(`${urls.length} 个任务已入队`, 'ok');
    $('#url-input').value = '';
    showComposer(false);
    await loadTasks();
    await loadOverview();
  } catch (e) {
    toast(e.message, 'err');
  }
}

/* ---------------- 设置 ---------------- */
async function loadExtensions() {
  const box = $('#ext-list');
  if (!box) return;
  try {
    const list = await api('/api/v1/extensions');
    const arr = Array.isArray(list) ? list : [];
    if (!arr.length) {
      box.innerHTML = '<div class="ext-empty">还没有插件。把插件文件夹放进程序目录的 extensions 下，重启后自动装载。</div>';
      return;
    }
    box.innerHTML = arr.map((e) => `
      <div class="ext-item${e.disabled ? ' off' : ''}" data-id="${esc(e.identity)}">
        <div class="ext-meta">
          <div class="ext-name">${esc(e.title || e.name)}<span class="ext-ver">v${esc(e.version || '')}</span></div>
          <div class="ext-sub">${esc(e.description || '无描述')}</div>
        </div>
        <button class="ext-switch${e.disabled ? '' : ' on'}" data-act="toggle">${e.disabled ? '已关闭' : '已启用'}</button>
      </div>`).join('');
  } catch (e) {
    box.innerHTML = '<div class="ext-empty">插件列表读取失败：' + esc(e.message) + '</div>';
  }
}

/* ---------------- 插件市场 ---------------- */
const store = {
  tab: 'cn', sort: 'stars', q: '',
  local: [], remote: [], installed: new Set(),
  loading: false, syncing: false, inited: false, remoteTried: false,
};

async function storeFetch(qs) {
  const r = await fetch('/api/app/store?' + qs);
  const txt = await r.text();
  let j;
  try { j = JSON.parse(txt); } catch { throw new Error('市场返回异常'); }
  if (j.code && j.code !== 0) throw new Error(j.msg || '市场不可用');
  return j;
}

async function refreshInstalledSet() {
  try {
    const list = await api('/api/v1/extensions');
    const arr = Array.isArray(list) ? list : [];
    store.installed = new Set(arr.map((e) => e.identity));
  } catch { /* 读不到就当作没装 */ }
}

// 官方索引里的中文插件归到国内分组
function normRemote(x) {
  const cn = /[\u4e00-\u9fa5]/.test((x.title || '') + (x.description || ''));
  return { installCount: 0, stars: 0, ...x, region: cn ? 'cn' : 'intl' };
}

function storePool() {
  const map = new Map();
  store.local.forEach((x) => map.set(x.id, x));
  store.remote.forEach((x) => { if (!map.has(x.id)) map.set(x.id, x); });
  return [...map.values()];
}

function storeFiltered() {
  let arr = storePool();
  if (store.tab === 'cn') arr = arr.filter((x) => x.region === 'cn');
  const q = store.q.trim().toLowerCase();
  if (q) {
    arr = arr.filter((x) =>
      ((x.title || '') + ' ' + (x.description || '') + ' ' + (x.author || '') + ' ' + (x.id || ''))
        .toLowerCase().includes(q));
  }
  const k = store.sort;
  arr.sort((a, b) => {
    if (k === 'installs') return (b.installCount || 0) - (a.installCount || 0);
    if (k === 'name') return String(a.title || '').localeCompare(String(b.title || ''), 'zh');
    return (b.stars || 0) - (a.stars || 0);
  });
  return arr;
}

async function loadLocal() {
  try {
    const j = await storeFetch('source=local');
    store.local = Array.isArray(j.data) ? j.data : [];
  } catch (e) {
    note('本地清单读取失败：' + e.message);
  }
}

// 官方索引只做增量补充，失败不影响本地清单可用
async function syncOfficial() {
  if (store.syncing) return;
  store.syncing = true;
  note('正在从官方索引同步…');
  try {
    const j = await storeFetch('view=summary&page=1&limit=100&sort=stars&order=desc');
    const arr = (Array.isArray(j.data) ? j.data : []).map(normRemote);
    const old = new Set(store.remote.map((x) => x.id));
    const added = arr.filter((x) => !old.has(x.id)).length;
    store.remote = arr;
    note('官方索引已同步 ' + arr.length + ' 条，新增 ' + added + ' 条');
    renderStore();
    setTimeout(() => note(''), 5000);
  } catch (e) {
    note('官方索引暂时打不开，本地 ' + store.local.length + ' 个插件照常可用');
  } finally {
    store.syncing = false;
  }
}

function note(text) {
  const el = $('#store-note');
  if (!el) return;
  el.textContent = text || '';
  el.classList.toggle('show', !!text);
}

function iconHTML(item) {
  const letter = esc((item.title || '?').slice(0, 1));
  const fb = `<div class="ec-fallback">${letter}</div>`;
  if (!item.icon) return `<div class="ec-thumb">${fb}</div>`;
  const src = '/api/app/store/icon?u=' + encodeURIComponent(item.icon);
  return `<div class="ec-thumb">${fb}<img class="ec-icon" src="${esc(src)}" alt="" loading="lazy" onerror="this.remove()"></div>`;
}

function storeCard(item) {
  const installed = store.installed.has(item.id);
  return `
    <article class="ext-card">
      <div class="ec-head">
        ${iconHTML(item)}
        <div class="ec-meta">
          <div class="ec-name"><span class="ec-title">${esc(item.title)}</span><span class="ec-ver">v${esc(item.version || '')}</span></div>
          <div class="ec-author">${esc(item.author)} · ${esc(item.repoFullName || '')}</div>
        </div>
      </div>
      <div class="ec-desc">${esc(item.description || '暂无说明')}</div>
      <div class="ec-foot">
        <i><svg><use href="#i-star"/></svg>${fmtNum(item.stars)}</i>
        <i><svg><use href="#i-down"/></svg>${fmtNum(item.installCount)}</i>
        <button class="btn ec-btn${installed ? ' done' : ''}" data-repo="${esc(item.repoUrl)}"
          data-name="${esc(item.name)}" data-title="${esc(item.title)}" ${installed ? 'disabled' : ''}>
          ${installed ? '已安装' : '安装'}</button>
      </div>
    </article>`;
}

function installedCard(e) {
  const cfgCount = (e.settings || []).length;
  return `
    <article class="ext-card">
      <div class="ec-head">
        <div class="ec-thumb"><div class="ec-fallback">${esc((e.title || '?').slice(0, 1))}</div></div>
        <div class="ec-meta">
          <div class="ec-name"><span class="ec-title">${esc(e.title || e.name)}</span><span class="ec-ver">v${esc(e.version || '')}</span></div>
          <div class="ec-author">${esc(e.author || '')} · ${e.devMode ? '本地目录' : '商店安装'} · ${(e.scripts || []).length} 条规则</div>
        </div>
      </div>
      <div class="ec-desc">${esc(e.description || '暂无说明')}</div>
      <div class="ec-foot" style="gap:6px">
        ${cfgCount ? `<button class="btn ec-btn" data-config="${esc(e.identity)}">配置 ${cfgCount}</button>` : ''}
        <button class="btn ec-btn ${e.disabled ? '' : 'done'}" data-switch="${esc(e.identity)}" data-on="${e.disabled ? '0' : '1'}"
          title="${e.disabled ? '点击启用' : '点击关闭'}" style="margin-left:auto">
          ${e.disabled ? '已关闭' : '已启用'}</button>
        <button class="btn ec-btn" data-remove="${esc(e.identity)}" style="margin-left:0">移除</button>
      </div>
    </article>`;
}

// 插件配置弹窗：按 manifest 里声明的 settings 动态生成表单。
// 百度要 refreshToken、夸克要 cookie，这是把这两个插件真正跑起来的入口。
let extCfgId = null;
async function openExtConfig(id) {
  let ext;
  try {
    ext = await api('/api/v1/extensions/' + encodeURIComponent(id));
  } catch (e) { toast(e.message, 'err'); return; }
  const list = (ext && ext.settings) || [];
  if (!list.length) { toast('这个插件没有可配置项', 'err'); return; }
  extCfgId = id;
  $('#extcfg-title').textContent = (ext.title || ext.name) + ' · 配置';
  const tipMap = {
    baiduwp: '百度网盘已关闭分享链接解析，插件改为访问「你自己的网盘」：先在浏览器里把文件转存到自己网盘，再粘贴自己网盘的分享链接下载。Refresh Token 需在百度开放平台授权后取得，默认的 Client ID / Secret 通常可直接沿用。',
    quark: '夸克需要登录后的 Cookie：浏览器打开 pan.quark.cn 并登录，按 F12 → 网络（Network）→ 任选一个请求 → 复制请求头里的 Cookie 整段粘贴到下面。Cookie 过期后重新复制一次即可。',
  };
  const tipKey = Object.keys(tipMap).find((k) => id.indexOf(k) >= 0);
  const tip = tipKey ? tipMap[tipKey] : '';
  $('#extcfg-body').innerHTML =
    (tip ? `<div class="extcfg-desc">${esc(tip)}</div>` : '') +
    list.map((s, i) => {
      const v = s.value == null ? '' : s.value;
      let ctrl;
      if (s.type === 'boolean') {
        ctrl = `<input class="set-input" data-k="${esc(s.name)}" data-t="bool" type="checkbox" ${v ? 'checked' : ''}>`;
      } else if (s.options && s.options.length) {
        ctrl = `<select class="set-input" data-k="${esc(s.name)}" data-t="str">` +
          s.options.map((o) => `<option value="${esc(o)}" ${String(o) === String(v) ? 'selected' : ''}>${esc(o)}</option>`).join('') +
          '</select>';
      } else if (/cookie|token|secret|key/i.test(s.name) || String(v).length > 40) {
        ctrl = `<textarea class="set-input" data-k="${esc(s.name)}" data-t="str" spellcheck="false" placeholder="${esc(s.description || '')}">${esc(v)}</textarea>`;
      } else {
        ctrl = `<input class="set-input" data-k="${esc(s.name)}" data-t="${s.type === 'number' ? 'num' : 'str'}" spellcheck="false" value="${esc(v)}">`;
      }
      return `<div class="field">
        <label>${esc(s.title || s.name)}${s.required ? ' <span style="color:var(--red)">*</span>' : ''}</label>
        ${ctrl}
        <div class="desc">${esc(s.description || '')}</div>
      </div>`;
    }).join('');
  $('#extcfg').classList.add('show');
  const first = $('#extcfg-body').querySelector('input,textarea,select');
  if (first) first.focus();
}

async function saveExtConfig() {
  if (!extCfgId) return;
  const savedId = extCfgId;
  const settings = {};
  $$('#extcfg-body [data-k]').forEach((el) => {
    const t = el.dataset.t;
    settings[el.dataset.k] = t === 'bool' ? el.checked : (t === 'num' ? Number(el.value) : el.value.trim());
  });
  try {
    await api('/api/v1/extensions/' + encodeURIComponent(savedId) + '/settings', {
      method: 'PUT', body: { settings },
    });
    $('#extcfg').classList.remove('show');
    toast('配置已保存，立即生效', 'ok');
    extCfgId = null;

    // 从夸克预览跳过来配 Cookie 的，这里接着下勾中的文件，
    // 不让用户回去再粘一次链接、再勾一遍。
    if (pendingQuark && /quark/i.test(savedId)) {
      const p = pendingQuark;
      pendingQuark = null;
      $('#qkpeek').classList.remove('show');
      toast('Cookie 已存，接着下你选的 ' + p.names.length + ' 个文件', 'ok');
      const dir = (state.config && state.config.downloadDir) || '';
      submitQuiet(p.url, dir, p.names);
    }
  } catch (e) { toast(e.message, 'err'); }
}

// 后台静默建任务：失败只弹 toast，不再走一遍“已入队”提示
async function submitQuiet(url, dir, preselect) {
  try {
    const r = await createTask(url, dir, preselect);
    if (r && r.peeked) return;
    await loadTasks();
    await loadOverview();
  } catch (e) { toast(e.message, 'err'); }
}

function renderStore() {
  const grid = $('#store-grid');

  if (store.tab === 'installed') {
    api('/api/v1/extensions').then((list) => {
      const arr = Array.isArray(list) ? list : [];
      grid.innerHTML = arr.length
        ? arr.map(installedCard).join('')
        : '<div class="store-empty">还没有安装插件。切到「国内」或「全部」挑一个。</div>';
    }).catch((e) => { grid.innerHTML = '<div class="store-empty">' + esc(e.message) + '</div>'; });
    return;
  }

  // 切到「全部」时后台补一次官方索引，失败也不影响已有清单
  if (store.tab === 'all' && !store.remoteTried && !store.syncing) {
    store.remoteTried = true;
    syncOfficial();
  }

  const items = storeFiltered();
  const label = store.tab === 'cn' ? '国内' : '全部';
  if (!items.length) {
    grid.innerHTML = store.q.trim()
      ? '<div class="store-empty">没有匹配「' + esc(store.q.trim()) + '」的插件，换个词试试</div>'
      : '<div class="store-empty">' + label + '清单为空</div>';
  } else {
    grid.innerHTML = items.map(storeCard).join('');
  }
}

function fmtNum(n) {
  n = Number(n) || 0;
  if (n >= 10000) return (n / 10000).toFixed(1).replace(/\.0$/, '') + 'w';
  return String(n);
}

function openStore() {
  $('#store').classList.add('show');
  if (!store.inited) {
    store.inited = true;
    loadLocal().then(() => refreshInstalledSet()).then(() => renderStore());
  } else {
    renderStore();
  }
}

function closeStore() {
  $('#store').classList.remove('show');
}

/* ---------------- 找资源 ---------------- */
// 检索走本站代理出口：国内直连 apibay/nyaa 一律超时，客户端自己发请求没有意义。
// 中文关键词由服务端映射成外文原名再检索，前端只管把结果画出来。
const finder = { items: [], busy: false, drawn: false, last: '' };
const FINDER_API = 'https://www.zaixia.org/api/search.php';

// 统计上报：交给内核代理（设备号与字段白名单都在内核里，前端只递事件）
function postTrack(t, a) {
  try {
    fetch('/api/app/track', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ t: t, a: String(a || '').slice(0, 60) }),
    }).catch(() => {});
  } catch (e) { /* 统计失败不影响主流程 */ }
}

function openFinder() {
  $('#finder').classList.add('show');
  if (!finder.drawn) finder.drawn = true;
  loadHotWords();
  setTimeout(() => {
    const q = $('#finder-q');
    if (q && !q.value) q.focus();
  }, 30);
}

/* 今日热词：以前搜索框下面什么都没有，用户得自己想片名。
 * 服务端 api/hotwords.php 每天从豆瓣热映/热剧 + 微博热搜里筛出作品名（新闻标题会被过滤），
 * 这里只负责画成一排可点的词。拉取失败就静默隐藏——推荐词是锦上添花，不能挡住搜索。 */
const HOT_API = 'https://www.zaixia.org/api/hotwords.php?n=12';
async function loadHotWords() {
  const box = $('#finder-hot');
  if (!box || box.dataset.done === '1') return;
  box.dataset.done = '1';
  try {
    const r = await fetch(HOT_API, { method: 'GET' });
    if (!r.ok) throw new Error('HTTP ' + r.status);
    const j = await r.json();
    const words = Array.isArray(j.words) ? j.words.filter((w) => w && String(w).trim()) : [];
    if (!words.length) return;
    box.innerHTML = '<span class="fh-t">今日热门</span>'
      + words.map((w) => '<button class="fo-chip" type="button" data-hot="' + esc(w) + '">' + esc(w) + '</button>').join('');
    box.hidden = false;
    box.addEventListener('click', (ev) => {
      const b = ev.target.closest('button[data-hot]');
      if (!b) return;
      const w = b.getAttribute('data-hot') || '';
      const tab = document.querySelector('#finder-tabs [data-ftab="bt"]');
      if (tab && !tab.classList.contains('on')) tab.click();
      const q = $('#finder-q');
      if (q) q.value = w;
      finderSearch();
    });
  } catch (e) {
    // 拉不到就当作没有这一块，用户照样能自己敲词
    box.dataset.done = '';
  }
}

function closeFinder() {
  $('#finder').classList.remove('show');
}

/* 左轨常驻入口：一步到资源库。
 * 之前资源库藏在「找资源」弹层的第二个 tab 里，用户找不到就等于没有；
 * 这里点一下直接开弹层并切到资源库，tab 的点击交还给 finder 自己的事件委托。 */
(function bindRailLib() {
  const btn = $('#btn-lib');
  if (!btn) return;
  btn.addEventListener('click', () => {
    openFinder();
    const tab = document.querySelector('#finder-tabs [data-ftab="lib"]');
    if (tab && !tab.classList.contains('on')) tab.click();
  });
})();

function finderNote(txt, cls) {
  const el = $('#finder-note');
  if (!el) return;
  el.textContent = txt;
  el.className = cls || '';
}

/** 做种数分档：颜色比数字更快说明"这资源还能不能下动" */
function heatCls(n) {
  const v = Number(n) || 0;
  if (v >= 100) return 'h3';
  if (v >= 20) return 'h2';
  if (v >= 5) return 'h1';
  return 'h0';
}

/* ---------------- 站外直达：本站没搜到/搜得少时，一键去资源库里的站搜同一个词 ----------------
 * 站点表来自 /api/nav.php，只有带 qurl 模板的站能"带词直达结果页"，
 * 其余站点一次探测都过不了（服务端渲染不了、要 POST、要过 CF），只能开首页，所以不放进来。
 * 点开是 target=_blank，壳里的 NewWindowRequested 会交给系统默认浏览器。
 */
const NAVQ = { list: [], at: 0, busy: false };

function navqHost(u) {
  try { return new URL(u).hostname.replace(/^www\./, ''); } catch { return ''; }
}

function navqReady() {
  if (NAVQ.list.length && Date.now() - NAVQ.at < 30 * 60 * 1000) return true;
  return false;
}

async function navqLoad() {
  if (NAVQ.busy || navqReady()) return;
  NAVQ.busy = true;
  try {
    const r = await fetch('https://www.zaixia.org/api/nav.php?limit=500');
    if (r.ok) {
      const j = await r.json();
      const all = Array.isArray(j.list) ? j.list : [];
      NAVQ.list = all.filter((x) => x && x.qurl && String(x.qurl).includes('{q}'))
        .map((x) => ({ ...x, host: navqHost(x.url) }));
      NAVQ.at = Date.now();
      // 数据到得慢时补画一次，用户不用重新搜。只换直达条那一段，
      // 不能重画整个 body——错误提示（关键词过长/连不上）会被覆盖成"没有匹配"。
      if (finder.last && $('#finder').classList.contains('show')) finderRefreshOut();
    }
  } catch { /* 拉不到就安静地不显示直达条，不打断主流程 */ }
  NAVQ.busy = false;
}

function navqUrl(tpl, q) {
  return String(tpl).split('{q}').join(encodeURIComponent(q));
}

function finderOutHtml(q) {
  if (!q) return '';
  const rows = NAVQ.list.slice(0, 12);
  // 点一下在本 App 的窗口里开这个站：磁力链接点了直接进下载。
  // 以前是 target="_blank" 丢给系统浏览器，用户还得复制磁力再粘回来，等于白搭一个入口。
  const chips = rows.map((x) => '<a class="fo-chip" href="' + esc(navqUrl(x.qurl, q)) + '"'
    + ' data-lib-open="1" data-name="' + esc(x.name) + '" data-q="' + esc(q) + '"'
    + ' title="' + esc(x.des || x.url) + '">'
    + esc(x.name) + '<em>' + esc(x.host || '') + '</em></a>').join('');
  const more = '<a class="fo-chip fo-more" href="#" data-lib="1">资源库全部 ›</a>';
  // 标题里的词最多显示 24 字，剩下的用省略号：CSS 也做了单行截断，双保险
  const shown = q.length > 24 ? q.slice(0, 24) + '…' : q;
  return '<div class="finder-out">'
    + '<div class="fo-head"><span class="fo-t" title="' + esc(q) + '">去站外搜「' + esc(shown) + '」</span>'
    + '<span class="fo-hint">点一下在本窗口打开，磁力链接点了直接进下载</span></div>'
    + '<div class="fo-chips">' + (chips || '<span class="fo-hint">正在获取站点…</span>') + more + '</div>'
    + '</div>';
}

/**
 * 站外直达条的点击：桌面壳里交给壳开站内窗口（磁力可接管），
 * 非壳环境（浏览器、手机网页版）退回到新标签打开，功能不丢。
 * 用事件委托，直达条是随时重画的，逐条绑事件会漏。
 */
document.addEventListener('click', (e) => {
  const a = e.target && e.target.closest ? e.target.closest('a[data-lib-open]') : null;
  if (!a) return;
  const web = window.chrome && window.chrome.webview;
  if (!web) return; // 没有壳就让它按 href 正常打开
  e.preventDefault();
  try {
    web.postMessage({
      type: 'lib-open',
      url: a.getAttribute('href') || '',
      name: a.dataset.name || '',
      q: a.dataset.q || '',
    });
  } catch (err) { /* 壳不在就忽略 */ }
}, true);

/** 只替换直达条节点：目录迟到时补画，不动正文（正文可能是错误提示） */
function finderRefreshOut() {
  const old = $('#finder-body .finder-out');
  if (!old) return;
  const html = finderOutHtml(finder.last);
  if (!html) return;
  const tmp = document.createElement('div');
  tmp.innerHTML = html;
  if (tmp.firstElementChild) old.replaceWith(tmp.firstElementChild);
}

function renderFinder() {
  const body = $('#finder-body');
  if (!body) return;
  const out = finderOutHtml(finder.last);
  if (!finder.items.length) {
    body.innerHTML = out + '<div class="finder-idle"><div class="finder-idle-t">本站聚合源没有匹配的资源</div>'
      + '<div class="finder-idle-d">换个关键词，或者直接点上面任意一个站，用同一个词去它那儿搜。</div></div>';
    navqLoad();
    return;
  }
  body.innerHTML = out + finder.items.map((it, i) => {
    const bits = [];
    if (Number(it.size) > 0) bits.push(fmtSize(Number(it.size)));
    if (Number(it.files) > 1) bits.push(Number(it.files) + ' 个文件');
    if (it.source) bits.push(String(it.source).toUpperCase());
    return '<div class="find-row">'
      + '<div class="find-main">'
      + '<div class="find-name">' + esc(it.name) + '</div>'
      + '<div class="find-meta">'
      + '<span class="find-seed ' + heatCls(it.seeders) + '">' + (Number(it.seeders) || 0) + ' 做种</span>'
      + (bits.length ? '<span>' + esc(bits.join(' · ')) + '</span>' : '')
      + '</div></div>'
      + '<button class="btn primary find-go" data-take="' + i + '">下载</button>'
      + '</div>';
  }).join('');
  navqLoad();
}

async function finderSearch() {
  const q = ($('#finder-q').value || '').trim();
  if (!q) { finderNote('输入关键词，回车即可'); return; }
  if (finder.busy) return;

  finder.busy = true;
  finder.last = q;
  const go = $('#finder-go');
  if (go) go.disabled = true;
  finderNote('正在检索「' + q + '」…');
  $('#finder-mapped').textContent = '';
  $('#finder-body').innerHTML = '<div class="finder-idle"><div class="finder-idle-t">检索中…</div>'
    + '<div class="finder-idle-d">首次搜索要先做一次片名映射，大概 1 秒。</div></div>';

  try {
    // 只报关键词本身：给后台看大家在找什么，不报点了哪一条
    postTrack('search', q);
    const r = await fetch(FINDER_API + '?q=' + encodeURIComponent(q) + '&limit=60', { method: 'GET' });
    if (!r.ok) throw new Error('服务返回 ' + r.status);
    const j = await r.json();
    if (j.code !== 0) throw new Error(j.msg || '检索失败');

    finder.items = Array.isArray(j.items) ? j.items : [];
    const tr = Array.isArray(j.translated) ? j.translated : [];
    $('#finder-mapped').textContent = tr.length ? ('已映射 ' + q + ' → ' + tr.join(' / ')) : '';
    finderNote((Number(j.total) || 0) + ' 个结果 · ' + Number(j.elapsed || 0).toFixed(1) + 's'
      + (j.cached ? ' · 缓存' : ''));
    renderFinder();
  } catch (e) {
    finder.items = [];
    const msg = (e && e.message) ? String(e.message) : '网络异常';
    // 服务端上限 60 字（search.php 用 mb_strlen 卡），超了不是网络问题，别让人去查代理
    const tooLong = /过长|太长|too.?long/i.test(msg);
    finderNote(tooLong ? '关键词太长，压到 60 字以内再搜' : ('检索失败：' + msg));
    $('#finder-body').innerHTML = finderOutHtml(q)
      + '<div class="finder-idle"><div class="finder-idle-t">'
      + (tooLong ? '关键词太长，本站聚合源不收' : '连不上检索服务') + '</div>'
      + '<div class="finder-idle-d">'
      + (tooLong ? '压到 60 字以内再搜一次；也可以直接点上面任意一个站，用同一个词去它那儿搜。'
        : '检查网络后重试；开着代理的话，确认代理本身能访问外网。')
      + '</div></div>';
    navqLoad();
  } finally {
    finder.busy = false;
    if (go) go.disabled = false;
  }
}

async function finderTake(i) {
  const it = finder.items[i];
  if (!it || !it.magnet) return;
  const dir = state.config?.downloadDir || '';
  closeFinder();
  try {
    // 走标准建任务流程：种子含多文件时会先弹勾选，别默认把整包几十 GB 拉开
    const r = await createTask(it.magnet, dir);
    if (r && r.peeked) return;
    toast('已加入队列', 'ok');
    await loadTasks();
    await loadOverview();
  } catch (e) {
    toast('加入失败：' + (e && e.message ? e.message : '未知错误'), 'err');
  }
}

async function installFromStore(btn) {
  const repo = btn.dataset.repo;
  const name = btn.dataset.name;
  const title = btn.dataset.title || '';
  if (!repo) return;
  const old = btn.textContent;
  btn.disabled = true;
  btn.textContent = '安装中…';
  note('正在从镜像拉取「' + title + '」，通常 5～15 秒…');
  try {
    const r = await api('/api/app/store/install', { method: 'POST', body: { repoUrl: repo, name, title } });
    btn.textContent = '已安装';
    btn.classList.add('done');
    store.installed.add((r && r.identity) || '');
    note('「' + ((r && r.title) || title) + '」安装完成，已启用');
    toast('已安装 ' + ((r && r.title) || title), 'ok');
    setTimeout(() => note(''), 4000);
  } catch (e) {
    btn.disabled = false;
    btn.textContent = old;
    note('安装失败：' + e.message);
    toast(e.message, 'err');
  }
}

/* 关闭行为三档：外壳点 × 时读 storage\close-mode.txt，
   这里只负责把这个值画成选中的样子，值本身由后端写盘。 */
function paintCloseMode(mode) {
  document.querySelectorAll('#set-close-mode button').forEach((b) => {
    b.classList.toggle('on', b.dataset.mode === mode);
  });
}

/* ED2K 服务器列表：后端按订阅源拉 server.met 落地成本地副本，
   界面只显示条数与上次更新时间，手动更新走 POST。 */
function fmtAge(sec) {
  if (!sec || sec < 0) return '刚刚';
  if (sec < 60) return Math.round(sec) + ' 秒前';
  if (sec < 3600) return Math.round(sec / 60) + ' 分钟前';
  if (sec < 86400) return Math.round(sec / 3600) + ' 小时前';
  return Math.round(sec / 86400) + ' 天前';
}

function fmtBytes(n) {
  if (!n) return '0 B';
  if (n < 1024) return n + ' B';
  if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
  return (n / 1048576).toFixed(1) + ' MB';
}

function setTag(id, cls, txt) {
  const el = $(id);
  if (!el) return;
  el.className = 'ec-tag' + (cls ? ' ' + cls : '');
  el.textContent = txt || '';
}

function paintED2K(st) {
  st = st || {};
  const n = st.count || 0;
  const sEl = $('#ec-servers');
  if (sEl) {
    if (!n) {
      sEl.textContent = st.error ? ('更新失败：' + st.error) : '还没有本地列表';
      sEl.className = 'ec-v bad';
      setTag('#ec-servers-tag', 'bad', '无列表');
    } else {
      let t = n + ' 个 · ' + fmtAge(st.ageSec) + '更新';
      if (st.error) t += ' · 本次刷新失败，沿用旧列表';
      sEl.textContent = t;
      sEl.className = 'ec-v' + (st.error ? ' bad' : '');
      setTag('#ec-servers-tag', st.error ? 'warn' : 'ok', st.error ? '沿用旧列表' : '已就绪');
    }
  }

  // Kad：分两层看。nodes.dat 是磁盘上的种子节点，kad 是内核里真正跑起来的网络。
  const kEl = $('#ec-kad');
  if (kEl) {
    const hasFile = !!st.nodesExist;
    const kad = st.kad || null;
    if (!hasFile && !kad) {
      kEl.textContent = '还没下过 nodes.dat，点下面更新一次';
      kEl.className = 'ec-v bad';
      setTag('#ec-kad-tag', 'bad', '缺失');
    } else if (!kad) {
      kEl.textContent = fmtBytes(st.nodesSize) + ' 节点文件已就位 · ' + fmtAge(st.nodesAgeSec) + '更新，建过 ED2K 任务后开始联网';
      kEl.className = 'ec-v';
      setTag('#ec-kad-tag', 'warn', '未启动');
    } else {
      let t = (kad.bootstrapped ? kad.liveNodes + ' 个在线节点' : '引导中') +
        ' · 已知 ' + (kad.knownNodes || 0) + ' 个';
      if (hasFile) t += ' · 文件 ' + fmtBytes(st.nodesSize);
      kEl.textContent = t;
      kEl.className = 'ec-v';
      setTag('#ec-kad-tag', kad.bootstrapped ? (kad.firewalled ? 'warn' : 'ok') : 'warn',
        kad.bootstrapped ? (kad.firewalled ? 'Low ID' : 'High ID') : '引导中');
    }
  }

  const pEl = $('#ec-ports');
  if (pEl) {
    const tcp = st.listenPort || 4662;
    const udp = st.udpPort || 4672;
    pEl.textContent = 'TCP ' + tcp + ' · UDP ' + udp;
    pEl.className = 'ec-v';
    setTag('#ec-ports-tag', '', '固定');
  }
}

function loadED2K() {
  api('/api/app/ed2k/servers').then(paintED2K).catch(() => {
    const el = $('#ec-servers');
    if (el) { el.textContent = '读取失败'; el.className = 'ec-v bad'; }
    setTag('#ec-servers-tag', 'bad', '读取失败');
  });
}

// UPnP 端口映射：映射成功不等于外网可达，外部地址是私网就得说清楚
function paintUPnP(st) {
  const el = $('#ec-net');
  if (!el) return;
  st = st || {};
  el.title = '';
  const maps = st.mappings || [];
  const ok = maps.filter((m) => m.ok).length;
  if (!maps.length || ok === 0) {
    const err = (st.error || '').replace(/\s+/g, ' ').slice(0, 48);
    el.textContent = err ? ('映射没成功：' + err) : '路由器没开 UPnP，或网络不给映射';
    el.className = 'ec-v bad';
    setTag('#ec-net-tag', 'bad', '受限');
    return;
  }
  let text = ok + '/' + maps.length + ' 条映射';
  if (st.gateway) text += ' · ' + st.gateway;
  if (st.externalIp) text += ' · 外部 ' + st.externalIp + (st.public ? '（公网）' : '（内网）');
  el.textContent = text;
  el.className = 'ec-v' + (st.public ? '' : ' bad');
  if (st.public) {
    setTag('#ec-net-tag', 'ok', '可直连');
  } else {
    setTag('#ec-net-tag', 'warn', '双层 NAT');
  }
  if (st.error) el.title = st.error;
}

function loadUPnP() {
  api('/api/app/upnp').then(paintUPnP).catch(() => {
    const el = $('#ec-net');
    if (el) { el.textContent = '读取失败'; el.className = 'ec-v bad'; }
    setTag('#ec-net-tag', 'bad', '读取失败');
  });
}

// 网络档位：把后端探测结果画到设置里
const NET_MODE_CN = { auto: '自动', conservative: '保守', standard: '标准', aggressive: '激进' };
const NET_LINK_CN = { ethernet: '有线', wifi: 'Wi-Fi', cellular: '移动网络', unknown: '未识别' };

function paintNetProfile(p) {
  const seg = $('#set-netmode');
  if (!seg) return;
  const mode = (p && p.mode) || 'auto';
  seg.querySelectorAll('button').forEach((b) => {
    b.classList.toggle('on', b.dataset.mode === mode);
  });
  const desc = $('#set-netmode-desc');
  if (!desc) return;
  if (p && p.effective) {
    desc.textContent = (p.note || '') +
      ' · 生效 ' + (NET_MODE_CN[p.effective] || p.effective) +
      ' · HTTP 连接 ' + p.httpConns + ' / 并发 ' + p.maxRunning +
      ' · 探测 ' + p.reachable + '/' + p.targets + ' 可达';
  }
}

async function pickNetMode(mode) {
  try {
    const data = await api('/api/app/netprofile', { method: 'POST', body: { mode } });
    paintNetProfile(data);
    if (data) {
      $('#set-conn').value = data.httpConns;
      $('#set-max').value = data.maxRunning;
      if (state.config && state.config.protocolConfig) {
        const pc = state.config.protocolConfig;
        const key = pc.http ? 'http' : (pc.Http ? 'Http' : '');
        if (key) pc[key].connections = data.httpConns;
        state.config.maxRunning = data.maxRunning;
      }
    }
    toast('已切到' + (NET_MODE_CN[mode] || mode) + '档');
  } catch (e) {
    toast('切档失败：' + e.message);
  }
}

function openSettings() {
  const cfg = state.config || {};
  $('#set-dir').value = cfg.downloadDir || '';
  $('#set-max').value = cfg.maxRunning || 5;
  const http = (cfg.protocolConfig && (cfg.protocolConfig.http || cfg.protocolConfig.Http)) || {};
  $('#set-conn').value = http.connections || 16;

  $('#set-autostart').checked = !!cfg.autoStartTasks;
  $('#set-autoextract').checked = !!(cfg.archive && cfg.archive.autoExtract);
  $('#set-deleteextract').checked = !!(cfg.archive && cfg.archive.deleteAfterExtract);
  $('#set-autotorrent').checked = !!(cfg.autoTorrent && cfg.autoTorrent.enable);
  $('#set-autoclean').checked = !!cfg.autoDeleteMissingFileTasks;

  const bt = (cfg.protocolConfig && (cfg.protocolConfig.bt || cfg.protocolConfig.Bt)) || {};
  $('#set-btport').value = bt.listenPort || '';
  $('#set-bttracker').checked = bt.autoUpdateTrackers !== false;
  $('#set-trackers').value = Array.isArray(bt.customTrackers) ? bt.customTrackers.join('\n') : '';
  // 保种三件套（内核字段 seedKeep / seedRatio / seedTime，时间是秒）
  $('#set-seedkeep').checked = bt.seedKeep === true;
  $('#set-seedratio').value = bt.seedRatio || '';
  $('#set-seedtime').value = bt.seedTime ? Math.round(bt.seedTime / 60) : '';

  // 网络档位：探测结果在后端，单独读
  api('/api/app/netprofile').then((r) => {
    paintNetProfile(r);
  }).catch(() => {});

  // 系统：开机自启与通知开关都在后端，单独读
  api('/api/app/autostart').then((r) => {
    $('#set-autolaunch').checked = !!(r && r.enable);
  }).catch(() => {});
  api('/api/app/notify').then((r) => {
    $('#set-notify').checked = !(r && r.enable === false);
    if (r && r.logDir) state.logDir = r.logDir;
  }).catch(() => {});
  // 关闭行为：三种落点，读不到就按默认的悬浮小窗渲染
  api('/api/app/close-mode').then((mode) => paintCloseMode(mode || 'float'))
    .catch(() => paintCloseMode('float'));
  // ED2K 服务器列表状态：条数 + 上次更新时间
  loadED2K();
  // 路由器端口映射状态：成功几条、外部地址是不是公网
  loadUPnP();
  $('#log-note').textContent = '';

  const px = cfg.proxy || {};
  $('#set-proxy-mode').value = px.enable ? (px.system ? 'system' : 'custom') : 'off';
  $('#set-proxy-scheme').value = px.scheme || 'http';
  $('#set-proxy-host').value = px.host || '';
  $('#set-proxy-usr').value = px.usr || '';
  $('#set-proxy-pwd').value = px.pwd || '';
  toggleProxyCustom();

  // 全局限速：从自研接口读，单位按数值大小自动选 MB/s 或 KB/s
  api('/api/app/ratelimit').then((r) => {
    const bps = (r && r.global) || 0;
    if (bps >= 1048576) {
      $('#set-speed-unit').value = '1048576';
      $('#set-speed').value = Math.round((bps / 1048576) * 100) / 100;
    } else if (bps > 0) {
      $('#set-speed-unit').value = '1024';
      $('#set-speed').value = Math.round(bps / 1024);
    } else {
      $('#set-speed-unit').value = '1048576';
      $('#set-speed').value = 0;
    }
  }).catch(() => {});

  // 分类目录
  $('#set-autocat').checked = cfg.autoCategorize === true;
  renderCategories(cfg.categories);

  // 通知与脚本
  const wh = cfg.webhook || {};
  const sc = cfg.script || {};
  $('#set-webhook-on').checked = !!wh.enable;
  $('#set-webhook-urls').value = Array.isArray(wh.urls) ? wh.urls.join('\n') : '';
  $('#set-script-on').checked = !!sc.enable;
  $('#set-script-paths').value = Array.isArray(sc.paths) ? sc.paths.join('\n') : '';
  $('#webhook-test-note').textContent = '';

  $('#settings').classList.add('show');
  // 弹窗打开时滚回顶部，别停在上次看的位置
  const sheet = $('#settings').querySelector('.sheet');
  if (sheet) sheet.scrollTop = 0;
  loadExtensions();
}

// 内置分类的默认值，与内核 builtinCategoryExtensions 保持一致
const CAT_DEFS = [
  { key: 'categoryMusic', label: '音乐', sub: 'Music', exts: 'mp3,flac,wav,aac,ogg,m4a,wma,ape' },
  { key: 'categoryVideo', label: '视频', sub: 'Video', exts: 'mp4,mkv,avi,mov,wmv,flv,webm,m4v,mpg,mpeg,3gp' },
  { key: 'categoryDocument', label: '文档', sub: 'Document', exts: 'pdf,doc,docx,xls,xlsx,ppt,pptx,txt,md,csv,epub,rtf' },
  { key: 'categoryProgram', label: '程序', sub: 'Program', exts: 'exe,msi,msix,apk,dmg,deb,rpm,pkg,appimage' },
];

function catRowHtml(row) {
  const del = row.builtin ? '' : '<button type="button" class="mini-btn cat-del">删</button>';
  return '<div class="cat-row" data-builtin="' + (row.builtin ? '1' : '0') + '" data-key="' + esc(row.key) + '">' +
    '<input class="cat-name" value="' + esc(row.label) + '" placeholder="分类名"' + (row.builtin ? ' readonly' : '') + '>' +
    '<input class="cat-path" value="' + esc(row.path) + '" placeholder="留空=默认目录/' + esc(row.label) + '" spellcheck="false">' +
    '<input class="cat-exts" value="' + esc(row.exts) + '" placeholder="mp3,flac" spellcheck="false">' +
    del +
    '</div>';
}

function renderCategories(cats) {
  const box = $('#cat-list');
  if (!box) return;
  const list = Array.isArray(cats) ? cats.filter((c) => c && !c.isDeleted) : [];
  const rows = CAT_DEFS.map((d) => {
    const c = list.find((x) => x && x.nameKey === d.key) || {};
    const exts = Array.isArray(c.extensions) && c.extensions.length ? c.extensions.join(',') : d.exts;
    return { key: d.key, label: d.label, path: c.path || '', exts, builtin: true };
  });
  list.filter((x) => !x.isBuiltIn && (x.name || x.path)).forEach((c) => {
    rows.push({
      key: '',
      label: c.name || '',
      path: c.path || '',
      exts: Array.isArray(c.extensions) ? c.extensions.join(',') : '',
      builtin: false,
    });
  });
  box.innerHTML = rows.map(catRowHtml).join('') +
    '<button type="button" class="mini-btn" id="cat-add">＋ 添加分类</button>';
}

function collectCategories() {
  const box = $('#cat-list');
  if (!box) return [];
  const out = [];
  box.querySelectorAll('.cat-row').forEach((row) => {
    const builtin = row.dataset.builtin === '1';
    const name = row.querySelector('.cat-name').value.trim();
    let path = row.querySelector('.cat-path').value.trim();
    const exts = row.querySelector('.cat-exts').value
      .split(/[,，\s]+/)
      .map((s) => s.trim().replace(/^\.+/, '').toLowerCase())
      .filter(Boolean);
    if (builtin) {
      // 内核按 category.path 原样路由，空路径会退回默认目录而不会自动建子目录，
      // 所以这里把「留空」翻译成 默认目录/分类名，保证「留空=自动归档」的提示是真的。
      if (!path) {
        const base = ($('#set-dir').value || '').trim().replace(/[\\/]+$/, '');
        const def = CAT_DEFS.find((d) => d.key === row.dataset.key);
        if (base && def && def.sub) path = base + '\\' + def.sub;
      }
      out.push({ name: '', nameKey: row.dataset.key, isBuiltIn: true, path, extensions: exts });
    } else if (name) {
      out.push({ name, path, extensions: exts });
    }
  });
  return out;
}

function toggleProxyCustom() {
  const box = $('#proxy-custom');
  if (box) box.hidden = $('#set-proxy-mode').value !== 'custom';
}

async function saveSettings() {
  const cfg = state.config || {};
  const next = JSON.parse(JSON.stringify(cfg));
  next.downloadDir = $('#set-dir').value.trim();
  next.maxRunning = Math.max(1, parseInt($('#set-max').value) || 5);
  next.protocolConfig = next.protocolConfig || {};
  const key = next.protocolConfig.http !== undefined || next.protocolConfig.Http === undefined ? 'http' : 'Http';
  next.protocolConfig[key] = next.protocolConfig[key] || {};
  next.protocolConfig[key].connections = Math.max(1, parseInt($('#set-conn').value) || 16);

  // 下载行为开关
  next.autoStartTasks = $('#set-autostart').checked;
  next.archive = next.archive || {};
  next.archive.autoExtract = $('#set-autoextract').checked;
  next.archive.deleteAfterExtract = $('#set-deleteextract').checked;
  next.autoTorrent = next.autoTorrent || {};
  next.autoTorrent.enable = $('#set-autotorrent').checked;
  next.autoDeleteMissingFileTasks = $('#set-autoclean').checked;

  // BT 参数（键名大小写跟内核保持一致，别重复造一份）
  const btKey = next.protocolConfig.bt !== undefined || next.protocolConfig.Bt === undefined ? 'bt' : 'Bt';
  next.protocolConfig[btKey] = next.protocolConfig[btKey] || {};
  const bt = next.protocolConfig[btKey];
  const port = parseInt($('#set-btport').value);
  bt.listenPort = port > 0 ? port : 0;   // 清空即回到内核默认
  bt.autoUpdateTrackers = $('#set-bttracker').checked;
  bt.customTrackers = $('#set-trackers').value
    .split(/\s+/).map((s) => s.trim()).filter(Boolean);
  // 保种：seedTime 内核按秒存，界面按分钟填
  bt.seedKeep = $('#set-seedkeep').checked;
  const ratio = parseFloat($('#set-seedratio').value) || 0;
  const seedMin = parseFloat($('#set-seedtime').value) || 0;
  bt.seedRatio = ratio > 0 ? ratio : 0;
  bt.seedTime = seedMin > 0 ? Math.round(seedMin * 60) : 0;

  // 代理：off / 跟随系统 / 自定义
  const mode = $('#set-proxy-mode').value;
  next.proxy = next.proxy || {};
  next.proxy.enable = mode !== 'off';
  next.proxy.system = mode === 'system';
  next.proxy.scheme = $('#set-proxy-scheme').value;
  next.proxy.host = $('#set-proxy-host').value.trim();
  next.proxy.usr = $('#set-proxy-usr').value.trim();
  next.proxy.pwd = $('#set-proxy-pwd').value;

  if (next.proxy.enable && !next.proxy.system && !next.proxy.host) {
    toast('选了自定义代理但没填地址', 'err');
    return;
  }

  // 分类目录
  const cats = collectCategories();
  next.autoCategorize = $('#set-autocat').checked;
  next.categories = cats;
  if (next.autoCategorize && cats.length === 0) {
    toast('开了自动归档但没有任何分类', 'err');
    return;
  }

  // 通知与脚本
  next.webhook = {
    enable: $('#set-webhook-on').checked,
    urls: $('#set-webhook-urls').value.split(/\s+/).map((s) => s.trim()).filter(Boolean),
  };
  next.script = {
    enable: $('#set-script-on').checked,
    paths: $('#set-script-paths').value.split(/\r?\n/).map((s) => s.trim()).filter(Boolean),
  };

  // 全局限速走自研接口（内核配置里没有这一项）
  const speedNum = parseFloat($('#set-speed').value) || 0;
  const bps = Math.max(0, Math.round(speedNum * parseInt($('#set-speed-unit').value, 10)));

  try {
    await api('/api/v1/config', { method: 'PUT', body: next });
    const rl = await api('/api/app/ratelimit', { method: 'POST', body: { global: bps } });
    // 开机自启与桌面通知不属于内核配置，各自落到注册表和 storage\notify.txt
    const wantLaunch = $('#set-autolaunch').checked;
    const wantNotify = $('#set-notify').checked;
    await api('/api/app/autostart', { method: 'POST', body: { enable: wantLaunch } });
    await api('/api/app/notify', { method: 'POST', body: { enable: wantNotify } });
    state.config = next;
    $('#settings').classList.remove('show');
    toast(bps > 0 ? '设置已保存，限速 ' + fmtSpeed(bps).value + ' ' + fmtSpeed(bps).unit + ' 已生效' : '设置已保存，已取消限速', 'ok');
    await loadOverview();
  } catch (e) {
    toast(e.message, 'err');
  }
}

/* ---------------- 实时通道 ---------------- */
function connectEvents() {
  const es = new EventSource('/events');
  es.addEventListener('hello', () => {
    state.connected = true;
    $('#live-dot').classList.remove('off');
    $('#live-txt').textContent = '实时通道已连接';
  });
  es.addEventListener('task', (e) => {
    let ev;
    try { ev = JSON.parse(e.data); } catch { return; }
    onTaskEvent(ev);
  });
  es.onerror = () => {
    state.connected = false;
    $('#live-dot').classList.add('off');
    $('#live-txt').textContent = '实时通道断开，重连中';
  };
}

function onTaskEvent(ev) {
  const t = state.tasks.find((x) => x.id === ev.taskId);

  if (ev.type === 'task.delete') {
    state.tasks = state.tasks.filter((x) => x.id !== ev.taskId);
    if (state.selected === ev.taskId) closeDrawer();
    render();
    return;
  }

  if (!t) {
    // 新任务：事件里没有完整元数据，拉一次列表
    loadTasks();
    loadOverview();
    return;
  }

  if (ev.status) t.status = ev.status;
  if (ev.percent !== undefined || ev.downloaded !== undefined) {
    t.progress = t.progress || {};
    if (ev.downloaded !== undefined) t.progress.downloaded = ev.downloaded;
    if (ev.speed !== undefined) t.progress.speed = ev.speed;
    if (ev.uploaded !== undefined) t.progress.uploaded = ev.uploaded;
    if (ev.uploadSpeed !== undefined) t.progress.uploadSpeed = ev.uploadSpeed;
  }
  if (ev.error) t.error = { code: 'event', detail: ev.error };

  patchRow(t);
  if (state.selected === t.id) renderDrawer(t);
  if (ev.type === 'task.done' || ev.type === 'task.error') loadOverview();
}

// 局部刷新单行，避免整表重排导致的滚动跳动
function patchRow(t) {
  const row = document.querySelector(`.row[data-id="${CSS.escape(t.id)}"]`);
  if (!row) { render(); return; }
  // 状态档位变化会牵动徽章文案、按钮图标、进度条配色，整行重绘比逐点打补丁稳
  if (row.dataset.st !== t.status) { render(); return; }

  const pct = pctOf(t);
  const total = totalOf(t);
  const got = gotOf(t);
  const st = taskState(t);
  const spd = fmtSpeed(t.progress?.speed || 0);
  const notRunning = t.status !== 'running';
  const idle = notRunning || (t.progress?.speed || 0) <= 0;

  const bar = row.querySelector('.bar');
  const fill = row.querySelector('.bar > b');
  if (fill) fill.style.width = pct.toFixed(1) + '%';
  if (bar) {
    const base = t.status === 'done' ? 'done' : t.status === 'error' ? 'err' : t.status === 'pause' ? 'paused' : '';
    bar.className = 'bar ' + [base, st.cls === 'run' ? 'run' : ''].filter(Boolean).join(' ');
  }

  const set = (role, html) => {
    const el = row.querySelector(`[data-role="${role}"]`);
    if (el) el.innerHTML = html;
  };
  set('state', st.text);
  const tagEl = row.querySelector('[data-role="state"]');
  if (tagEl) tagEl.className = 'tag ' + st.cls;

  set('pct', `${pct.toFixed(1)}<small>%</small>`);
  set('size', total > 0 ? `已下 <b>${fmtSize(got)}</b> / ${fmtSize(total)}` : '等待服务器返回文件大小');

  const spdEl = row.querySelector('[data-role="spd"]');
  if (spdEl) {
    spdEl.className = 'spd' + (notRunning ? ' idle' : idle ? ' zero' : '');
    spdEl.innerHTML = notRunning ? '—' : `${spd.value}<small>${idle ? 'B/s' : spd.unit}</small>`;
  }
  const etaEl = row.querySelector('[data-role="eta"]');
  if (etaEl) {
    const et = fmtEta(t);
    etaEl.className = 'eta' + (et === '—' ? ' idle' : '');
    etaEl.textContent = et;
  }
  renderCounts();
}

/* ---------------- 速度曲线 ---------------- */
function drawSpark() {
  const cv = $('#spark');
  const dpr = window.devicePixelRatio || 1;
  const cssW = 120, cssH = 28;
  if (cv.width !== Math.round(cssW * dpr) || cv.height !== Math.round(cssH * dpr)) {
    cv.width = Math.round(cssW * dpr);
    cv.height = Math.round(cssH * dpr);
    cv.style.width = cssW + 'px';
    cv.style.height = cssH + 'px';
  }
  const ctx = cv.getContext('2d');
  const W = cv.width, H = cv.height;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.clearRect(0, 0, W, H);
  ctx.scale(dpr, dpr);
  const w = cssW, h = cssH;

  // 网格
  ctx.strokeStyle = 'rgba(255,255,255,.05)';
  ctx.lineWidth = 1;
  for (let i = 1; i < 3; i++) {
    const y = (h / 3) * i;
    ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(w, y); ctx.stroke();
  }

  const data = state.speeds;
  // 数据不足时不绘制，避免单点被填充成一个色块
  if (data.length < 3 || Math.max(...data) <= 0) {
    ctx.strokeStyle = 'rgba(245,165,36,.35)';
    ctx.beginPath(); ctx.moveTo(0, h - 2); ctx.lineTo(w, h - 2); ctx.stroke();
    return;
  }

  const max = Math.max(...data, 1) * 1.22;   // 留 22% 顶部余量，速度平稳时不至于把面积填满成色块
  const minV = Math.min(...data);
  // 速度几乎平稳时只描线不填充：否则面积会渲染成一整块橙条，看起来像空占位
  const flat = (Math.max(...data) - minV) <= Math.max(...data) * 0.10;
  const stepX = w / (data.length - 1);
  const px = (i) => i * stepX;
  const py = (v) => h - (v / max) * (h - 4) - 2;

  if (!flat) {
    const grad = ctx.createLinearGradient(0, 0, 0, h);
    grad.addColorStop(0, 'rgba(245,165,36,.14)');
    grad.addColorStop(1, 'rgba(245,165,36,0)');
    ctx.beginPath();
    ctx.moveTo(px(0), h);
    data.forEach((v, i) => ctx.lineTo(px(i), py(v)));
    ctx.lineTo(px(data.length - 1), h);
    ctx.closePath();
    ctx.fillStyle = grad;
    ctx.fill();
  }

  ctx.beginPath();
  data.forEach((v, i) => (i ? ctx.lineTo(px(i), py(v)) : ctx.moveTo(px(i), py(v))));
  ctx.strokeStyle = '#F5A524';
  ctx.lineWidth = 1.4;
  ctx.lineJoin = 'round';
  ctx.stroke();

  const lx = px(data.length - 1), ly = py(data[data.length - 1]);
  ctx.beginPath(); ctx.arc(lx, ly, 2, 0, Math.PI * 2);
  ctx.fillStyle = '#FFC761'; ctx.fill();
}

/* ---------------- 事件绑定 ---------------- */
function bind() {
  $$('.nav-item').forEach((el) => {
    el.onclick = () => {
      $$('.nav-item').forEach((x) => x.classList.remove('active'));
      el.classList.add('active');
      state.filter = el.dataset.filter;
      render();
    };
  });

  $('#btn-new').onclick = () => showComposer(!$('#composer').classList.contains('show'));
  $('#btn-cancel-new').onclick = () => showComposer(false);
  $('#btn-submit').onclick = submitNew;
  $('#url-input').onkeydown = (e) => {
    if (e.key === 'Enter') { e.preventDefault(); submitNew(); }
    if (e.key === 'Escape') showComposer(false);
  };

  $('#search').oninput = (e) => { state.query = e.target.value; render(); };

  // 行点击：选中 + 打开详情；操作按钮不冒泡
  $('#list').onclick = (e) => {
    const row = e.target.closest('.row');
    if (!row) return;
    const id = row.dataset.id;
    const t = state.tasks.find((x) => x.id === id);
    if (!t) return;
    const actBtn = e.target.closest('[data-act]');
    if (actBtn) { e.stopPropagation(); doAction(actBtn.dataset.act, t); return; }
    if (state.selected === id) closeDrawer();
    else openDrawer(id);
  };

  $('#btn-settings').onclick = openSettings;
  document.querySelectorAll('#set-netmode button').forEach((b) => {
    b.onclick = () => pickNetMode(b.dataset.mode);
  });

  // 关闭行为三档：点一下立刻落盘，不用等"保存"
  document.querySelectorAll('#set-close-mode button').forEach((b) => {
    b.onclick = async () => {
      try {
        const mode = await api('/api/app/close-mode', { method: 'POST', body: { mode: b.dataset.mode } });
        paintCloseMode(mode || b.dataset.mode);
        toast('已保存，点右上角 × 时按这个来');
      } catch (e) {
        toast(e.message, 'err');
      }
    };
  });

  // ED2K 服务器列表：手动刷新一次，最长等 12 秒
  $('#btn-ed2k-refresh').onclick = async () => {
    const btn = $('#btn-ed2k-refresh');
    const old = btn.textContent;
    btn.disabled = true;
    btn.textContent = '更新中…';
    try {
      await api('/api/app/ed2k/servers', { method: 'POST' });
      loadED2K();
      toast('ED2K 服务器列表已更新');
    } catch (e) {
      toast('更新失败：' + e.message, 'err');
    } finally {
      btn.disabled = false;
      btn.textContent = old;
    }
  };

  // 路由器端口映射：重新发现网关并重加映射，最长等 20 秒
  $('#btn-upnp-refresh').onclick = async () => {
    const btn = $('#btn-upnp-refresh');
    const old = btn.textContent;
    btn.disabled = true;
    btn.textContent = '映射中…';
    try {
      const st = await api('/api/app/upnp', { method: 'POST' });
      paintUPnP(st);
      const ok = (st.mappings || []).filter((m) => m.ok).length;
      toast(ok ? '端口映射成功 ' + ok + ' 条' : '映射失败，看设置里的提示', ok ? 'ok' : 'err');
    } catch (e) {
      toast('映射失败：' + e.message, 'err');
    } finally {
      btn.disabled = false;
      btn.textContent = old;
    }
  };

  // 分类目录：增删行用事件委托，行是动态渲染的
  $('#cat-list').onclick = (ev) => {
    if (ev.target.id === 'cat-add') {
      const box = $('#cat-list');
      const add = $('#cat-add');
      const row = document.createElement('div');
      row.className = 'cat-row';
      row.dataset.builtin = '0';
      row.dataset.key = '';
      row.innerHTML = '<input class="cat-name" placeholder="分类名"><input class="cat-path" placeholder="留空=默认目录/分类名" spellcheck="false"><input class="cat-exts" placeholder="mp3,flac" spellcheck="false"><button type="button" class="mini-btn cat-del">删</button>';
      box.insertBefore(row, add);
      row.querySelector('.cat-name').focus();
      return;
    }
    const del = ev.target.closest('.cat-del');
    if (del) del.closest('.cat-row').remove();
  };

  // 打开日志目录：日志写 storage\zaixia.log，目录由 /api/app/notify 带回来
  $('#btn-openlog').onclick = async () => {
    const noteEl = $('#log-note');
    const dir = state.logDir;
    if (!dir) { noteEl.textContent = '还没拿到日志目录'; noteEl.className = 'test-note err'; return; }
    try {
      await api('/api/app/open', { method: 'POST', body: { path: dir } });
      noteEl.textContent = '已打开';
      noteEl.className = 'test-note ok';
    } catch (e) {
      noteEl.textContent = '打开失败：' + e.message;
      noteEl.className = 'test-note err';
    }
  };

  // Webhook 测试：只发第一条地址，内核会真发一次 POST
  $('#btn-webhook-test').onclick = async () => {
    const noteEl = $('#webhook-test-note');
    const url = ($('#set-webhook-urls').value.split(/\s+/).filter(Boolean)[0]) || '';
    if (!url) { toast('先填一个 Webhook 地址', 'err'); return; }
    noteEl.textContent = '发送中…';
    noteEl.className = 'test-note';
    try {
      await api('/api/v1/webhook/test', { method: 'POST', body: { url } });
      noteEl.textContent = '对方已收到 ✓';
      noteEl.className = 'test-note ok';
    } catch (e) {
      noteEl.textContent = '失败：' + e.message;
      noteEl.className = 'test-note err';
    }
  };
  $('#btn-finder').onclick = openFinder;
  $('#finder-close').onclick = closeFinder;
  $('#finder-go').onclick = finderSearch;
  $('#finder-q').onkeydown = (ev) => {
    // 中文输入法选词时同样会发 Enter（isComposing=true，keyCode 229）。
    // 不挡这一下，用户敲拼音按回车选词就会拿半截拼音去搜。
    if (ev.key === 'Enter' && !ev.isComposing && ev.keyCode !== 229) {
      ev.preventDefault();
      finderSearch();
    }
  };
  $('#finder').onclick = (ev) => {
    if (ev.target.id === 'finder') { closeFinder(); return; }
    // 「资源库全部 ›」：不跳站，就地切到资源库那一页
    const lib = ev.target.closest('[data-lib]');
    if (lib) {
      ev.preventDefault();
      const tab = document.querySelector('#finder-tabs [data-ftab="lib"]');
      if (tab && !tab.classList.contains('on')) tab.click();
      return;
    }
    const t = ev.target.closest('[data-take]');
    if (t) finderTake(Number(t.dataset.take));
  };
  $('#btn-store').onclick = openStore;
  $('#store-close').onclick = closeStore;
  $('#store-sort').onchange = () => { store.sort = $('#store-sort').value; renderStore(); };
  let qTimer = null;
  $('#store-q').oninput = () => {
    clearTimeout(qTimer);
    qTimer = setTimeout(() => { store.q = $('#store-q').value; renderStore(); }, 220);
  };
  $('#store-sync').onclick = syncOfficial;
  $('#store').onclick = async (ev) => {
    if (ev.target.id === 'store') { closeStore(); return; }
    const tab = ev.target.closest('.store-tabs button');
    if (tab) {
      document.querySelectorAll('.store-tabs button').forEach((b) => b.classList.toggle('on', b === tab));
      store.tab = tab.dataset.tab;
      renderStore();
      return;
    }
    const ins = ev.target.closest('[data-repo]');
    if (ins) { installFromStore(ins); return; }
    const cfg = ev.target.closest('[data-config]');
    if (cfg) { openExtConfig(cfg.dataset.config); return; }
    const sw = ev.target.closest('[data-switch]');
    if (sw) {
      const on = sw.dataset.on === '1';
      try {
        await api('/api/v1/extensions/' + encodeURIComponent(sw.dataset.switch) + '/switch', {
          method: 'PUT', body: { status: !on },
        });
        renderStore();
      } catch (e) { toast(e.message, 'err'); }
      return;
    }
    const rm = ev.target.closest('[data-remove]');
    if (rm) {
      if (!window.confirm('确定移除这个插件？插件目录会一起删掉。')) return;
      try {
        await api('/api/app/ext/remove', { method: 'POST', body: { identity: rm.dataset.remove } });
        store.installed.delete(rm.dataset.remove);
        toast('已移除', 'ok');
        renderStore();
      } catch (e) { toast(e.message, 'err'); }
    }
  };
  $('#ext-list').onclick = async (ev) => {
    const btn = ev.target.closest('[data-act="toggle"]');
    if (!btn) return;
    const item = btn.closest('.ext-item');
    const id = item.dataset.id;
    const turningOff = btn.classList.contains('on');
    try {
      await api('/api/v1/extensions/' + encodeURIComponent(id) + '/switch', {
        method: 'PUT',
        body: { status: !turningOff },
      });
      await loadExtensions();
      toast(turningOff ? '插件已关闭' : '插件已启用', 'ok');
    } catch (e) {
      toast(e.message, 'err');
    }
  };
  $('#set-cancel').onclick = () => $('#settings').classList.remove('show');
  // 设置 → 关于与更新：交给壳层去探版本，壳层弹原生对话框给结论
  (function bindCheckUpdate() {
    const btn = document.getElementById('btn-check-update');
    const note = document.getElementById('upd-note');
    const verEl = document.getElementById('upd-ver');
    // 壳层会注入真实版本号，浏览器直开时保留占位
    if (verEl && window.__ZX_VER) verEl.textContent = window.__ZX_VER;
    if (!btn) return;
    btn.onclick = () => {
      const web = window.chrome && window.chrome.webview;
      if (!web) {
        if (note) note.textContent = '网页版没有自更新，请到官网下载';
        return;
      }
      try {
        web.postMessage({ type: 'check-update' });
        if (note) note.textContent = '正在连接版本服务器…';
        btn.disabled = true;
        setTimeout(() => { btn.disabled = false; }, 12000);
      } catch (e) {
        if (note) note.textContent = '发起检查失败';
      }
    };
  })();
  $('#set-save').onclick = saveSettings;
  $('#set-proxy-mode').onchange = toggleProxyCustom;
  $('#extcfg-cancel').onclick = () => { $('#extcfg').classList.remove('show'); extCfgId = null; };
  $('#extcfg-save').onclick = saveExtConfig;
  $('#extcfg').onclick = (e) => { if (e.target.id === 'extcfg') { $('#extcfg').classList.remove('show'); extCfgId = null; } };
  $('#qkpeek-close').onclick = () => $('#qkpeek').classList.remove('show');
  $('#qkpeek-cfg').onclick = gotoCookieConfig;
  $('#qkpeek-list').onchange = (e) => {
    const cb = e.target.closest('.qk-ck');
    if (!cb) return;
    const n = cb.dataset.name;
    if (cb.checked) peekSel.add(n); else peekSel.delete(n);
    updatePeekSel();
  };
  $('#btn-retry-all').onclick = async () => {
    const fails = state.tasks.filter((t) => t.status === 'error');
    if (!fails.length) return;
    const btn = $('#btn-retry-all');
    btn.disabled = true;
    btn.textContent = '重试中…';
    let ok = 0;
    for (const t of fails) {
      try {
        await api('/api/v1/tasks/' + encodeURIComponent(t.id) + '/continue', { method: 'PUT' });
        ok++;
      } catch (e) { /* 单个失败不阻断其余的 */ }
    }
    btn.disabled = false;
    btn.textContent = '全部重试';
    toast(ok === fails.length ? '已重试 ' + ok + ' 个任务' : '只重试成功 ' + ok + '/' + fails.length + ' 个', ok ? 'ok' : 'err');
    await loadTasks();
    await loadOverview();
  };
  $('#qkpeek').onclick = (e) => { if (e.target.id === 'qkpeek') $('#qkpeek').classList.remove('show'); };

  // 多文件选择
  $('#pk-list').onchange = (e) => {
    const cb = e.target.closest('input[type=checkbox]');
    if (!cb) return;
    pkItems[Number(cb.dataset.i)].on = cb.checked;
    renderPick();
  };
  $('#pk-all').onchange = (e) => {
    pkItems.forEach((x) => { x.on = e.target.checked; });
    renderPick();
  };
  $('#pk-ok').onclick = () => closePick(pkItems.filter((x) => x.on).map((x) => x.f));
  $('#pk-cancel').onclick = () => closePick(null);
  $('#pickfiles').onclick = (e) => { if (e.target.id === 'pickfiles') closePick(null); };

  // 百度引导
  $('#bd-cancel').onclick = () => $('#bdguide').classList.remove('show');
  $('#bd-cfg').onclick = gotoBaiduConfig;
  $('#bd-open').onclick = () => {
    api('/api/app/openurl', { method: 'POST', body: { url: 'https://pan.baidu.com' } })
      .then(() => $('#bdguide').classList.remove('show'))
      .catch((e) => toast(e.message, 'err'));
  };
  $('#bdguide').onclick = (e) => { if (e.target.id === 'bdguide') $('#bdguide').classList.remove('show'); };

  // 插件配置里的“测试连接”
  $('#extcfg-test').onclick = async () => {
    if (!extCfgId) return;
    const btn = $('#extcfg-test');
    const raw = btn.textContent;
    btn.disabled = true;
    btn.textContent = '测试中…';
    try {
      const r = await api('/api/app/ext/test?identity=' + encodeURIComponent(extCfgId));
      if (r.ok) toast('连接正常：' + (r.user || '已登录') + (r.extra ? ' · ' + r.extra : ''), 'ok');
      else toast(r.msg || '凭据不可用', 'err');
    } catch (e) {
      toast(e.message, 'err');
    } finally {
      btn.disabled = false;
      btn.textContent = raw;
    }
  };
  $('#btn-folder').onclick = () => {
    const dir = state.overview.downloadDir || '';
    if (!dir) { toast('下载目录尚未初始化', 'err'); return; }
    // 不等后端：explorer 冷启动慢，先给反馈
    api('/api/app/open', { method: 'POST', body: { path: dir } }).catch((e) => toast(e.message, 'err'));
    toast('正在打开 ' + dir, 'ok');
  };
  $('#settings').onclick = (e) => { if (e.target.id === 'settings') $('#settings').classList.remove('show'); };
  $$('.theme-dot').forEach((b) => { b.onclick = () => applyTheme(b.dataset.theme); });
  $('#sniff-add').onclick = addSniffed;
  $('#sniff-ignore').onclick = () => {
    if (sniff.shown) sniff.ignored.add(sniff.shown);
    hideSniff();
  };

  document.onkeydown = (e) => {
    const typing = ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName);
    if (e.key === '/' && !typing) { e.preventDefault(); $('#search').focus(); }
    if ((e.key === 'n' || e.key === 'N') && !typing && !e.ctrlKey && !e.metaKey) { e.preventDefault(); showComposer(true); }
    if (e.key === 'Escape') { showComposer(false); $('#settings').classList.remove('show'); closeDrawer(); }
  };
}

/* ---------------- 启动 ---------------- */
async function boot() {
  let saved = 'light';
  try { saved = localStorage.getItem(THEME_KEY) || 'light'; } catch { /* ignore */ }
  applyTheme(saved);
  bind();
  connectEvents();
  await Promise.all([loadTasks(), loadOverview(), loadConfig()]);

  // 每 1 秒采样速度曲线，每 5 秒对账总览（事件已覆盖大部分更新）
  setInterval(() => {
    state.speeds.push(state.overview.speed || 0);
    if (state.speeds.length > 60) state.speeds.shift();
    drawSpark();
  }, 1000);

  setInterval(loadOverview, 5000);

  // 源数量单独走轻量接口：BT / ED2K 的"连到几个源"是解释速度的关键，
  // 但把它塞进任务列表会让每次刷新都去抓 peer 列表，太重。
  loadPeers();
  setInterval(loadPeers, 4000);

  // 剪贴板嗅探：先把当前内容吃掉，避免一启动就弹已有的复制内容
  try { sniff.last = String(await api('/api/app/clipboard') || '').trim(); } catch { /* ignore */ }
  setInterval(pollClipboard, 1200);

  // 兜底对账：事件丢失时靠它补齐
  setInterval(async () => {
    if (state.tasks.some((t) => t.status === 'running' || t.status === 'wait')) await loadTasks();
  }, 12000);
}



/* ---------------- 边下边播 ----------------
   内核的 /fs/tasks/{id}/{相对路径} 是协议实时流：读到还没落盘的区间会阻塞等待，
   所以下到 1% 也能开播，不必等下完。Chromium 只解 mp4/m4v/webm 容器，
   mkv/avi/ts 一律走“复制流地址给外部播放器”的降级路径，不装作能播。 */
const VIDEO_EXT = /\.(mp4|m4v|webm|mov|mkv|avi|ts|flv|wmv|m2ts)$/i;
const NATIVE_VIDEO = /\.(mp4|m4v|webm)$/i;

function taskVideos(t) {
  const files = (t.meta && t.meta.files && t.meta.files.length)
    ? t.meta.files
    : [{ name: t.name, size: 0 }];
  return files
    .map((f) => ({ name: String(f.name || ''), size: f.size || 0 }))
    .filter((f) => VIDEO_EXT.test(f.name))
    .sort((a, b) => b.size - a.size);
}

function baseName(p) {
  const s = String(p || '');
  const i = s.lastIndexOf('/');
  return i >= 0 ? s.slice(i + 1) : s;
}

function streamURL(t, name) {
  const rel = String(name || '').split('/').map(encodeURIComponent).join('/');
  return '/fs/tasks/' + encodeURIComponent(t.id) + '/' + rel;
}

let liveHintArmed = false;
const seenTaskIds = new Set();

function scanNewTasks() {
  if (!liveHintArmed) { state.tasks.forEach((t) => seenTaskIds.add(t.id)); return; }
  state.tasks.forEach((t) => {
    if (seenTaskIds.has(t.id)) return;
    seenTaskIds.add(t.id);
    // 解析出文件清单要一两秒，晚一点再问，否则容易拿到空列表
    setTimeout(() => {
      const cur = state.tasks.find((x) => x.id === t.id);
      if (!cur || !taskVideos(cur).length) return;
      toast('已识别到视频，边下边播不用等下载完', '', {
        label: '▶ 立即播放',
        run: () => playTask(t.id),
      });
    }, 1500);
  });
}
// 启动时会灌入一批历史任务，8 秒后才对新任务提示，避免一开机刷一堆
setTimeout(() => { liveHintArmed = true; }, 8000);

function playTask(id) {
  const t = state.tasks.find((x) => x.id === id);
  if (!t) return;
  const vids = taskVideos(t);
  if (!vids.length) { toast('这个任务里没有视频文件', 'err'); return; }
  openPlayer(t, vids, 0);
}

function closePlayer() {
  const el = $('#zx-player');
  if (!el) return;
  const v = el.querySelector('video');
  if (v) { v.pause(); v.removeAttribute('src'); v.load(); }
  el.remove();
}

function openPlayer(t, vids, idx) {
  closePlayer();
  const f = vids[idx];
  const url = streamURL(t, f.name);
  const full = location.origin + url;
  const pct = pctOf(t).toFixed(1);
  const multi = vids.length > 1
    ? '<select class="zxp-sel">' + vids.map((v, i) =>
        '<option value="' + i + '"' + (i === idx ? ' selected' : '') + '>' +
        esc(baseName(v.name)) + '（' + fmtSize(v.size) + '）</option>').join('') + '</select>'
    : '';

  const mask = document.createElement('div');
  mask.id = 'zx-player';
  mask.className = 'zxp-mask';
  mask.innerHTML =
    '<div class="zxp-win">' +
      '<div class="zxp-head">' +
        '<span class="zxp-live"></span>' +
        '<span class="zxp-title" title="' + esc(f.name) + '">' + esc(baseName(f.name)) + '</span>' +
        '<span class="zxp-badge">边下边播 ' + pct + '%</span>' +
        '<span class="zxp-sp"></span>' + multi +
        '<button class="zxp-btn" data-p="copy">复制流地址</button>' +
        '<button class="zxp-btn zxp-close" data-p="close">关闭</button>' +
      '</div>' +
      '<div class="zxp-body"></div>' +
      '<div class="zxp-foot">未落盘的区间会阻塞等待，不用等下载完；拖进度条会顺带把对应分片提到最高优先级。</div>' +
    '</div>';
  document.body.appendChild(mask);
  const body = mask.querySelector('.zxp-body');

  function nativePlay() {
    body.innerHTML = '<video controls autoplay playsinline preload="auto" src="' + url + '"></video>';
    const v = body.querySelector('video');
    let settled = false;
    const kick = setTimeout(() => { if (!settled && v.readyState < 2) fallback(); }, 6000);
    v.onplaying = () => { settled = true; clearTimeout(kick); };
    v.onerror = () => { if (!settled) fallback(); };
  }

  function fallback() {
    body.innerHTML =
      '<div class="zxp-fb">' +
        '<div class="zxp-fb-t">这个容器浏览器内核不解码（MKV / AVI / TS 常见）</div>' +
        '<div class="zxp-fb-d">文件本身是流式的。把下面地址粘到 VLC、PotPlayer 或 MPV 的“打开网络串流”，一样边下边播。</div>' +
        '<input class="zxp-url" readonly value="' + esc(full) + '">' +
        '<div class="zxp-fb-ops">' +
          '<button class="zxp-btn" data-p="copy2">复制地址</button>' +
          '<button class="zxp-btn" data-p="force">仍然内置播放</button>' +
        '</div>' +
      '</div>';
  }

  if (NATIVE_VIDEO.test(f.name)) nativePlay(); else fallback();

  mask.onclick = (e) => {
    const b = e.target.closest('[data-p]');
    if (b) {
      const p = b.dataset.p;
      if (p === 'close') closePlayer();
      else if (p === 'copy' || p === 'copy2') {
        navigator.clipboard.writeText(full);
        toast('流地址已复制', 'ok');
      } else if (p === 'force') {
        nativePlay();
        toast('正在尝试，黑屏即代表该编码内核确实不支持');
      }
      return;
    }
    if (e.target === mask) closePlayer();
  };

  const sel = mask.querySelector('.zxp-sel');
  if (sel) sel.onchange = () => openPlayer(t, vids, Number(sel.value));

  const tm = setInterval(() => {
    if (!document.body.contains(mask)) { clearInterval(tm); return; }
    const cur = state.tasks.find((x) => x.id === t.id);
    const badge = mask.querySelector('.zxp-badge');
    if (cur && badge) badge.textContent = '边下边播 ' + pctOf(cur).toFixed(1) + '%';
  }, 5000);
}

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') closePlayer();
});

// 放在文件最后：上面模块里的 const 必须先完成初始化，boot 才能触发首屏渲染

/* ---------------- 官方消息（后台推送在这里落地，不弹系统通知） ---------------- */
(function inboxBoot() {
  const box = $('#inbox');
  const list = $('#ib-list');
  const btn = $('#btn-inbox');
  const dot = $('#inbox-dot');
  if (!box || !list || !btn) return;
  const KEY = 'zaixia.inbox.read';
  let items = [];

  const readIds = () => {
    try { const a = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(a) ? a : []; } catch { return []; }
  };
  const markRead = () => {
    try { localStorage.setItem(KEY, JSON.stringify(items.map((x) => x.id).slice(-200))); } catch { /* ignore */ }
  };
  const when = (ts) => {
    const d = new Date((Number(ts) || 0) * 1000);
    if (!d.getTime()) return '';
    const p = (n) => String(n).padStart(2, '0');
    return p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
  };

  function paint() {
    const rd = readIds();
    const unread = items.filter((x) => rd.indexOf(x.id) < 0).length;
    btn.hidden = items.length === 0;
    if (dot) dot.hidden = unread === 0;
    if (!items.length) {
      list.innerHTML = '<div class="ib-empty">暂时没有官方消息。有版本公告会出现在这里。</div>';
      return;
    }
    list.innerHTML = items.slice().reverse().map((x) => {
      const un = rd.indexOf(x.id) < 0;
      const link = x.url ? '<a class="ib-link" href="' + esc(x.url) + '" target="_blank" rel="noopener">查看详情</a>' : '';
      return '<div class="ib-item' + (un ? ' unread' : '') + '">' +
        '<div class="ib-t"><span>' + esc(x.title || '官方消息') + '</span><span class="ib-time">' + when(x.ts) + '</span></div>' +
        '<div class="ib-b">' + esc(x.body || '') + '</div>' + link + '</div>';
    }).join('');
  }

  function openBox() { box.classList.add('show'); paint(); markRead(); if (dot) dot.hidden = true; }
  function closeBox() { box.classList.remove('show'); }

  btn.onclick = openBox;
  const closeBtn = $('#ib-close');
  if (closeBtn) closeBtn.onclick = closeBox;
  box.onclick = (e) => { if (e.target === box) closeBox(); };

  function load() {
    fetch('/api/app/notice', { cache: 'no-store' })
      .then((r) => (r.ok ? r.json() : []))
      .then((data) => { items = (Array.isArray(data) ? data : []).filter((x) => x && x.id); paint(); })
      .catch(() => { /* 离线忽略 */ });
  }
  load();
  // 内核心跳会顺带拉官方消息，界面每 10 分钟对一次，免得新公告要重启才见
  setInterval(load, 10 * 60 * 1000);
})();

/* ---------------- 检索资源库（后台 ?p=nav 维护，客户端只读） ----------------
 * 数据源：https://www.zaixia.org/api/nav.php
 * 定位：不是把 btmayi 整站照搬，而是后台巡检过"活着"的站点目录；
 * 点开交给系统浏览器（壳里 NewWindowRequested 已经接到默认浏览器）。
 */
(function libBoot() {
  const grid = $('#lib-grid');
  const catsEl = $('#lib-cats');
  const libBody = $('#lib-body');
  const tabs = $('#finder-tabs');
  if (!grid || !catsEl || !libBody || !tabs) return;

  const API = 'https://www.zaixia.org/api/nav.php';
  const TAG_CN = { magnet: '磁力', pan: '网盘', video: '影视', read: '阅读', tool: '工具', music: '音乐', other: '综合' };
  const st = { all: [], cat: '全部', q: '', qraw: '', loaded: false, busy: false, tab: 'search' };

  const hostOf = (u) => { try { return new URL(u).hostname.replace(/^www\./, ''); } catch { return ''; } };
  // hidden 属性是 UA 样式，内联 display='' 压不住它，所以统一先摘掉 hidden 再按需 display
  const show = (el, on) => { if (!el) return; el.hidden = false; el.style.display = on ? '' : 'none'; };

  st.rows = () => st.all.filter((x) => (st.cat === '全部' || x.cat === st.cat)
    && (!st.q || ((x.name || '') + ' ' + (x.des || '') + ' ' + x.host + ' ' + (x.cat || '')).toLowerCase().includes(st.q)));

  function note() {
    const el = $('#finder-note');
    if (!el) return;
    el.textContent = st.loaded ? (st.rows().length + ' 个站点 · 后台每日巡检，死链已剔除') : '正在拉取资源库…';
  }

  function noteSearch() {
    const el = $('#finder-note');
    if (el) { el.textContent = '输入关键词，回车即可'; el.className = ''; }
  }

  function drawCats() {
    const cnt = {};
    st.all.forEach((x) => { cnt[x.cat] = (cnt[x.cat] || 0) + 1; });
    const list = ['全部'].concat(Object.keys(cnt).sort((a, b) => cnt[b] - cnt[a]));
    catsEl.innerHTML = list.map((c) => '<button class="lib-chip' + (c === st.cat ? ' on' : '') + '" data-lcat="' + esc(c) + '">'
      + esc(c) + '<em>' + (c === '全部' ? st.all.length : cnt[c]) + '</em></button>').join('');
  }

  function drawGrid() {
    const rows = st.rows();
    if (!rows.length) {
      grid.innerHTML = '<div class="finder-idle"><div class="finder-idle-t">' + (st.loaded ? '没有匹配的站点' : '加载中…') + '</div>'
        + '<div class="finder-idle-d">换个词，或者点上面的分类看看。</div></div>';
      return;
    }
    grid.innerHTML = rows.map((x) => {
      const ico = x.icon
        ? '<img class="lib-ico" src="' + esc(x.icon) + '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">'
        : '';
      // 有站内搜模板又填了词 → 直接开这个站的结果页，少一步在站里再敲一遍
      const href = (x.qurl && st.qraw)
        ? String(x.qurl).split('{q}').join(encodeURIComponent(st.qraw))
        : x.url;
      return '<div class="lib-card">'
        // 同样走站内窗口：资源库点开就是在下自己的窗口，磁力点了直接进下载
        + '<a class="lib-open" href="' + esc(href) + '"'
        + ' data-lib-open="1" data-name="' + esc(x.name) + '" data-q="' + esc(st.qraw || '') + '">'
        + '<div class="lib-row1">' + ico + '<span class="lib-name">' + esc(x.name) + '</span>'
        + '<span class="lib-tag">' + esc(TAG_CN[x.tag] || x.tag || '') + '</span></div>'
        + '<div class="lib-des">' + esc(x.des || '') + '</div>'
        + '<div class="lib-host">' + esc(x.cat || '') + ' · ' + esc(x.host) + '</div>'
        + '</a>'
        + '<button class="lib-copy" data-url="' + esc(x.url) + '" title="复制链接">复制</button>'
        + '</div>';
    }).join('');
  }

  /** 复制：剪贴板 API 在 WebView2 里可用，但它需要焦点，失败就走 textarea 兜底 */
  function copyText(t) {
    const ta = document.createElement('textarea');
    ta.value = t;
    ta.style.cssText = 'position:fixed;left:-9999px;top:0';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch { ok = false; }
    ta.remove();
    return ok;
  }

  async function load() {
    if (st.loaded || st.busy) return;
    st.busy = true;
    grid.innerHTML = '<div class="finder-idle"><div class="finder-idle-t">正在拉取资源库…</div>'
      + '<div class="finder-idle-d">只拉目录，不拉内容，几百 KB。</div></div>';
    try {
      const r = await fetch(API + '?limit=500');
      if (!r.ok) throw new Error('服务返回 ' + r.status);
      const j = await r.json();
      st.all = (Array.isArray(j.list) ? j.list : []).map((x) => ({ ...x, host: hostOf(x.url) }));
      st.loaded = true;
      const n = $('#lib-n');
      if (n) { n.hidden = false; n.textContent = String(st.all.length); }
      drawCats();
      drawGrid();
      note();
    } catch (e) {
      grid.innerHTML = '<div class="finder-idle"><div class="finder-idle-t">资源库拉取失败</div>'
        + '<div class="finder-idle-d">' + esc(e && e.message ? e.message : '网络异常') + '，关掉面板重开一次再试。</div></div>';
    } finally {
      st.busy = false;
    }
  }

  function setTab(t) {
    st.tab = t;
    $$('#finder-tabs button').forEach((b) => b.classList.toggle('on', b.dataset.ftab === t));
    const isLib = t === 'lib';
    show($('#finder-body'), !isLib);
    show(libBody, isLib);
    show($('#finder-go'), !isLib);
    show($('#finder-mapped'), !isLib);
    // 热词是检索用的，摆在资源库目录页上一按就跳回搜索，看着像点错
    const hot = $('#finder-hot');
    if (hot && hot.dataset.done === '1') hot.hidden = isLib;
    const q = $('#finder-q');
    if (q) q.placeholder = isLib ? '筛资源库：站名 / 用途 / 域名' : '片名、剧名、软件、游戏——中文自动映射成外文原名再检索';
    const tip = $('.finder-tip');
    if (tip) {
      tip.textContent = isLib
        ? '目录由后台巡检维护，点开用系统浏览器访问；站点内容与本站无关。'
        : '检索经本站代理出口，源站为公共索引库；资源合法性由上传者负责，请勿用于商业传播。';
    }
    if (isLib) { load(); note(); } else { noteSearch(); }
  }

  tabs.addEventListener('click', (e) => {
    const b = e.target.closest('[data-ftab]');
    if (b) setTab(b.dataset.ftab);
  });

  catsEl.addEventListener('click', (e) => {
    const b = e.target.closest('[data-lcat]');
    if (!b) return;
    st.cat = b.dataset.lcat;
    drawCats();
    drawGrid();
    note();
  });

  grid.addEventListener('click', (e) => {
    const b = e.target.closest('.lib-copy');
    if (!b) return;
    e.preventDefault();
    e.stopPropagation();
    const url = b.dataset.url || '';
    const done = copyText(url);
    b.textContent = done ? '已复制' : '复制失败';
    setTimeout(() => { b.textContent = '复制'; }, 1200);
  });

  const qEl = $('#finder-q');
  if (qEl) {
    // 资源库是本地过滤，回车不该再打一次网络检索：捕获阶段把原绑定挡掉
    qEl.addEventListener('keydown', (e) => {
      if (st.tab === 'lib' && e.key === 'Enter') { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);
    qEl.addEventListener('input', () => {
      if (st.tab !== 'lib') return;
      // q 用来本地过滤（小写），qraw 保留原样带进站内窗口搜索框
      st.qraw = (qEl.value || '').trim();
      st.q = st.qraw.toLowerCase();
      drawGrid();
      note();
    });
  }

  const entry = $('#btn-finder');
  if (entry) entry.addEventListener('click', () => { if (st.tab === 'lib') load(); });

  // 直达入口：?lib=1 或 #lib 打开就是资源库，省两次点击（分享链接、快捷方式都用得上）
  if (/[?&]lib=1/.test(location.search) || location.hash === '#lib') {
    setTimeout(() => { openFinder(); setTab('lib'); }, 300);
  }
})();

boot();
