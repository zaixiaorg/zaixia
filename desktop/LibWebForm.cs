// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​‌​‌​‌‌‌​‌‌​​‌​‌​‌‌​​​‌​​‌​​​‌‌​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Drawing;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace Zaixia
{
    /// <summary>
    /// PC 端资源库站内浏览窗口。
    ///
    /// 为什么要有：PC 端的站外直达条原来是 &lt;a target="_blank"&gt;，点一下弹系统浏览器，
    /// 用户在浏览器里点磁力，浏览器又问"交给哪个应用"，绕一圈还得自己粘贴。
    /// 这个窗口把第三方站装进 WebView2 自己的容器里：磁力链接点了直接进内核建任务，
    /// 连"复制-切窗口-粘贴"这三步都省了。移动端 LibWebActivity 是同一套思路。
    ///
    /// 作者：Holin
    /// </summary>
    public sealed class LibWebForm : Form
    {
        private readonly WebView2 _web = new();
        private readonly Label _lblTitle = new();
        private readonly Label _lblSub = new();
        private readonly Label _lblCount = new();
        private readonly Button _btnGrab = new();
        private readonly Button _btnReload = new();
        private readonly Button _btnOuter = new();
        private readonly string _home;
        private readonly string _name;
        private readonly bool _needFill;
        private int _grabbed;

        private static readonly Color ColBg = Color.FromArgb(0xF6, 0xF8, 0xFB);
        private static readonly Color ColSurface = Color.White;
        private static readonly Color ColInk = Color.FromArgb(0x12, 0x1A, 0x2B);
        private static readonly Color ColInk2 = Color.FromArgb(0x5B, 0x64, 0x72);
        private static readonly Color ColBlue = Color.FromArgb(0x25, 0x63, 0xEB);

        public LibWebForm(string url, string name, string query)
        {
            _home = url ?? "";
            _name = string.IsNullOrWhiteSpace(name) ? "资源库" : name;
            // 前端有 {q} 模板时会直接把结果页 URL 传进来（URL 里已含编码后的词），
            // 那种情况不能再自动填搜索框，否则等于二次提交。
            _needFill = !string.IsNullOrWhiteSpace(query)
                && !_home.Contains(Uri.EscapeDataString(query ?? ""));

            Text = _name + " · 在下";
            StartPosition = FormStartPosition.CenterScreen;
            Size = new Size(1180, 820);
            MinimumSize = new Size(760, 560);
            BackColor = ColBg;
            try
            {
                string ico = System.IO.Path.Combine(AppContext.BaseDirectory, "zaixia.ico");
                if (System.IO.File.Exists(ico)) Icon = new Icon(ico, 32, 32);
            }
            catch { }

            // 顶栏：站名 + 副标题 + 刷新 / 浏览器
            // 右侧按钮原来用 SetBounds+Anchor 定位，实测在 1180 宽的窗口里跑到可视区外，
            // 三个按钮全不见（截图验证过）。改成 FlowLayoutPanel 靠右停靠，宽窄都不会跑。
            var top = new Panel { Dock = DockStyle.Top, Height = 56, BackColor = ColSurface };
            _lblTitle.Text = _name;
            _lblTitle.Font = new Font("Microsoft YaHei UI", 11.5f, FontStyle.Bold);
            _lblTitle.ForeColor = ColInk;
            _lblTitle.AutoSize = false;
            _lblTitle.SetBounds(18, 8, 620, 24);
            _lblSub.Text = "页面里的磁力链接点了直接进下载";
            _lblSub.Font = new Font("Microsoft YaHei UI", 8.5f);
            _lblSub.ForeColor = ColInk2;
            _lblSub.AutoSize = false;
            _lblSub.SetBounds(18, 31, 760, 18);

            var topRight = new FlowLayoutPanel
            {
                Dock = DockStyle.Right,
                Width = 210,
                FlowDirection = FlowDirection.RightToLeft,
                WrapContents = false,
                BackColor = ColSurface,
                Padding = new Padding(0, 10, 14, 0),
            };

            _btnOuter.Text = "浏览器";
            _btnOuter.FlatStyle = FlatStyle.Flat;
            _btnOuter.FlatAppearance.BorderSize = 0;
            _btnOuter.ForeColor = ColBlue;
            _btnOuter.BackColor = ColSurface;
            _btnOuter.Font = new Font("Microsoft YaHei UI", 9f);
            _btnOuter.AutoSize = true;
            _btnOuter.Padding = new Padding(8, 6, 8, 6);
            _btnOuter.Cursor = Cursors.Hand;
            _btnOuter.Click += (_, _) => OpenOuter();

            _btnReload.Text = "刷新";
            _btnReload.FlatStyle = FlatStyle.Flat;
            _btnReload.FlatAppearance.BorderSize = 0;
            _btnReload.ForeColor = ColInk2;
            _btnReload.BackColor = ColSurface;
            _btnReload.Font = new Font("Microsoft YaHei UI", 9f);
            _btnReload.AutoSize = true;
            _btnReload.Padding = new Padding(8, 6, 8, 6);
            _btnReload.Cursor = Cursors.Hand;
            _btnReload.Click += (_, _) => { try { _web.CoreWebView2?.Reload(); } catch { } };

            // RightToLeft 流式：先加的排最右，所以「浏览器」最外侧
            topRight.Controls.Add(_btnOuter);
            topRight.Controls.Add(_btnReload);

            top.Controls.AddRange(new Control[] { _lblTitle, _lblSub, topRight });

            // 底栏：本页磁力条数 + 一键入队
            var bottom = new Panel { Dock = DockStyle.Bottom, Height = 54, BackColor = ColSurface };
            _lblCount.Text = "正在读取本页磁力…";
            _lblCount.Font = new Font("Microsoft YaHei UI", 9f);
            _lblCount.ForeColor = ColInk2;
            _lblCount.AutoSize = false;
            _lblCount.SetBounds(18, 17, 700, 22);

            var botRight = new FlowLayoutPanel
            {
                Dock = DockStyle.Right,
                Width = 170,
                FlowDirection = FlowDirection.RightToLeft,
                WrapContents = false,
                BackColor = ColSurface,
                Padding = new Padding(0, 9, 14, 0),
            };

            _btnGrab.Text = "本页磁力入队";
            _btnGrab.FlatStyle = FlatStyle.Flat;
            _btnGrab.FlatAppearance.BorderSize = 0;
            _btnGrab.BackColor = ColBlue;
            _btnGrab.ForeColor = Color.White;
            _btnGrab.Font = new Font("Microsoft YaHei UI", 9.2f, FontStyle.Bold);
            _btnGrab.AutoSize = true;
            _btnGrab.Padding = new Padding(12, 7, 12, 7);
            _btnGrab.Cursor = Cursors.Hand;
            _btnGrab.Click += async (_, _) => await GrabPageAsync();
            botRight.Controls.Add(_btnGrab);

            bottom.Controls.AddRange(new Control[] { _lblCount, botRight });

            _web.Dock = DockStyle.Fill;
            Controls.Add(_web);
            Controls.Add(bottom);
            Controls.Add(top);

            Load += async (_, _) => await InitAsync(query);
        }

        private async Task InitAsync(string query)
        {
            try
            {
                // 调试用：设了 LIBWEB_CDP_PORT 才给这个窗口开 DevTools 端口。
                // 站内窗口是独立 WebView2 环境，主窗口的调试端口连不进来看，
                // 联调「磁力点了没反应」这类问题时必须能看一眼页面才判得清。
                var envOpts = new CoreWebView2EnvironmentOptions();
                string dbgPort = Environment.GetEnvironmentVariable("LIBWEB_CDP_PORT") ?? "";
                if (int.TryParse(dbgPort, out int _) && dbgPort.Length > 0)
                    envOpts.AdditionalBrowserArguments = "--remote-debugging-port=" + dbgPort;
                var userData = System.IO.Path.Combine(
                    Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                    "Zaixia", "webview-lib");
                var env = await CoreWebView2Environment.CreateAsync(null, userData, envOpts);
                await _web.EnsureCoreWebView2Async(env);
                var core = _web.CoreWebView2;

                core.Settings.AreDefaultContextMenusEnabled = false;
                core.Settings.IsStatusBarEnabled = false;

                // 点磁力链接：拦下来，直接建任务（页面自己别跳走）
                core.NavigationStarting += (_, e) =>
                {
                    if (IsDownloadScheme(e.Uri)) { e.Cancel = true; Diag("nav magnet -> " + e.Uri[..Math.Min(60, e.Uri.Length)]); AddTask(e.Uri); }
                    else Diag("nav -> " + e.Uri[..Math.Min(120, e.Uri.Length)]);
                };
                // 站方的广告爱开新窗口，而且多是 about:blank 起手：原来把弹窗导航到本窗口，
                // 结果整页被换成空白页，磁力列表直接没了（实测：海盗湾点开 3 秒后变 about:blank）。
                // 现在一律不开新窗、也不接管弹窗地址，只留当前结果页。
                core.NewWindowRequested += (_, e) =>
                {
                    e.Handled = true;
                    if (IsDownloadScheme(e.Uri)) { Diag("popup magnet -> task"); AddTask(e.Uri); return; }
                    Diag("popup ignored " + (e.Uri ?? "").Substring(0, Math.Min(60, (e.Uri ?? "").Length)));
                };
                core.DownloadStarting += (_, e) =>
                {
                    e.Cancel = true;
                    _lblSub.Text = "这个站直接给了文件，用右上角「浏览器」下载更稳";
                };
                core.WebMessageReceived += (_, e) =>
                {
                    try
                    {
                        using var doc = JsonDocument.Parse(e.WebMessageAsJson);
                        var root = doc.RootElement;
                        if (root.ValueKind == JsonValueKind.String)
                        {
                            using var inner = JsonDocument.Parse(root.GetString() ?? "{}");
                            HandleJs(inner.RootElement);
                        }
                        else HandleJs(root);
                    }
                    catch { }
                };
                core.NavigationCompleted += async (_, _) =>
                {
                    Inject();
                    // 已经直达结果页（URL 里带着词）就别再往搜索框塞一遍：再提交一次会把结果刷掉，
                    // 磁力计数恰好落在刷新中的空页面上，就显示成「没扫到磁力」。这是实测踩到的坑。
                    if (_needFill) await AutofillAsync(query);
                    // 结果页多是异步渲染，1 秒时常常还没出表格，所以补两次
                    await Task.Delay(800);
                    await RefreshCountAsync();
                    await Task.Delay(2500);
                    await RefreshCountAsync();
                    await Task.Delay(2500);
                    await RefreshCountAsync();
                };

                // 页面里的磁力常是 JS 拼出来的 <a>，DOM 层面再兜一层，防止点空
                await core.AddScriptToExecuteOnDocumentCreatedAsync(HookJs());

                core.Navigate(_home);
            }
            catch (Exception ex)
            {
                MessageBox.Show("站内窗口打不开：" + ex.Message, "在下",
                    MessageBoxButtons.OK, MessageBoxIcon.Warning);
                Close();
            }
        }

        private static bool IsDownloadScheme(string? u)
        {
            if (string.IsNullOrEmpty(u)) return false;
            return u.StartsWith("magnet:", StringComparison.OrdinalIgnoreCase)
                || u.StartsWith("ed2k:", StringComparison.OrdinalIgnoreCase)
                || u.StartsWith("thunder:", StringComparison.OrdinalIgnoreCase);
        }

        private void HandleJs(JsonElement root)
        {
            if (!root.TryGetProperty("type", out var t)) return;
            if (t.GetString() != "zx-magnet") return;
            if (root.TryGetProperty("url", out var u)) AddTask(u.GetString() ?? "");
        }

        /// <summary>建任务：走内核本地接口，和界面上点「下载」是同一条路</summary>
        private async void AddTask(string url)
        {
            if (!IsDownloadScheme(url)) return;
            try
            {
                using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(15) };
                var body = "{\"req\":{\"url\":" + JsonSerializer.Serialize(url) + "},\"opts\":{}}";
                using var content = new StringContent(body, Encoding.UTF8, "application/json");
                var r = await http.PostAsync(Backend.BaseUrl + "/api/v1/tasks", content);
                if (r.IsSuccessStatusCode)
                {
                    _grabbed++;
                    _lblSub.Text = "已收 " + _grabbed + " 个链接进下载 · 继续点也行";
                    Diag("task ok #" + _grabbed);
                }
                else
                {
                    _lblSub.Text = "加入失败：内核返回 " + (int)r.StatusCode;
                    Diag("task fail " + (int)r.StatusCode);
                }
            }
            catch (Exception ex)
            {
                _lblSub.Text = "加入失败：" + ex.Message;
            }
        }

        private string CollectJs(string mode)
        {
            // 只认搜索结果区：全页扫会把侧栏推荐也抓进来，搜《流浪地球》入队《游侠索罗》
            string scope = "#searchResult a[href^=\"magnet:\"],table#searchResult a[href^=\"magnet:\"],"
                + "table#archiveResult a[href^=\"magnet:\"],#torrents a[href^=\"magnet:\"],"
                + ".search-result a[href^=\"magnet:\"],.result-list a[href^=\"magnet:\"],"
                + ".detName a[href^=\"magnet:\"],table tbody tr a[href^=\"magnet:\"]";
            if (mode == "count")
            {
                return "(function(){var n=document.querySelectorAll('" + scope + "').length;"
                    + "if(!n)n=document.querySelectorAll('a[href^=\"magnet:\"]').length;return n;})();";
            }
            return "(function(){function c(s){var o=[],x={},a=document.querySelectorAll(s);"
                + "for(var i=0;i<a.length;i++){var h=a[i].getAttribute('href')||'';"
                + "if(!/^(magnet|ed2k|thunder):/i.test(h))continue;var k=h.slice(0,120);"
                + "if(x[k])continue;x[k]=1;o.push(h.replace(/^\\s+|\\s+$/g,''));}return o;}"
                + "var o=c('" + scope + "');if(!o.length)o=c('a[href^=\"magnet:\"]');"
                + "return JSON.stringify(o.slice(0,60));})();";
        }

        private async Task RefreshCountAsync()
        {
            try
            {
                // about:blank 是弹窗跳转留下的空页，数它没意义，也别把底部提示刷成 0
                string cur = "";
                try { cur = _web.CoreWebView2.Source ?? ""; } catch { }
                if (cur.StartsWith("about:", StringComparison.OrdinalIgnoreCase)) return;
                var raw = await _web.CoreWebView2.ExecuteScriptAsync(CollectJs("count"));
                if (int.TryParse(raw?.Trim('"'), out int n))
                {
                    _lblCount.Text = n > 0 ? "本页 " + n + " 个磁力" : "本页暂时没扫到磁力";
                    Diag("count=" + n);
                }
            }
            catch (Exception ex) { Diag("count fail " + ex.Message); }
        }

        /// <summary>一键入队：第三方站的磁力按钮常被广告压住，扫出来按页面顺序取前 5 个</summary>
        private async Task GrabPageAsync()
        {
            try
            {
                var raw = await _web.CoreWebView2.ExecuteScriptAsync(CollectJs("list"));
                var list = JsonSerializer.Deserialize<System.Collections.Generic.List<string>>(
                    JsonSerializer.Deserialize<string>(raw) ?? "[]");
                if (list == null || list.Count == 0)
                {
                    // 不弹窗：弹窗会挡住页面，还打断用户正在点的东西，底部一行提示就够
                    _lblSub.Text = "这页没扫到磁力，回上一页或换个关键词";
                    return;
                }
                int take = Math.Min(5, list.Count);
                for (int i = 0; i < take; i++) AddTask(list[i]);
                _lblCount.Text = "本页 " + list.Count + " 个磁力 · 已入队前 " + take + " 个";
                Diag("grab total=" + list.Count + " take=" + take);
            }
            catch (Exception ex)
            {
                _lblSub.Text = "扫描失败：" + ex.Message;
            }
        }

        /// <summary>没有 {q} 模板的站：把词塞进第一个像搜索框的 input 再触发它自己的搜索</summary>
        private async Task AutofillAsync(string q)
        {
            try
            {
                var js = "(function(){var q=" + JsonSerializer.Serialize(q) + ";"
                    + "var ins=[].slice.call(document.querySelectorAll('input')),hit=null;"
                    + "for(var i=0;i<ins.length;i++){var e=ins[i],t=(e.type||'text').toLowerCase();"
                    + "if(t!=='text'&&t!=='search')continue;"
                    + "var s=((e.name||'')+(e.id||'')+(e.placeholder||'')+(e.className||'')).toLowerCase();"
                    + "if(/q|search|wd|kw|key|word|关键字|搜索/.test(s)){hit=e;break;}}"
                    + "if(!hit)return 0;hit.focus();hit.value=q;"
                    + "hit.dispatchEvent(new Event('input',{bubbles:true}));"
                    + "var f=hit.form;if(f){if(f.method&&f.method.toLowerCase()==='get'){f.submit();return 1;}"
                    + "var b=f.querySelector('button[type=submit],input[type=submit],button');"
                    + "if(b){b.click();return 1;}}return 0;})();";
                var r = await _web.CoreWebView2.ExecuteScriptAsync(js);
                // 只在真的没进结果页时才自动填（有模板的站已经直达结果页了）
                if (r == "1" && !_home.Contains("{q}"))
                    _lblSub.Text = "已把关键词填进站内搜索框";
            }
            catch { }
        }

        private void Inject()
        {
            try { _web.CoreWebView2.ExecuteScriptAsync(HookJs()); } catch { }
        }

        /// <summary>
        /// 站内窗口的诊断日志。第三方站页面行为飘忽（结果区改结构、异步渲染、被劫持），
        /// 出问题时用户只会说「打不开 / 没反应」，留一条时间线比反复猜省事。
        /// 只写本地文件，不上传。
        /// </summary>
        internal static void Diag(string msg)
        {
            try
            {
                System.IO.File.AppendAllText(
                    System.IO.Path.Combine(AppContext.BaseDirectory, "libweb.log"),
                    DateTime.Now.ToString("MM-dd HH:mm:ss.fff") + " " + msg + "\r\n");
            }
            catch { }
        }

        /// <summary>页面内再挂一层点击拦截：JS 拼出来的磁力也能抓住</summary>
        private static string HookJs()
        {
            return "(function(){if(window.__zxHook)return;window.__zxHook=1;"
                + "function pick(el){var n=el;for(var i=0;i<5&&n;i++){"
                + "var h=(n.getAttribute&&(n.getAttribute('href')||n.getAttribute('data-clipboard-text')"
                + "||n.getAttribute('data-magnet')||n.getAttribute('data-url')))||'';"
                + "if(/^(magnet|ed2k|thunder):/i.test(h))return h;n=n.parentNode;}return '';}"
                + "document.addEventListener('click',function(e){var h=pick(e.target);"
                + "if(h){e.preventDefault();e.stopPropagation();"
                + "try{window.chrome.webview.postMessage({type:'zx-magnet',url:h});}catch(x){}}},true);"
                + "})();";
        }

        private void OpenOuter()
        {
            try
            {
                var u = _web.CoreWebView2?.Source ?? _home;
                System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(u) { UseShellExecute = true });
            }
            catch { }
        }
    }
}
