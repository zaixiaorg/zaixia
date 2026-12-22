// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​‌​​‌‌​‌‌​‌​​​​‌‌​​‌​‌​‌‌​‌‌​​​‌‌​‌‌​​​‌​​​‌‌​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.Net.Http;
using System.Runtime.InteropServices;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace Zaixia
{
    /// <summary>
    /// 在下主窗口：无边框自绘标题栏 + WebView2 渲染自有控制台界面。
    /// 作者：Holin
    /// </summary>
    public sealed class ShellForm : Form
    {
        private const int TitleHeight = 40;
        private const int ResizeBorder = 6;

        private Color ColBg = Color.FromArgb(243, 245, 248);
        private Color ColTitle = Color.FromArgb(255, 255, 255);
        private Color ColText = Color.FromArgb(22, 32, 44);
        private Color ColMuted = Color.FromArgb(132, 148, 166);
        private Color ColAmber = Color.FromArgb(37, 99, 235);
        private Color ColLine = Color.FromArgb(220, 227, 236);

        /// <summary>标题栏跟随界面主题，避免浅色界面顶着一条深色横梁。</summary>
        private void ApplyThemeColors(string name)
        {
            _themeName = name;
            switch (name)
            {
                case "harbor":
                    ColBg = Color.FromArgb(10, 27, 51); ColTitle = Color.FromArgb(10, 27, 51);
                    ColText = Color.FromArgb(237, 244, 255); ColMuted = Color.FromArgb(108, 137, 172);
                    ColLine = Color.FromArgb(30, 64, 112); ColAmber = Color.FromArgb(255, 194, 14);
                    break;
                case "graphite":
                    ColBg = Color.FromArgb(22, 24, 28); ColTitle = Color.FromArgb(26, 29, 33);
                    ColText = Color.FromArgb(236, 238, 241); ColMuted = Color.FromArgb(124, 133, 143);
                    ColLine = Color.FromArgb(46, 52, 60); ColAmber = Color.FromArgb(255, 107, 53);
                    break;
                case "void":
                    ColBg = Color.FromArgb(10, 14, 19); ColTitle = Color.FromArgb(12, 17, 23);
                    ColText = Color.FromArgb(231, 238, 247); ColMuted = Color.FromArgb(107, 124, 144);
                    ColLine = Color.FromArgb(30, 40, 51); ColAmber = Color.FromArgb(245, 165, 36);
                    break;
                default:
                    ColBg = Color.FromArgb(243, 245, 248); ColTitle = Color.FromArgb(255, 255, 255);
                    ColText = Color.FromArgb(22, 32, 44); ColMuted = Color.FromArgb(132, 148, 166);
                    ColLine = Color.FromArgb(220, 227, 236); ColAmber = Color.FromArgb(37, 99, 235);
                    break;
            }
            BackColor = ColBg;
            _titleBar.BackColor = ColTitle;
            try { _web.DefaultBackgroundColor = ColBg; } catch { /* WebView2 初始化阶段忽略 */ }
            _titleBar.Invalidate();
            Invalidate();
        }

        private void OnWebMessage(object? sender, CoreWebView2WebMessageReceivedEventArgs e)
        {
            Log("webmsg raw: " + e.WebMessageAsJson);
            try
            {
                using var doc = System.Text.Json.JsonDocument.Parse(e.WebMessageAsJson);
                var root = doc.RootElement;
                if (root.ValueKind == System.Text.Json.JsonValueKind.String)
                {
                    using var inner = System.Text.Json.JsonDocument.Parse(root.GetString() ?? "{}");
                    DispatchMessage(inner.RootElement);
                }
                else
                {
                    DispatchMessage(root);
                }
            }
            catch (Exception ex)
            {
                Log("webmsg exception: " + ex.Message);
            }
        }

        private void DispatchMessage(System.Text.Json.JsonElement root)
        {
            if (!root.TryGetProperty("type", out var type)) return;
            switch (type.GetString())
            {
                case "theme":
                    ApplyThemeColors(root.TryGetProperty("name", out var n) ? (n.GetString() ?? "light") : "light");
                    break;
                // 设置页「检查更新」按钮
                case "check-update":
                    Updater.CheckManually(this);
                    break;
                // 站外直达条：在 App 自己的窗口里开第三方站，磁力点了直接进下载
                case "lib-open":
                    OpenLib(root);
                    break;
            }
        }

        /// <summary>站外直达条 → 站内窗口。url/name/query 由前端给，缺一个就退回系统浏览器。</summary>
        private void OpenLib(System.Text.Json.JsonElement root)
        {
            string url = root.TryGetProperty("url", out var u) ? (u.GetString() ?? "") : "";
            string name = root.TryGetProperty("name", out var n) ? (n.GetString() ?? "") : "";
            string q = root.TryGetProperty("q", out var qq) ? (qq.GetString() ?? "") : "";
            if (string.IsNullOrWhiteSpace(url)) return;
            if (!url.StartsWith("http", StringComparison.OrdinalIgnoreCase))
            {
                try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(url) { UseShellExecute = true }); }
                catch { }
                return;
            }
            try
            {
                var f = new LibWebForm(url, name, q);
                f.Show(this);
            }
            catch (Exception ex) { Log("open lib failed: " + ex.Message); }
        }

        private readonly WebView2 _web = new();        private readonly Panel _titleBar = new();
        private readonly NotifyIcon _tray;
        private readonly bool _shotMode;
        private Panel? _splash;
        private readonly bool _shotWindow;
        private readonly string? _shotPath;
        private readonly string? _forceTheme;
        private readonly string? _shotCmd;
        private readonly int _shotWait;
        private readonly string? _startUrl;
        private readonly int _startW;
        private readonly int _startH;
        private readonly string? _logPath;
        private int _hoverBtn = -1;   // 0=最小化 1=最大化 2=关闭，-1=不在按钮上
        private bool _exiting;
        private string _themeName = "light";
        private readonly System.Windows.Forms.Timer? _themeTimer;
        private CancellationTokenSource? _notifyCts;
        private FloatForm? _float;

        private void Log(string msg)
        {
            if (_logPath == null) return;
            try { File.AppendAllText(_logPath, DateTime.Now.ToString("HH:mm:ss.fff") + " " + msg + "\r\n"); } catch { }
        }

        [DllImport("user32.dll")] private static extern bool ReleaseCapture();
        [DllImport("user32.dll")] private static extern IntPtr SendMessage(IntPtr hWnd, int msg, IntPtr wParam, IntPtr lParam);
        [DllImport("dwmapi.dll")] private static extern int DwmSetWindowAttribute(IntPtr hwnd, int attr, ref int attrValue, int attrSize);

        public ShellForm(bool shotMode = false, string? shotPath = null, string? forceTheme = null, string? shotCmd = null, bool shotWindow = false, int shotWait = 0,
            string? startUrl = null, int startW = 0, int startH = 0)
        {
            _shotMode = shotMode;
            _shotPath = shotPath;
            _shotWindow = shotWindow;
            _forceTheme = forceTheme;
            _shotCmd = shotCmd;
            _shotWait = shotWait;
            _startUrl = startUrl;
            _startW = startW;
            _startH = startH;
            if (shotMode)
            {
                _logPath = Path.Combine(AppContext.BaseDirectory, "shot.log");
                try { File.WriteAllText(_logPath, ""); } catch { }
            }

            Text = "在下";
            FormBorderStyle = FormBorderStyle.None;
            BackColor = ColBg;
            StartPosition = FormStartPosition.CenterScreen;
            MinimumSize = new Size(980, 620);
            Size = _startW > 0 && _startH > 0
                ? new Size(_startW, _startH)
                : (shotMode ? new Size(1680, 940) : new Size(1280, 820));
            DoubleBuffered = true;
            KeyPreview = true;

            // 任务栏与 Alt+Tab 的图标必须显式给，靠 ApplicationIcon 有时会退回系统默认图标
            try
            {
                string ico = Path.Combine(AppContext.BaseDirectory, "zaixia.ico");
                if (File.Exists(ico)) Icon = new Icon(ico, 32, 32);
            }
            catch { }

            BuildTitleBar();
            BuildWebView();

            _tray = new NotifyIcon
            {
                Icon = TrayIcon(),
                Text = "在下",
                Visible = !shotMode,
            };
            var menu = new ContextMenuStrip();
            menu.Items.Add("打开主界面", null, (_, _) => RestoreWindow());
            menu.Items.Add("显示悬浮窗", null, (_, _) => HideToFloat());
            menu.Items.Add("浏览器扩展目录", null, (_, _) => OpenExtDir());
            menu.Items.Add(new ToolStripSeparator());
            menu.Items.Add("退出", null, (_, _) => RealExit());
            _tray.ContextMenuStrip = menu;
            _tray.DoubleClick += (_, _) => RestoreWindow();

            Shown += OnShownAsync;
            Resize += (_, _) => ApplyRoundedRegion();
            FormClosing += OnFormClosing;

            // 主题同步：前端把选择写进 storage\ui-theme.txt，这里轮询跟随。
            // 比 WebView2 的 IPC 稳，且切主题时标题栏不会落后。
            SyncThemeFromFile();
            _themeTimer = new System.Windows.Forms.Timer { Interval = 1500 };
            _themeTimer.Tick += (_, _) => SyncThemeFromFile();
            _themeTimer.Start();

            StartNotifyWatcher();
        }

        // 订阅内核的 SSE 事件流，任务结束就弹一条系统通知。
        // 走托盘气泡而不是自绘窗口，是为了不抢焦点、不打断正在全屏操作的人。
        private void StartNotifyWatcher()
        {
            if (_shotMode) return;
            _notifyCts = new CancellationTokenSource();
            var token = _notifyCts.Token;
            _ = Task.Run(async () =>
            {
                while (!token.IsCancellationRequested)
                {
                    try
                    {
                        using var client = new HttpClient { Timeout = Timeout.InfiniteTimeSpan };
                        using var req = new HttpRequestMessage(HttpMethod.Get, Backend.BaseUrl + "/events");
                        using var resp = await client.SendAsync(req, HttpCompletionOption.ResponseHeadersRead, token);
                        using var stream = await resp.Content.ReadAsStreamAsync(token);
                        using var reader = new StreamReader(stream);
                        string data = "";
                        string? line;
                        while (!token.IsCancellationRequested && (line = await reader.ReadLineAsync()) != null)
                        {
                            if (line.StartsWith("data:", StringComparison.Ordinal))
                            {
                                data = line.Substring(5).Trim();
                                continue;
                            }
                            if (line.Length == 0 && data.Length > 0)
                            {
                                OnEventJson(data);
                                data = "";
                            }
                        }
                    }
                    catch { }
                    try { await Task.Delay(3000, token); } catch { }
                }
            }, token);
        }

        private void OnEventJson(string json)
        {
            try
            {
                if (!NotifyEnabled()) return;
                using var doc = JsonDocument.Parse(json);
                var root = doc.RootElement;
                if (root.ValueKind != JsonValueKind.Object) return;
                if (!root.TryGetProperty("type", out var typeEl)) return;
                string type = typeEl.ValueKind == JsonValueKind.String ? (typeEl.GetString() ?? "") : "";
                string name = "";
                if (root.TryGetProperty("name", out var n) && n.ValueKind == JsonValueKind.String) name = n.GetString() ?? "";
                if (name.Length == 0) name = "任务";
                if (type == "task.done")
                {
                    _tray.ShowBalloonTip(6000, "下载完成", name, ToolTipIcon.Info);
                }
                else if (type == "task.error")
                {
                    _tray.ShowBalloonTip(6000, "下载失败", name, ToolTipIcon.Error);
                }
            }
            catch { }
        }

        // 设置页把开关写进 storage\notify.txt，没这个文件时按开启处理
        private static bool NotifyEnabled()
        {
            try
            {
                string p = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage", "notify.txt");
                if (!File.Exists(p)) return true;
                return File.ReadAllText(p).Trim() != "0";
            }
            catch { return true; }
        }

        private string ThemeFilePath => Path.Combine(
            Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage", "ui-theme.txt");

        private void SyncThemeFromFile()
        {
            try
            {
                if (!File.Exists(ThemeFilePath)) return;
                string name = File.ReadAllText(ThemeFilePath).Trim().ToLowerInvariant();
                if (name.Length == 0 || name == _themeName) return;
                ApplyThemeColors(name);
                Log("theme -> " + name);
            }
            catch { /* 读写冲突时下个周期再试 */ }
        }

        private void BuildTitleBar()
        {
            _titleBar.Dock = DockStyle.Top;
            _titleBar.Height = TitleHeight;
            _titleBar.BackColor = ColTitle;
            _titleBar.Paint += PaintTitleBar;
            _titleBar.MouseDown += (s, e) =>
            {
                if (e.Button != MouseButtons.Left) return;
                if (HitButton(e.X) >= 0) return; // 落在窗口按钮上，不参与拖动
                ReleaseCapture();
                SendMessage(Handle, 0xA1, (IntPtr)0x2, IntPtr.Zero); // WM_NCLBUTTONDOWN / HTCAPTION
            };
            // 按钮必须真正响应鼠标：原实现只把字符画在画布上，没有命中测试，
            // 点叉号实际走的是标题栏拖动，窗口自然关不掉。
            _titleBar.MouseUp += (s, e) =>
            {
                if (e.Button != MouseButtons.Left) return;
                switch (HitButton(e.X))
                {
                    case 0: WindowState = FormWindowState.Minimized; break;
                    case 1: ToggleMax(); break;
                    case 2: Close(); break;
                }
            };
            _titleBar.MouseMove += (s, e) =>
            {
                int h = HitButton(e.X);
                if (h != _hoverBtn) { _hoverBtn = h; _titleBar.Invalidate(); }
            };
            _titleBar.MouseLeave += (s, e) =>
            {
                if (_hoverBtn != -1) { _hoverBtn = -1; _titleBar.Invalidate(); }
            };
            _titleBar.MouseDoubleClick += (s, e) =>
            {
                if (HitButton(e.X) >= 0) return;
                ToggleMax();
            };
            Controls.Add(_titleBar);
        }

        private void PaintTitleBar(object? sender, PaintEventArgs e)
        {
            var g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;

            // 底部分隔线
            using (var pen = new Pen(ColLine))
                g.DrawLine(pen, 0, _titleBar.Height - 1, _titleBar.Width, _titleBar.Height - 1);

            // logo：蓝色圆角方块 + 白色下箭头 + 托弧 + 橙色落点
            float cx = 26, cy = TitleHeight / 2f;
            var logoRect = new RectangleF(cx - 11, cy - 11, 22, 22);
            using (var bgPath = new GraphicsPath())
            {
                const float r = 6f;
                bgPath.AddArc(logoRect.X, logoRect.Y, r * 2, r * 2, 180, 90);
                bgPath.AddArc(logoRect.Right - r * 2, logoRect.Y, r * 2, r * 2, 270, 90);
                bgPath.AddArc(logoRect.Right - r * 2, logoRect.Bottom - r * 2, r * 2, r * 2, 0, 90);
                bgPath.AddArc(logoRect.X, logoRect.Bottom - r * 2, r * 2, r * 2, 90, 90);
                bgPath.CloseFigure();
                using (var lg = new LinearGradientBrush(logoRect,
                           Color.FromArgb(74, 138, 255), Color.FromArgb(29, 78, 216), 55f))
                    g.FillPath(lg, bgPath);
            }
            using (var white = new SolidBrush(Color.White))
            using (var shaft = new Pen(Color.White, 2.2f))
            {
                shaft.StartCap = shaft.EndCap = LineCap.Round;
                g.DrawLine(shaft, cx, cy - 6.2f, cx, cy - 1.2f);
                g.FillPolygon(white, new[]
                {
                    new PointF(cx - 4.2f, cy - 1.6f), new PointF(cx + 4.2f, cy - 1.6f), new PointF(cx, cy + 3.2f)
                });
            }
            using (var tray = new Pen(Color.FromArgb(205, 255, 255, 255), 1.7f))
            {
                tray.StartCap = tray.EndCap = LineCap.Round;
                g.DrawArc(tray, cx - 5.4f, cy + 2.6f, 10.8f, 10.8f, 25, 130);
            }
            using (var dot = new SolidBrush(Color.FromArgb(255, 143, 45)))
                g.FillRectangle(dot, cx - 1.7f, cy + 6.4f, 3.4f, 3.4f);

            // 标题
            using (var f = new Font("Microsoft YaHei UI", 10f, FontStyle.Bold))
            using (var b = new SolidBrush(ColText))
                g.DrawString("在下", f, b, 47, cy - 10.5f);

            // 窗口按钮
            int bx = _titleBar.Width - 46 * 3;
            DrawWinButton(g, bx, 0);
            DrawWinButton(g, bx + 46, 1);
            DrawWinButton(g, bx + 92, 2);
        }

        /// <summary>返回鼠标 x 所在窗口按钮序号，-1 表示不在按钮上。</summary>
        private int HitButton(int x)
        {
            int bx = _titleBar.Width - 46 * 3;
            if (x < bx || x >= bx + 46 * 3) return -1;
            return (x - bx) / 46;
        }

        private void DrawWinButton(Graphics g, int x, int index)
        {
            bool hover = _hoverBtn == index;
            bool close = index == 2;
            var rect = new Rectangle(x, 0, 46, TitleHeight);
            // 只有关闭键给悬停底色；最小化/最大化保持素色，避免标题栏闪烁
            if (hover && close)
            {
                using var bg = new SolidBrush(Color.FromArgb(196, 43, 28));
                g.FillRectangle(bg, rect);
            }

            var color = (hover && close) ? Color.White : ColMuted;
            using var pen = new Pen(color, 1.2f) { StartCap = LineCap.Round, EndCap = LineCap.Round };
            float cx = x + 23f, cy = TitleHeight / 2f;
            switch (index)
            {
                case 0: // 最小化
                    g.DrawLine(pen, cx - 6, cy, cx + 6, cy);
                    break;
                case 1: // 最大化
                    g.DrawRectangle(pen, cx - 5.5f, cy - 5.5f, 11, 11);
                    break;
                case 2: // 关闭
                    g.DrawLine(pen, cx - 5, cy - 5, cx + 5, cy + 5);
                    g.DrawLine(pen, cx + 5, cy - 5, cx - 5, cy + 5);
                    break;
            }
        }

        private void BuildWebView()
        {
            _web.Dock = DockStyle.Fill;
            _web.DefaultBackgroundColor = Color.FromArgb(243, 245, 248);
            Controls.Add(_web);
            _web.BringToFront();
        }

        // 启动占位：WebView2 首次创建用户配置要几秒，这段时间窗口是纯白的，
        // 看上去像卡死。铺一层品牌页，导航完成后再撤。
        void ShowSplash()
        {
            try
            {
                var box = new Panel { Dock = DockStyle.Fill, BackColor = Color.FromArgb(247, 248, 250) };
                var pic = new PictureBox
                {
                    SizeMode = PictureBoxSizeMode.Zoom,
                    Size = new Size(76, 76),
                };
                try
                {
                    var lp = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "logo.png");
                    if (File.Exists(lp))
                    {
                        pic.Image = Image.FromFile(lp);
                    }
                    else
                    {
                        // 兜底：安装包里一定有 ico，避免 logo.png 缺失时启动页空一块
                        var ip = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "zaixia.ico");
                        if (File.Exists(ip)) pic.Image = new Icon(ip, 76, 76).ToBitmap();
                    }
                }
                catch { }
                var tip = new Label
                {
                    Text = "正在启动…",
                    AutoSize = true,
                    ForeColor = Color.FromArgb(122, 132, 150),
                    Font = new Font("Microsoft YaHei UI", 9.5f),
                };
                box.Controls.Add(pic);
                box.Controls.Add(tip);
                LayoutSplash(box, pic, tip);
                box.Resize += (_, _) => LayoutSplash(box, pic, tip);
                Controls.Add(box);
                box.BringToFront();
                _splash = box;
            }
            catch { }
        }

        static void LayoutSplash(Panel box, PictureBox pic, Label tip)
        {
            int cy = box.ClientSize.Height / 2;
            pic.Location = new Point((box.ClientSize.Width - pic.Width) / 2, cy - 72);
            tip.Location = new Point((box.ClientSize.Width - tip.Width) / 2, cy + 20);
        }

        void HideSplash()
        {
            var s = _splash;
            if (s == null) return;
            _splash = null;
            try
            {
                // 撤早了会闪一下白，等前端首帧落定
                var t = new System.Windows.Forms.Timer { Interval = 260 };
                t.Tick += (_, _) => { t.Stop(); t.Dispose(); s.Dispose(); };
                t.Start();
            }
            catch { }
        }

        private async void OnShownAsync(object? sender, EventArgs e)
        {
            if (!_shotMode) Updater.StartSilently(this);
            Log("OnShown enter, shot=" + _shotMode);
            try
            {
                ApplyRoundedRegion();
                // 截图模式下加环境变量 ZX_SPLASH_SHOT=1 也能截到启动页，用于自验
                if (!_shotMode || Environment.GetEnvironmentVariable("ZX_SPLASH_SHOT") == "1") ShowSplash();
                Log("region applied");

                string userData = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".",
                    "webview-data");
                Log("creating env: " + userData);
                // 本地界面资源走的是 loopback 服务，缓存留着只会让升级后的界面还是旧的。
                // 内嵌资源一共几十 KB，关掉 HTTP 缓存代价可以忽略。
                // 允许外部注入 WebView2 浏览器参数：设了 WEBVIEW2_ADDITIONAL_BROWSER_ARGUMENTS
// （例如 --remote-debugging-port=9224）就能在不动鼠标键盘的前提下自动化验证真实外壳。
// 普通用户不设该变量时，行为与之前完全一致。
            var extraArgs = Environment.GetEnvironmentVariable("WEBVIEW2_ADDITIONAL_BROWSER_ARGUMENTS");
            var envOpts = new CoreWebView2EnvironmentOptions(
                string.IsNullOrWhiteSpace(extraArgs) ? "--disable-http-cache" : "--disable-http-cache " + extraArgs);
                var env = await CoreWebView2Environment.CreateAsync(null, userData, envOpts);
                Log("env created");
                await _web.EnsureCoreWebView2Async(env);
                Log("webview ready");

                var core = _web.CoreWebView2;
                core.Settings.AreDefaultContextMenusEnabled = false;
                core.Settings.IsStatusBarEnabled = false;
                core.Settings.AreBrowserAcceleratorKeysEnabled = true;
                core.Settings.IsZoomControlEnabled = false;
                core.WebMessageReceived += OnWebMessage;
                // 把真实版本号交给界面，避免「关于」写死一个和程序对不上的数字
                try
                {
                    await core.AddScriptToExecuteOnDocumentCreatedAsync(
                        "window.__ZX_VER='" + Updater.VER + "';window.__ZX_CODE=" + Updater.CODE + ";");
                }
                catch (Exception ex) { Log("inject ver failed: " + ex.Message); }

                core.NewWindowRequested += (_, args) =>
                {
                    args.Handled = true;
                    try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(args.Uri) { UseShellExecute = true }); }
                    catch { }
                };
                core.NavigationStarting += (_, args) =>
                {
                    // --url 调试模式：整页放行（后台 / 官网不属于本地内核域）
                    if (_startUrl != null) return;
                    if (!args.Uri.StartsWith(Backend.BaseUrl, StringComparison.OrdinalIgnoreCase) &&
                        !args.Uri.StartsWith("data:", StringComparison.OrdinalIgnoreCase) &&
                        !args.Uri.StartsWith("about:", StringComparison.OrdinalIgnoreCase))
                    {
                        args.Cancel = true;
                    }
                };
                core.NavigationCompleted += (_, args) =>
                {
                    Log("nav completed ok=" + args.IsSuccess + " err=" + args.WebErrorStatus);
                    HideSplash();
                };

                string navUrl = _startUrl ?? (Backend.BaseUrl + "/?t=" + DateTime.Now.Ticks);
                Log("navigate " + navUrl);
                core.Navigate(navUrl);

                if (_shotMode && _shotPath != null)
                {
                    await Task.Delay(_shotWait > 0 ? _shotWait : 3000);
                    if (!string.IsNullOrEmpty(_forceTheme))
                    {
                        await core.ExecuteScriptAsync("applyTheme('" + _forceTheme + "')");
                        await Task.Delay(1500);
                    }
                    if (!string.IsNullOrEmpty(_shotCmd))
                    {
                        await core.ExecuteScriptAsync(_shotCmd);
                        await Task.Delay(8000);
                    }
                    Log("capturing -> " + _shotPath);
                    bool ok = _shotWindow ? CaptureWindow(_shotPath) : await CaptureAsync(_shotPath);
                    Log("capture result=" + ok);
                    RealExit();
                }
            }
            catch (Exception ex)
            {
                Log("EXCEPTION: " + ex);
                if (_shotMode) { RealExit(); return; }
                MessageBox.Show("界面加载失败：" + ex.Message, "在下", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        [DllImport("user32.dll")]
        private static extern bool PrintWindow(IntPtr hwnd, IntPtr hdcBlt, uint nFlags);

        /// <summary>整窗截图（含自绘标题栏），用于验证壳的视觉。</summary>
        public bool CaptureWindow(string path)
        {
            try
            {
                using var bmp = new Bitmap(Width, Height);
                using (var g = Graphics.FromImage(bmp))
                {
                    IntPtr hdc = g.GetHdc();
                    bool ok = PrintWindow(Handle, hdc, 2); // PW_RENDERFULLCONTENT
                    g.ReleaseHdc(hdc);
                    if (!ok) Log("PrintWindow returned false");
                }
                bmp.Save(path, System.Drawing.Imaging.ImageFormat.Png);
                return true;
            }
            catch (Exception ex)
            {
                Log("window capture exception: " + ex);
                return false;
            }
        }

        /// <summary>离屏截图，供自动化验证使用。</summary>
        public async Task<bool> CaptureAsync(string path)
        {
            try
            {
                using var ms = new MemoryStream();
                await _web.CoreWebView2.CapturePreviewAsync(CoreWebView2CapturePreviewImageFormat.Png, ms);
                ms.Position = 0;
                using var fs = File.Create(path);
                await ms.CopyToAsync(fs);
                return true;
            }
            catch (Exception ex)
            {
                Log("capture exception: " + ex);
                return false;
            }
        }

        protected override bool ShowWithoutActivation => _shotMode;

        protected override CreateParams CreateParams
        {
            get
            {
                var cp = base.CreateParams;
                if (_shotMode) cp.ExStyle |= 0x08000000; // WS_EX_NOACTIVATE：截图时不抢焦点
                return cp;
            }
        }

        private void ApplyRoundedRegion()
        {
            if (WindowState == FormWindowState.Maximized || _shotMode)
            {
                Region = null;
                return;
            }
            var path = new GraphicsPath();
            int r = 8;
            var rect = new Rectangle(0, 0, Width, Height);
            path.AddArc(rect.X, rect.Y, r * 2, r * 2, 180, 90);
            path.AddArc(rect.Right - r * 2, rect.Y, r * 2, r * 2, 270, 90);
            path.AddArc(rect.Right - r * 2, rect.Bottom - r * 2, r * 2, r * 2, 0, 90);
            path.AddArc(rect.X, rect.Bottom - r * 2, r * 2, r * 2, 90, 90);
            path.CloseFigure();
            Region = new Region(path);
        }

        private void ToggleMax()
        {
            WindowState = WindowState == FormWindowState.Maximized
                ? FormWindowState.Normal
                : FormWindowState.Maximized;
        }

        private void RestoreWindow()
        {
            HideFloat();
            Show();
            WindowState = FormWindowState.Normal;
            Activate();
        }

        /// <summary>
        /// 闪电式收起：主界面藏起来，留个悬浮小窗跟进度。下载内核不动，
        /// 任务照跑。这是迅雷那套"关窗口不关程序"的习惯。
        /// </summary>
        private void HideToFloat()
        {
            try
            {
                Trace("HideToFloat: hide main");
                Hide();
                if (!FloatVisible)
                {
                    Trace("HideToFloat: creating FloatForm");
                    _float = new FloatForm();
                    _float.OpenMainRequested += (_, _) => RestoreWindow();
                    _float.HideRequested += (_, _) =>
                    {
                        _tray.ShowBalloonTip(2500, "在下", "已收进托盘，下载继续。双击托盘图标回到主界面。", ToolTipIcon.Info);
                    };
                }
                Trace("HideToFloat: show float");
                _float!.Show();
                _float.BringToFront();
                Trace("HideToFloat: done visible=" + _float.Visible);
            }
            catch (Exception ex)
            {
                Trace("HideToFloat 失败: " + ex);
                // 悬浮窗起不来也不能让主界面消失在半空中：报错 + 还原主窗
                Show();
                MessageBox.Show("悬浮小窗没能创建，已回到主界面。\n" + ex.Message,
                    "在下", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        private bool FloatVisible => _float != null && !_float.IsDisposed && _float.Visible;

        /// <summary>托盘里直接开扩展目录：省得用户去翻安装路径。</summary>
        private void OpenExtDir()
        {
            try
            {
                string dir = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "browser-extension");
                if (!Directory.Exists(dir))
                {
                    MessageBox.Show("没找到 browser-extension 目录，可能被移动或删除了。",
                        "在下", MessageBoxButtons.OK, MessageBoxIcon.Information);
                    return;
                }
                System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo
                {
                    FileName = dir,
                    UseShellExecute = true
                });
            }
            catch (Exception ex)
            {
                MessageBox.Show("打不开目录：" + ex.Message, "在下", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }        private void HideFloat()
        {
            if (_float != null && !_float.IsDisposed) _float.Hide();
        }

        private void RealExit()
        {
            _exiting = true;
            try { _tray.Visible = false; } catch { }
            try { if (_float != null && !_float.IsDisposed) _float.Close(); } catch { }
            if (Backend.OwnedByUs) Backend.Shutdown();
            Application.Exit();
        }

        /// <summary>
        /// 自动更新专用退出：更新脚本在等本进程消失，等不到就不替换。
        /// 以前走 Application.Exit()，但 OnFormClosing 会 e.Cancel=true 把窗口收进托盘/悬浮窗，
        /// 进程根本没退，脚本一直等 → 装不上新版 → 下次启动又提示更新（死循环）。
        /// 这里先把"正在退出"标志立起来，再结束进程，不给任何分支拦截的机会。
        /// </summary>
        internal void ExitForUpdate()
        {
            _exiting = true;
            try { _tray.Visible = false; } catch { }
            try { if (_float != null && !_float.IsDisposed) _float.Close(); } catch { }
            try { if (Backend.OwnedByUs) Backend.Shutdown(); } catch { }
            try { Application.Exit(); } catch { }
            // 兜底：退出消息循环若被任何窗口拦下，直接结束进程
            try { Environment.Exit(0); } catch { }
        }

        /// <summary>还有任务在跑时，退出前问一句；没有任务或查询失败则直接放行。</summary>
        private bool ConfirmExitIfBusy()
        {
            try
            {
                using var hc = new System.Net.Http.HttpClient { Timeout = TimeSpan.FromMilliseconds(900) };
                string json = hc.GetStringAsync(Backend.BaseUrl + "/api/app/overview").GetAwaiter().GetResult();
                using var doc = System.Text.Json.JsonDocument.Parse(json);
                int running = doc.RootElement.GetProperty("data").GetProperty("downloading").GetInt32();
                if (running <= 0) return true;
                return MessageBox.Show(
                    $"当前还有 {running} 个任务正在下载。\n\n退出会中断下载，已写入的分片不会丢失，下次启动可继续。\n\n确定退出？",
                    "在下",
                    MessageBoxButtons.YesNo, MessageBoxIcon.Question, MessageBoxDefaultButton.Button2) == DialogResult.Yes;
            }
            catch
            {
                return true; // 内核已不在，直接退
            }
        }

        private void OnFormClosing(object? sender, FormClosingEventArgs e)
        {
            Trace($"OnFormClosing reason={e.CloseReason} shot={_shotMode} exiting={_exiting} mode={ReadCloseMode()}");
            if (_shotMode) return;
            if (_exiting)
            {
                if (Backend.OwnedByUs) Backend.Shutdown();
                return;
            }
            // 系统关机/注销就别拦，让 Windows 正常收尾
            if (e.CloseReason == CloseReason.WindowsShutDown)
            {
                if (Backend.OwnedByUs) Backend.Shutdown();
                return;
            }
            // 其余一律拦下来：点 × 只是收窗口，下载内核不动。
            // 不再只认 CloseReason.UserClosing —— 程序在后台时关闭请求会被标成
            // TaskManagerClosing，按老写法会直接把下载停了，这才是"关窗口就断",
            // 也是老板反馈"叉号点不掉/点了全断"的根。
            e.Cancel = true;
            switch (ReadCloseMode())
            {
                case "exit":
                    if (ConfirmExitIfBusy()) RealExit();
                    break;
                case "tray":
                    Hide();
                    _tray.ShowBalloonTip(2500, "在下", "已缩到托盘，下载继续。双击托盘图标回到主界面。", ToolTipIcon.Info);
                    break;
                default:
                    HideToFloat();
                    break;
            }
        }

        /// <summary>壳层排障日志：storage\shell-trace.log（只追加，不轮转，量极小）。</summary>
        internal static void Trace(string msg)
        {
            try
            {
                string dir = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage");
                Directory.CreateDirectory(dir);
                File.AppendAllText(Path.Combine(dir, "shell-trace.log"),
                    $"[{DateTime.Now:HH:mm:ss.fff}] {msg}\r\n");
            }
            catch { }
        }

        /// <summary>
        /// 点 × 时的去向，由前端设置页写入 storage\close-mode.txt：
        /// float（默认，悬浮小窗）/ tray（只留托盘）/ exit（直接退出）。
        /// </summary>
        private static string ReadCloseMode()
        {
            try
            {
                string p = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage", "close-mode.txt");
                if (!File.Exists(p)) return "float";
                string v = File.ReadAllText(p).Trim().ToLowerInvariant();
                return v is "tray" or "exit" or "float" ? v : "float";
            }
            catch { return "float"; }
        }

        protected override void WndProc(ref Message m)
        {
            const int WM_NCHITTEST = 0x84;
            if (m.Msg == WM_NCHITTEST && WindowState == FormWindowState.Normal)
            {
                base.WndProc(ref m);
                if ((int)m.Result == 0x1) // HTCLIENT
                {
                    var p = PointToClient(new Point(m.LParam.ToInt32() & 0xFFFF, (m.LParam.ToInt32() >> 16) & 0xFFFF));
                    int b = ResizeBorder;
                    bool left = p.X <= b, right = p.X >= Width - b, top = p.Y <= b, bottom = p.Y >= Height - b;
                    if (top && left) m.Result = (IntPtr)13;
                    else if (top && right) m.Result = (IntPtr)14;
                    else if (bottom && left) m.Result = (IntPtr)16;
                    else if (bottom && right) m.Result = (IntPtr)17;
                    else if (left) m.Result = (IntPtr)10;
                    else if (right) m.Result = (IntPtr)11;
                    else if (top) m.Result = (IntPtr)12;
                    else if (bottom) m.Result = (IntPtr)15;
                }
                return;
            }
            base.WndProc(ref m);
        }

        /// <summary>托盘图标：优先用随包的 zaixia.ico，取不到再退回系统图标。</summary>
        private Icon TrayIcon()
        {
            try
            {
                string p = Path.Combine(AppContext.BaseDirectory, "zaixia.ico");
                if (File.Exists(p)) return new Icon(p, 16, 16);
            }
            catch { }
            return MakeIcon();
        }

        private Icon MakeIcon()
        {
            using var bmp = new Bitmap(32, 32);
            using (var g = Graphics.FromImage(bmp))
            {
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.Clear(Color.Transparent);
                using var brush = new SolidBrush(ColAmber);
                g.FillPolygon(brush, new[]
                {
                    new Point(16, 2), new Point(28, 12), new Point(16, 22), new Point(4, 12)
                });
                using var brush2 = new SolidBrush(Color.FromArgb(150, 45, 212, 191));
                g.FillPolygon(brush2, new[]
                {
                    new Point(16, 18), new Point(26, 25), new Point(16, 31), new Point(6, 25)
                });
            }
            return Icon.FromHandle(bmp.GetHicon());
        }
    }
}
