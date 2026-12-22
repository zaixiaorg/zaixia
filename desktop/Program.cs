// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​‌​​​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​​‌‌‌​‌‌‌​​‌​​‌‌​​​​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;

namespace Zaixia
{
    /// <summary>
    /// 在下 Zaixia 启动入口（窗口标题只显示「在下」）。
    /// 作者：Holin
    /// </summary>
    internal static class Program
    {
        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern IntPtr FindWindow(string? lpClassName, string lpWindowName);
        [DllImport("user32.dll")]
        private static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);
        [DllImport("user32.dll")]
        private static extern bool SetForegroundWindow(IntPtr hWnd);

        private const string WindowTitle = "在下";

        private static void CrashLog(Exception ex)
        {
            try
            {
                string dir = System.IO.Path.Combine(
                    System.IO.Path.GetDirectoryName(Application.ExecutablePath) ?? ".", "storage");
                System.IO.Directory.CreateDirectory(dir);
                System.IO.File.AppendAllText(System.IO.Path.Combine(dir, "shell-crash.log"),
                    $"[{DateTime.Now:yyyy-MM-dd HH:mm:ss}] {ex}\r\n\r\n");
            }
            catch { }
        }

        [STAThread]
        private static void Main(string[] args)
        {
            bool shotMode = false;
            bool shotWindow = false;
            string? shotPath = null;
            string? forceTheme = null;
            string? shotCmd = null;
            int shotWait = 0;
            string? startUrl = null;
            int startW = 0, startH = 0;
            for (int i = 0; i < args.Length; i++)
            {
                if ((args[i] == "--shot" || args[i] == "-s") && i + 1 < args.Length)
                {
                    shotMode = true;
                    shotPath = args[++i];
                }
                else if (args[i] == "--shot-window")
                {
                    shotWindow = true;
                }
                else if (args[i] == "--shot-settings")
                {
                    shotCmd = "setTimeout(function(){document.getElementById('btn-settings').click();},1200)";
                }
                else if (args[i] == "--shot-settings-cat")
                {
                    shotCmd = "setTimeout(function(){document.getElementById('btn-settings').click(); setTimeout(function(){var s=document.querySelector('#settings .sheet'); var c=document.getElementById('cat-list'); if(s&&c){s.scrollTop=c.offsetTop-140;}},1800);},1200)";
                }
                else if (args[i] == "--shot-settings-notify")
                {
                    shotCmd = "setTimeout(function(){document.getElementById('btn-settings').click(); setTimeout(function(){var s=document.querySelector('#settings .sheet'); if(s)s.scrollTop=s.scrollHeight;},1800);},1200)";
                }
                else if (args[i] == "--shot-store")
                {
                    shotCmd = "document.getElementById('btn-store').click()";
                }
                else if (args[i] == "--shot-store-installed")
                {
                    shotCmd = "document.getElementById('btn-store').click(); setTimeout(function(){document.querySelector('.store-tabs button[data-tab=\"installed\"]').click()},1500)";
                }
                else if (args[i] == "--shot-store-all")
                {
                    shotCmd = "document.getElementById('btn-store').click(); setTimeout(function(){document.querySelector('.store-tabs button[data-tab=\"all\"]').click()},1200)";
                }
                else if (args[i] == "--shot-extcfg")
                {
                    shotCmd = "document.getElementById('btn-store').click(); setTimeout(function(){document.querySelector('.store-tabs button[data-tab=installed]').click()},1200); setTimeout(function(){var b=document.querySelector('[data-config]'); if(b)b.click()},2600)";
                }
                else if (args[i] == "--shot-quarkpeek")
                {
                    shotCmd = "document.getElementById('btn-new').click(); setTimeout(function(){var i=document.getElementById('url-input'); i.value='https://pan.quark.cn/s/5c0585b21655'; document.getElementById('btn-submit').click();},900); setTimeout(function(){var cks=document.querySelectorAll('#qkpeek-list .qk-ck'); if(cks.length>2){cks[2].click();} if(cks.length>4){cks[4].click();}},4200)";
                }
                else if (args[i] == "--shot-bdguide")
                {
                    shotCmd = "document.getElementById('btn-new').click(); setTimeout(function(){var i=document.getElementById('url-input'); i.value='https://pan.baidu.com/s/1AbCdEfGh'; document.getElementById('btn-submit').click();},900)";
                }
                else if (args[i] == "--shot-pickfiles")
                {
                    shotCmd = "pickFilesFrom([{name:'2026.2160p.WEB-DL.H265.DV.DDP5.1.Atmos.mkv',size:16540000000,path:'4K/'},{name:'2026.1080p.WEB-DL.H265.SDR.10bit.mkv',size:20870000000,path:'国内版，国英双语/'},{name:'2026.IMAX.2160p.CORE.WEB-DL.DDP5.1.Atmos.mkv',size:88670000000,path:''}],'测试分享')";
                }
                else if (args[i] == "--shot-failchip")
                {
                    shotCmd = "setTimeout(function(){var c=document.getElementById('fail-chip'); if(c){c.hidden=false; document.getElementById('fail-n').textContent='2';}},1200)";
                }
                else if (args[i] == "--shot-js" && i + 1 < args.Length)
                {
                    shotCmd = args[++i];
                }
                else if (args[i] == "--url" && i + 1 < args.Length)
                {
                    // 调试用：截图模式下直接打开任意地址（后台、官网），不启本地内核
                    startUrl = args[++i];
                }
                else if (args[i] == "--size" && i + 1 < args.Length)
                {
                    // 调试用：--size 1920x1160，按目标分辨率的真实视口拍图
                    var m = System.Text.RegularExpressions.Regex.Match(args[++i], @"^(\d{3,4})[xX](\d{3,4})$");
                    if (m.Success)
                    {
                        startW = int.Parse(m.Groups[1].Value);
                        startH = int.Parse(m.Groups[2].Value);
                    }
                }
                else if (args[i] == "--shot-wait" && i + 1 < args.Length)
                {
                    // 等任务真正跑起来再拍：BT 连源、网盘解析都要时间，
                    // 固定 3 秒只能拍到 0 速度的空画面。
                    int.TryParse(args[++i], out shotWait);
                }
                else if (args[i] == "--theme" && i + 1 < args.Length)
                {
                    forceTheme = args[++i];
                }
            }

            if (!shotMode)
            {
                // 单实例：已有窗口则激活它
                var exist = FindWindow(null, WindowTitle);
                if (exist != IntPtr.Zero)
                {
                    ShowWindow(exist, 9); // SW_RESTORE
                    SetForegroundWindow(exist);
                    return;
                }
            }

            using var mutex = new Mutex(true, @"Global\Zaixia_SingleInstance", out bool createdNew);
            if (!shotMode && !createdNew)
            {
                var exist = FindWindow(null, WindowTitle);
                if (exist != IntPtr.Zero) { ShowWindow(exist, 9); SetForegroundWindow(exist); }
                return;
            }

            ApplicationConfiguration.Initialize();

            // 壳里的异常以前是静默的：界面一闪没了，用户完全不知道发生了什么。
            // 统一落到 storage\shell-crash.log，出问题能查。
            Application.SetUnhandledExceptionMode(UnhandledExceptionMode.CatchException);
            Application.ThreadException += (_, ev) =>
            {
                CrashLog(ev.Exception);
                MessageBox.Show("在下 遇到一个内部错误，已记录到 storage\\shell-crash.log：\n"
                    + ev.Exception.Message, "在下", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                };
            AppDomain.CurrentDomain.UnhandledException += (_, ev) =>
            {
                if (ev.ExceptionObject is Exception ex) CrashLog(ex);
            };

            // --url 指向外部站点时（后台/官网截图）不需要本地下载内核，省一次起服务
            bool external = startUrl != null && !startUrl.Contains("127.0.0.1") && !startUrl.Contains("localhost");
            if (!external && !Backend.EnsureStarted(out string msg))
            {
                MessageBox.Show("下载内核启动失败：\n" + msg, "在下", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            Application.Run(new ShellForm(shotMode, shotPath, forceTheme, shotCmd, shotWindow, shotWait, startUrl, startW, startH));
        }
    }
}
