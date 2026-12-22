// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​​​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​‌‌​​‌​‌​‌‌​‌‌‌​​‌‌​​‌​​​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.Net.Http;
using System.Net.Sockets;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Zaixia
{
    /// <summary>
    /// 后端进程管理：负责拉起 zaixia-core.exe、探测端口、退出时回收。
    /// 作者：Holin
    /// </summary>
    internal static class Backend
    {
        public const string Host = "127.0.0.1";
        public const int Port = 18930;
        public static string BaseUrl => $"http://{Host}:{Port}";

        private static Process? _proc;
        public static bool OwnedByUs => _proc != null && !_proc.HasExited;

        public static bool PortAlive()
        {
            try
            {
                using var c = new TcpClient();
                var t = c.ConnectAsync(Host, Port);
                if (!t.Wait(600)) return false;
                return c.Connected;
            }
            catch { return false; }
        }

        /// <summary>
        /// 确保后端可用：已有实例则复用，否则拉起同目录的 zaixia-core.exe。
        /// 返回 true 表示最终可用。
        /// </summary>
        public static bool EnsureStarted(out string message)
        {
            message = "";
            if (PortAlive()) { message = "复用已运行的内核"; return true; }

            string coreName = "zaixia-core.exe";
            string? dir = Path.GetDirectoryName(Application.ExecutablePath);
            string corePath = Path.Combine(dir ?? ".", coreName);
            if (!File.Exists(corePath))
            {
                string devPath = Path.GetFullPath(Path.Combine(dir ?? ".", "..", "dist", coreName));
                if (File.Exists(devPath)) corePath = devPath;
                else { message = "未找到内核文件 zaixia-core.exe，请确认压缩包已完整解压"; return false; }
            }

            try
            {
                var psi = new ProcessStartInfo(corePath)
                {
                    WorkingDirectory = Path.GetDirectoryName(corePath)!,
                    UseShellExecute = false,
                    CreateNoWindow = true,
                    WindowStyle = ProcessWindowStyle.Hidden,
                };
                // 把外壳认的版本号交给内核，统计里才分得清是哪个版本在跑
                psi.ArgumentList.Add("-ver");
                psi.ArgumentList.Add(Updater.VER);
                psi.ArgumentList.Add("-vcode");
                psi.ArgumentList.Add(Updater.CODE.ToString());
                psi.ArgumentList.Add("-pf");
                psi.ArgumentList.Add("windows");
                _proc = Process.Start(psi);
                if (_proc == null) { message = "内核启动失败"; return false; }
            }
            catch (Exception ex)
            {
                message = "内核启动异常：" + ex.Message;
                return false;
            }

            // 最多等 20 秒
            for (int i = 0; i < 100; i++)
            {
                if (PortAlive()) { message = "内核已就绪"; return true; }
                if (_proc.HasExited) { message = "内核提前退出，代码 " + _proc.ExitCode; return false; }
                Thread.Sleep(200);
            }
            message = "内核响应超时";
            return false;
        }

        public static void Shutdown()
        {
            try
            {
                if (_proc is { HasExited: false })
                {
                    _proc.Kill(entireProcessTree: true);
                    _proc.WaitForExit(2500);
                }
            }
            catch { /* 忽略 */ }
        }
    }
}
