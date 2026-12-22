// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​​​‌‌​​‌‌​‌‌​​​‌‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​‌​​​‌​​​‌‌​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.Net.Http;
using System.Runtime.InteropServices;
using System.Text.Json;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Zaixia
{
    /// <summary>
    /// 迅雷式悬浮小窗：主界面收起来后桌面右上角留这么一条，实时看总速度。
    ///
    /// 交互：拖动移位置（记住）、双击回主界面、右上角 × 收进托盘、右键菜单退出。
    /// 视觉：54px 高的胶囊，深色渐变 + 系统投影 + 品牌 logo，尽量不显眼但一眼能认。
    /// 作者：Holin
    /// </summary>
    public sealed class FloatForm : Form
    {
        private static readonly HttpClient Http = new HttpClient { Timeout = TimeSpan.FromSeconds(3) };

        // 尺寸刻意压到"一条"的量级：再大就挡桌面了。
        private const int W = 196;
        private const int H = 54;
        private const int LogoSize = 16;

        private readonly System.Windows.Forms.Timer _timer;
        private readonly Font _fontSpd = new Font("Consolas", 16f, FontStyle.Bold, GraphicsUnit.Pixel);
        private readonly Font _fontSub = new Font("Microsoft YaHei UI", 10f, FontStyle.Regular, GraphicsUnit.Pixel);

        private double _speed;
        private double _upSpeed;
        private int _downloading;
        private bool _busy;
        private bool _hoverClose;
        private bool _hoverAll;
        private bool _dragging;
        private bool _dragArmed;
        private DateTime _lastLeftAt = DateTime.MinValue;
        private DateTime _openedAt = DateTime.MinValue;
        private Point _dragFrom;
        private Point _dragOrig;
        private Image? _logo;
        private readonly ContextMenuStrip _menu;

        /// <summary>双击时由主窗口接管。</summary>
        public event EventHandler? OpenMainRequested;
        /// <summary>点了 × 想收起时通知主窗口。</summary>
        public event EventHandler? HideRequested;

        private static string StorageDir => Path.Combine(
            Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage");

        private static string PosFile => Path.Combine(StorageDir, "float-pos.txt");

        public FloatForm()
        {
            Text = "在下";
            FormBorderStyle = FormBorderStyle.None;
            ShowInTaskbar = false;
            TopMost = true;
            StartPosition = FormStartPosition.Manual;
            Size = new Size(W, H);
            BackColor = Color.FromArgb(24, 31, 41);
            DoubleBuffered = true;
            Opacity = 0.96;
            Cursor = Cursors.SizeAll;

            _timer = new System.Windows.Forms.Timer { Interval = 1000 };
            _timer.Tick += async (_, _) => await RefreshStats();
            MouseDown += OnDragStart;

            // 右键菜单：主流下载器的悬浮窗都有，不然只剩双击一条路，用户会以为是死物
            _menu = new ContextMenuStrip { ShowImageMargin = false };
            _menu.Items.Add("打开主界面", null, (_, _) => OpenMainRequested?.Invoke(this, EventArgs.Empty));
            _menu.Items.Add("贴到右上角", null, (_, _) => SnapTopRight());
            _menu.Items.Add(new ToolStripSeparator());
            // 一键暂停/继续：任务多的时候，回主界面挨个点没必要
            _menu.Items.Add("暂停全部", null, async (_, _) => await BulkAsync("pause-all"));
            _menu.Items.Add("继续全部", null, async (_, _) => await BulkAsync("resume-all"));
            _menu.Items.Add(new ToolStripSeparator());
            _menu.Items.Add("收进托盘（继续下载）", null, (_, _) => HideRequested?.Invoke(this, EventArgs.Empty));
            ContextMenuStrip = _menu;
        }

        /// <summary>要系统投影：无边框窗口没有阴影就会像贴纸。</summary>
        protected override CreateParams CreateParams
        {
            get
            {
                var cp = base.CreateParams;
                cp.ClassStyle |= 0x00020000; // CS_DROPSHADOW
                return cp;
            }
        }

        protected override bool ShowWithoutActivation => true;

        protected override void OnLoad(EventArgs e)
        {
            base.OnLoad(e);
            LoadLogo();
            ApplyRoundRegion();
            RestorePosition();
            _ = RefreshStats();
            _timer.Start();
        }

        private void LoadLogo()
        {
            try
            {
                string p = Path.Combine(
                    Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "logo.png");
                if (!File.Exists(p)) return;
                using var src = Image.FromFile(p);
                _logo = new Bitmap(src, new Size(LogoSize, LogoSize));
            }
            catch { /* 没图就不画，功能不受影响 */ }
        }

        protected override void OnFormClosed(FormClosedEventArgs e)
        {
            _timer.Stop();
            _timer.Dispose();
            base.OnFormClosed(e);
        }

        private void ApplyRoundRegion()
        {
            using var path = RoundedRect(new Rectangle(0, 0, Width, Height), 13);
            Region = new Region(path);
        }

        private static GraphicsPath RoundedRect(Rectangle r, int radius)
        {
            int d = radius * 2;
            var p = new GraphicsPath();
            p.AddArc(r.X, r.Y, d, d, 180, 90);
            p.AddArc(r.Right - d, r.Y, d, d, 270, 90);
            p.AddArc(r.Right - d, r.Bottom - d, d, d, 0, 90);
            p.AddArc(r.X, r.Bottom - d, d, d, 90, 90);
            p.CloseFigure();
            return p;
        }

        private void RestorePosition()
        {
            try
            {
                if (File.Exists(PosFile))
                {
                    var parts = File.ReadAllText(PosFile).Trim().Split(',');
                    if (parts.Length == 2 && int.TryParse(parts[0], out int x) && int.TryParse(parts[1], out int y))
                    {
                        var screen = Screen.FromPoint(new Point(x, y)).WorkingArea;
                        x = Math.Min(Math.Max(x, screen.Left), screen.Right - Width);
                        y = Math.Min(Math.Max(y, screen.Top), screen.Bottom - Height);
                        Location = new Point(x, y);
                        return;
                    }
                }
            }
            catch { /* 读失败就用默认位置 */ }

            // 默认贴右上角：不挡任务栏、不挡字幕
            var wa = Screen.PrimaryScreen?.WorkingArea ?? new Rectangle(0, 0, 1920, 1080);
            Location = new Point(wa.Right - Width - 18, wa.Top + 18);
        }

        private void SavePosition()
        {
            try
            {
                Directory.CreateDirectory(StorageDir);
                File.WriteAllText(PosFile, $"{Left},{Top}");
            }
            catch { /* 落盘失败不影响使用 */ }
        }

        private async Task RefreshStats()
        {
            try
            {
                string json = await Http.GetStringAsync(Backend.BaseUrl + "/api/app/overview").ConfigureAwait(true);
                using var doc = JsonDocument.Parse(json);
                if (doc.RootElement.TryGetProperty("data", out var data))
                {
                    _speed = data.TryGetProperty("speed", out var s) ? s.GetDouble() : 0;
                    _upSpeed = data.TryGetProperty("uploadSpeed", out var us) ? us.GetDouble() : 0;
                    _downloading = data.TryGetProperty("downloading", out var d) ? d.GetInt32() : 0;
                    _busy = _downloading > 0 || _speed > 0;
                }
            }
            catch
            {
                // 内核没起来或正在退出：显示断开，不要假装在跑
                _busy = false;
                _speed = 0;
                _upSpeed = 0;
                _downloading = 0;
            }
            // 没任务时淡下去，别在桌面上抢注意力；有任务恢复常态
            if (!_hoverAll) Opacity = _busy ? 0.96 : 0.82;
            Invalidate();
        }

        /// <summary>
        /// 按下左键：只记起点，不走系统拖动。
        /// 原来这里发 WM_NCLBUTTONDOWN/HTCAPTION 交给系统拖，代价是系统进入自己的
        /// modal 拖动循环，第二次 MouseDown 被循环吃掉，WinForms 合成不出 DoubleClick，
        /// 于是「双击浮窗回主界面」永远不响——这就是那一版的真 bug。
        /// 现在自己算位移，双击消息照常到达。
        /// </summary>
        private void OnDragStart(object? sender, MouseEventArgs e)
        {            if (e.Button != MouseButtons.Left || CloseRect.Contains(e.Location)) return;

            // 自己数「两次左键间隔」，不指望系统合成 DoubleClick。
            // 之前靠 OnMouseDoubleClick，而它依赖第二次 WM_LBUTTONDOWN 能派发到窗口；
            // 拖动循环一接管，这条消息就断了，双击永远不响。
            var now = DateTime.UtcNow;
            if (_lastLeftAt != DateTime.MinValue &&
                (now - _lastLeftAt).TotalMilliseconds <= SystemInformation.DoubleClickTime)
            {
                _lastLeftAt = DateTime.MinValue;
                _dragArmed = false;
                _dragging = false;
                // 去抖：WinForms 有可能把一次双击拆成多条 MouseDown，
                // 800ms 内只认头一次，免得主界面被连开三遍闪三下。
                if ((now - _openedAt).TotalMilliseconds > 800)
                {
                    _openedAt = now;
                    SavePosition();
                    OpenMainRequested?.Invoke(this, EventArgs.Empty);
                }
                return;
            }
            _lastLeftAt = now;

            _dragFrom = Cursor.Position;
            _dragOrig = Location;
            _dragArmed = true;
        }

        /// <summary>位移超过 4px 才算真拖，避免单击或双击第一下时手抖把窗口挪歪。</summary>
        private void BeginDragMove()
        {
            if (!_dragArmed) return;
            var now = Cursor.Position;
            int dx = now.X - _dragFrom.X, dy = now.Y - _dragFrom.Y;
            if (!_dragging)
            {
                if (Math.Abs(dx) + Math.Abs(dy) < 4) return;
                _dragging = true;
            }
            Location = new Point(_dragOrig.X + dx, _dragOrig.Y + dy);
        }

        protected override void OnMouseUp(MouseEventArgs e)
        {
            if (_dragArmed)
            {
                _dragArmed = false;
                if (_dragging)
                {
                    _dragging = false;
                    SavePosition();   // 只在松手时落盘，拖动过程不再每像素写文件
                }
            }
            base.OnMouseUp(e);
        }

        /// <summary>× 的命中框，稍微放大到手好点的尺寸。</summary>
        private Rectangle CloseRect => new Rectangle(Width - 26, 7, 18, 18);

        protected override void OnMouseMove(MouseEventArgs e)
        {
            if (_dragArmed) BeginDragMove();

            bool hover = CloseRect.Contains(e.Location);
            if (hover != _hoverClose)
            {
                _hoverClose = hover;
                Cursor = hover ? Cursors.Hand : Cursors.SizeAll;
                Invalidate(new Rectangle(CloseRect.X - 2, CloseRect.Y - 2,
                    CloseRect.Width + 4, CloseRect.Height + 4));
            }
            base.OnMouseMove(e);
        }

        protected override void OnMouseLeave(EventArgs e)
        {
            _hoverAll = false;
            Opacity = _busy ? 0.96 : 0.82;
            if (_hoverClose)
            {
                _hoverClose = false;
                Invalidate();
            }
            base.OnMouseLeave(e);
        }

        protected override void OnMouseClick(MouseEventArgs e)
        {
            // 单击只处理右上角 ×（收进托盘）。窗体本身不开主界面：
            // ① 老板要的是双击，主流下载器也是双击；
            // ② 拖动是自己算位移的，松手也会走到 Click，若保留"单击开窗"，
            //    拖一下就把主界面弹出来，比原bug更烦人。
            bool moved = Math.Abs(Cursor.Position.X - _dragFrom.X)
                       + Math.Abs(Cursor.Position.Y - _dragFrom.Y) >= 4;
            if (e.Button == MouseButtons.Left && !moved)
            {
                if (CloseRect.Contains(e.Location))
                {
                    SavePosition();
                    HideRequested?.Invoke(this, EventArgs.Empty);
                    Hide();
                }
                // 窗体区域的单击不做任何事，回主界面交给双击（见 OnDragStart）。
            }
            base.OnMouseClick(e);
        }

        protected override void OnMouseEnter(EventArgs e)
        {
            base.OnMouseEnter(e);
            _hoverAll = true;
            Opacity = 1.0;   // 指上来就实心，方便看清数字再决定点不点
        }

        private void SnapTopRight()
        {
            var wa = Screen.FromPoint(Location).WorkingArea;
            Location = new Point(wa.Right - Width - 18, wa.Top + 18);
            SavePosition();
        }

        /// <summary>调后端的批量接口，动作只有 pause-all / resume-all 两种。</summary>
        private async Task BulkAsync(string action)
        {
            try
            {
                using var content = new StringContent("{}", System.Text.Encoding.UTF8, "application/json");
                using var resp = await Http.PostAsync(Backend.BaseUrl + "/api/app/tasks/" + action, content)
                    .ConfigureAwait(true);
                await RefreshStats();
            }
            catch
            {
                // 内核没起来（正在启动或已退出）就什么都不做，不要把异常弹到桌面
            }
        }

        protected override void OnMouseDoubleClick(MouseEventArgs e)
        {
            // 入口已经统一到 OnDragStart 里的自算双击：系统若也合成了 DoubleClick，
            // 这里再开一次主界面会多闪一遍，所以这里只吞掉不处理。
            if (e.Button == MouseButtons.Left && !CloseRect.Contains(e.Location)) { /* 已在 OnDragStart 处理 */ }
            base.OnMouseDoubleClick(e);
        }

        protected override void OnMove(EventArgs e)
        {
            base.OnMove(e);
            // 拖动过程中每移动 1px 都会进这里，原来每次都写一次磁盘配置，
            // 拖一趟能写几百次。改为拖动中不落盘，松手时由 OnMouseUp 保存。
            if (!_dragging) SavePosition();
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;
            g.TextRenderingHint = System.Drawing.Text.TextRenderingHint.ClearTypeGridFit;

            // 背景：竖向渐变，上浅下深，比纯色有体积感
            using (var bg = new LinearGradientBrush(
                ClientRectangle, Color.FromArgb(38, 49, 64), Color.FromArgb(21, 27, 36), 90f))
                g.FillRectangle(bg, ClientRectangle);

            // 顶部内高光（1px），模拟玻璃边
            using (var hl = new Pen(Color.FromArgb(30, Color.White), 1f))
                g.DrawLine(hl, 13, 1, Width - 13, 1);

            // logo
            const int logoX = 11;
            int logoY = (Height - LogoSize) / 2;
            if (_logo != null) g.DrawImage(_logo, logoX, logoY, LogoSize, LogoSize);

            int textX = logoX + LogoSize + 8;

            // 主行：速度整串一次画完，避免数字/单位错位
            SplitSpeed(_speed, out string sVal, out string sUnit);
            using (var bSpd = new SolidBrush(_busy
                ? Color.FromArgb(122, 176, 255)   // 在跑：品牌蓝
                : Color.FromArgb(126, 140, 158))) // 空闲：灰，弱化但不消失
                g.DrawString(sVal + " " + sUnit, _fontSpd, bSpd, new PointF(textX, 5f));

            // 副行：任务数 / 上传速率
            string sub = _busy
                ? $"{_downloading} 个下载中 · ↑ {FmtSpeed(_upSpeed)}"
                : "暂无下载任务";
            using (var bSub = new SolidBrush(Color.FromArgb(138, 155, 176)))
                g.DrawString(sub, _fontSub, bSub, new PointF(textX, 31f));

            // 右上角关闭键
            var cr = CloseRect;
            if (_hoverClose)
                using (var hb = new SolidBrush(Color.FromArgb(198, 64, 64)))
                    g.FillEllipse(hb, cr);
            float pad = 6.5f;
            using (var pen = new Pen(_hoverClose ? Color.White : Color.FromArgb(132, 148, 168), 1.2f))
            {
                g.DrawLine(pen, cr.Left + pad, cr.Top + pad, cr.Right - pad, cr.Bottom - pad);
                g.DrawLine(pen, cr.Right - pad, cr.Top + pad, cr.Left + pad, cr.Bottom - pad);
            }
        }

        private static void SplitSpeed(double bps, out string value, out string unit)
        {
            if (bps < 1024) { value = "0"; unit = "B/s"; return; }
            string[] u = { "KB/s", "MB/s", "GB/s" };
            double v = bps / 1024.0;
            int i = 0;
            while (v >= 1024 && i < u.Length - 1) { v /= 1024; i++; }
            value = v >= 100 ? v.ToString("0") : v.ToString("0.00");
            unit = u[i];
        }

        private static string FmtSpeed(double bps)
        {
            if (bps < 1024) return "0 B/s";
            string[] u = { "KB/s", "MB/s", "GB/s" };
            double v = bps / 1024.0;
            int i = 0;
            while (v >= 1024 && i < u.Length - 1) { v /= 1024; i++; }
            return (v >= 100 ? v.ToString("0") : v.ToString("0.0")) + " " + u[i];
        }

        [DllImport("user32.dll")] private static extern bool ReleaseCapture();
        [DllImport("user32.dll")] private static extern IntPtr SendMessage(IntPtr hWnd, int msg, IntPtr wParam, IntPtr lParam);
    }
}
