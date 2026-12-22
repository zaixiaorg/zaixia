// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​​​​​‌​‌‌‌‌​‌​‌​‌​‌​‌‌‌​​​​​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​​​‌‌​‌‌‌​​‌‌‍
using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.IO.Compression;
using System.Net.Http;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Zaixia
{
    /// <summary>
    /// 桌面端自动更新。
    /// 真源是 https://www.zaixia.org/api/version.json 的 platforms.windows 节点，
    /// 按单调递增的 code 比对，不比版本字符串（1.10 与 1.9 按字符串比会判错）。
    /// 替换策略：下载 → MD5 校验 → 解压 → 用一个 PowerShell 脚本等本进程退出后覆盖，
    /// 覆盖完把新程序拉起来。脚本走 UTF-8 BOM，中文路径不会乱码。
    /// 发版只改下面的 VER，CODE 会跟着算出来。
    /// </summary>
    internal static class Updater
    {
        const string API = "https://www.zaixia.org/api/version.json";
        const string CHANNEL = "windows";
        /// <summary>当前程序版本，界面「关于」也读它，发版只改这一处</summary>
        internal const string VER = "1.1.3";
        /// <summary>
        /// 由 VER 自动折成的单调 build 号（1.1.3 → 10103）。
        /// 原来是手写的常量，1.1.2 发版时只改了 VER 忘了改它（还是 10011），
        /// 服务端 10102 永远大于本地 10011，装上新版照样弹「发现新版本」。
        /// 现在从版本号算，两处不会再对不上。
        /// </summary>
        internal static readonly int CODE = CodeOf(VER);

        static int CodeOf(string v)
        {
            var parts = (v ?? "").Split('.');
            int major = 0, minor = 0, patch = 0;
            int.TryParse(parts.Length > 0 ? parts[0] : "0", out major);
            int.TryParse(parts.Length > 1 ? parts[1] : "0", out minor);
            int.TryParse(parts.Length > 2 ? parts[2] : "0", out patch);
            return major * 10000 + minor * 100 + patch;
        }

        static readonly HttpClient Http = new HttpClient { Timeout = TimeSpan.FromSeconds(15) };

        public static void StartSilently(Form owner)
        {
            Task.Run(async () =>
            {
                // 启动就把带宽抢走不合适，等界面稳定再说
                await Task.Delay(6000);
                try { await CheckAsync(owner, false); } catch { /* 更新检查永不打扰启动 */ }
            });
        }

        public static void CheckManually(Form owner)
        {
            Task.Run(async () =>
            {
                try { await CheckAsync(owner, true); }
                catch (Exception ex) { Msg(owner, "检查更新失败：" + ex.Message, "检查更新", MessageBoxIcon.Warning); }
            });
        }

        /// <summary>
        /// 版本清单地址。正式走官网；
        /// 设了 ZX_UPDATE_API 环境变量就改从那里读，只给本地回归测试用（改一行代码就能验完整更新链路，
        /// 不用把假版本推到线上让所有用户看到）。
        /// </summary>
        static string ApiUrl()
        {
            string env = Environment.GetEnvironmentVariable("ZX_UPDATE_API");
            return string.IsNullOrWhiteSpace(env) ? API : env;
        }

        static async Task CheckAsync(Form owner, bool manual)
        {
            ShellForm.Trace("update: check manual=" + manual + " api=" + ApiUrl() + " local=" + VER + "/" + CODE);
            string ver = "", url = "", md5 = "";
            long code = 0, size = 0;
            bool force = false;
            var notes = new System.Collections.Generic.List<string>();

            try
            {
                string txt = await Http.GetStringAsync(ApiUrl()).ConfigureAwait(false);
                using (JsonDocument doc = JsonDocument.Parse(txt))
                {
                    JsonElement platforms;
                    if (!doc.RootElement.TryGetProperty("platforms", out platforms)) return;
                    JsonElement ch;
                    if (!platforms.TryGetProperty(CHANNEL, out ch)) return;

                    JsonElement e;
                    if (ch.TryGetProperty("version", out e)) ver = e.GetString() ?? "";
                    if (ch.TryGetProperty("code", out e) && e.TryGetInt64(out long cv)) code = cv;
                    if (ch.TryGetProperty("url", out e)) url = e.GetString() ?? "";
                    if (ch.TryGetProperty("md5", out e)) md5 = e.GetString() ?? "";
                    if (ch.TryGetProperty("size", out e) && e.TryGetInt64(out long sv)) size = sv;
                    if (ch.TryGetProperty("force", out e) && e.ValueKind == JsonValueKind.True) force = true;
                    JsonElement arr;
                    if (ch.TryGetProperty("notes", out arr) && arr.ValueKind == JsonValueKind.Array)
                    {
                        foreach (JsonElement it in arr.EnumerateArray())
                        {
                            string s = it.ValueKind == JsonValueKind.String ? (it.GetString() ?? "").Trim() : "";
                            if (s.Length > 0) notes.Add(s);
                        }
                    }
                }
            }
            catch (Exception ex)
            {
                ShellForm.Trace("update: fetch failed " + ex.Message);
                if (manual) Msg(owner, "连不上版本服务器：" + ex.Message, "检查更新", MessageBoxIcon.Warning);
                return;
            }

            ShellForm.Trace("update: server=" + ver + "/" + code + " notes=" + notes.Count);
            if (code <= CODE)
            {
                ShellForm.Trace("update: up to date");
                if (manual) Msg(owner, "已是最新版本 v" + VER, "检查更新", MessageBoxIcon.Information);
                return;
            }
            if (string.IsNullOrEmpty(url))
            {
                if (manual) Msg(owner, "版本信息缺下载地址，请到官网手动下载。", "检查更新", MessageBoxIcon.Warning);
                return;
            }

            // 更新内容直接摆进弹窗，用户不用再去官网翻更新日志
            var sbAsk = new System.Text.StringBuilder();
            sbAsk.Append("发现新版本 v").Append(ver).Append("（当前 v").Append(VER).Append("）\n\n");
            if (notes.Count > 0)
            {
                sbAsk.Append("本次更新：\n");
                int shown = Math.Min(notes.Count, 8);
                for (int i = 0; i < shown; i++) sbAsk.Append("· ").Append(notes[i]).Append('\n');
                if (notes.Count > shown) sbAsk.Append("· 等共 ").Append(notes.Count).Append(" 项\n");
                sbAsk.Append('\n');
            }
            sbAsk.Append("体积 ").Append(Mb(size)).Append(" MB");
            if (force) sbAsk.Append("\n\n这是必须更新的版本，旧版将无法继续使用。");
            sbAsk.Append("\n\n是否现在下载并自动安装？");
            string ask = sbAsk.ToString();
            DialogResult r = YesNo(owner, ask, "发现新版本");
            if (r != DialogResult.Yes) return;

            await DownloadAndApplyAsync(owner, url, md5, size, ver).ConfigureAwait(false);
        }

        static async Task DownloadAndApplyAsync(Form owner, string url, string expectMd5, long size, string ver)
        {
            string appDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
            string work = Path.Combine(Path.GetTempPath(), "zaixia-upd-" + DateTime.Now.Ticks);
            Directory.CreateDirectory(work);
            string pkg = Path.Combine(work, "pkg.zip");
            string outDir = Path.Combine(work, "new");

            ProgressForm pf = null;
            owner.BeginInvoke(new Action(() =>
            {
                pf = new ProgressForm("正在下载 v" + ver);
                pf.Show(owner);
            }));

            string got = "";
            try
            {
                using (HttpResponseMessage resp = await Http.GetAsync(url, HttpCompletionOption.ResponseHeadersRead).ConfigureAwait(false))
                {
                    resp.EnsureSuccessStatusCode();
                    long total = resp.Content.Headers.ContentLength ?? size;
                    using (Stream net = await resp.Content.ReadAsStreamAsync().ConfigureAwait(false))
                    using (FileStream fs = new FileStream(pkg, FileMode.Create, FileAccess.Write, FileShare.None, 81920, true))
                    using (MD5 algo = MD5.Create())
                    {
                        byte[] buf = new byte[81920];
                        long done = 0;
                        int n;
                        while ((n = await net.ReadAsync(buf, 0, buf.Length).ConfigureAwait(false)) > 0)
                        {
                            await fs.WriteAsync(buf, 0, n).ConfigureAwait(false);
                            algo.TransformBlock(buf, 0, n, null, 0);
                            done += n;
                            if (pf != null && total > 0)
                            {
                                long d = done, t = total;
                                pf.BeginInvoke(new Action(() => pf.Set((int)(d * 100 / t), d, t)));
                            }
                        }
                        algo.TransformFinalBlock(new byte[0], 0, 0);
                        got = BitConverter.ToString(algo.Hash).Replace("-", "").ToLowerInvariant();
                    }
                }

                if (!string.IsNullOrEmpty(expectMd5) && !string.Equals(got, expectMd5, StringComparison.OrdinalIgnoreCase))
                {
                    TryDelete(work);
                    ClosePf(pf);
                    Msg(owner, "安装包校验不通过，已丢弃。\n\n期望 " + expectMd5 + "\n实际 " + got, "更新失败", MessageBoxIcon.Error);
                    return;
                }

                if (pf != null) pf.BeginInvoke(new Action(() => pf.SetTitle("正在解压")));
                ZipFile.ExtractToDirectory(pkg, outDir, true);
            }
            catch (Exception ex)
            {
                TryDelete(work);
                ClosePf(pf);
                Msg(owner, "下载或解压失败：" + ex.Message + "\n\n可以到官网手动下载。", "更新失败", MessageBoxIcon.Error);
                return;
            }

            // zip 顶层是 Zaixia/，取它作为覆盖源
            string srcDir = outDir;
            string inner = Path.Combine(outDir, "Zaixia");
            if (Directory.Exists(inner)) srcDir = inner;

            string ps1 = Path.Combine(work, "apply.ps1");
            // 拷贝前再清一遍可能残留的进程（壳已退出，但内核可能还没死透），
            // 拷不动就把失败写进 storage\update-fail.log，别静默吞掉——
            // 静默失败的后果就是"装完还是旧版，又提示更新"。
            string logFile = Path.Combine(appDir, "storage", "update-fail.log");
            string runLog = Path.Combine(appDir, "storage", "update.log");
            string qrun = Q(runLog);
            string script =
                "$log = '" + qrun + "'\r\n" +
                "function L($m) { try { Add-Content -LiteralPath $log -Encoding UTF8 -Value ((Get-Date).ToString('HH:mm:ss') + ' ' + $m) } catch {} }\r\n" +
                "L 'apply start'\r\n" +
                "Start-Sleep -Seconds 3\r\n" +
                "$pid0 = " + Process.GetCurrentProcess().Id + "\r\n" +
                "while (Get-Process -Id $pid0 -ErrorAction SilentlyContinue) { Start-Sleep -Milliseconds 700 }\r\n" +
                "L 'shell exited'\r\n" +
                "Start-Sleep -Seconds 2\r\n" +
                "$dir = '" + Q(appDir) + "'\r\n" +
                "Get-Process Zaixia,zaixia-core -ErrorAction SilentlyContinue | Where-Object {\r\n" +
                "  try { $_.Path -and $_.Path.StartsWith($dir, 'OrdinalIgnoreCase') } catch { $false }\r\n" +
                "} | Stop-Process -Force -ErrorAction SilentlyContinue\r\n" +
                "Start-Sleep -Milliseconds 800\r\n" +
                "try {\r\n" +
                "  Copy-Item -LiteralPath '" + Q(srcDir) + "\\*' -Destination $dir -Recurse -Force -ErrorAction Stop\r\n" +
                "  L 'copy ok'\r\n" +
                "} catch {\r\n" +
                "  L ('copy FAIL ' + $_.Exception.Message)\r\n" +
                "  try {\r\n" +
                "    New-Item -ItemType Directory -Force -Path (Join-Path $dir 'storage') | Out-Null\r\n" +
                "    Add-Content -LiteralPath '" + Q(logFile) + "' -Encoding UTF8 -Value ((Get-Date).ToString('s') + ' ' + $_.Exception.Message)\r\n" +
                "  } catch { }\r\n" +
                "}\r\n" +
                "Start-Process -FilePath '" + Q(Path.Combine(appDir, "Zaixia.exe")) + "' -WorkingDirectory $dir\r\n" +
                "L 'restarted'\r\n" +
                "Start-Sleep -Seconds 5\r\n" +
                "Remove-Item -LiteralPath '" + Q(work) + "' -Recurse -Force -ErrorAction SilentlyContinue\r\n" +
                "L 'done'\r\n";

            try
            {
                File.WriteAllText(ps1, script, new UTF8Encoding(true));
                ProcessStartInfo psi = new ProcessStartInfo("powershell.exe",
                    "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"" + ps1 + "\"");
                psi.UseShellExecute = false;
                psi.CreateNoWindow = true;
                Process.Start(psi);
            }
            catch (Exception ex)
            {
                TryDelete(work);
                ClosePf(pf);
                Msg(owner, "无法启动更新进程：" + ex.Message, "更新失败", MessageBoxIcon.Error);
                return;
            }

            ClosePf(pf);
            owner.BeginInvoke(new Action(() =>
            {
                Msg(owner, "已下载并校验通过，程序即将关闭完成替换。\n替换完成后会自动重新打开。", "更新就绪", MessageBoxIcon.Information);
                if (owner is ShellForm sf) sf.ExitForUpdate();
                else Application.Exit();
            }));
        }

        // 临时目录里可能还有被占用的句柄，删不掉就留给系统清理
        static void TryDelete(string dir)
        {
            try { if (Directory.Exists(dir)) Directory.Delete(dir, true); } catch { }
        }

        static void ClosePf(ProgressForm pf)
        {
            if (pf == null) return;
            try { pf.BeginInvoke(new Action(() => pf.Close())); } catch { }
        }

        static string Q(string p) { return (p ?? "").Replace("'", "''"); }

        static string Mb(long n) { return (n / 1024.0 / 1024.0).ToString("0.0"); }

        static void Msg(Form owner, string text, string title, MessageBoxIcon icon)
        {
            try
            {
                if (owner == null || owner.IsDisposed) return;
                owner.BeginInvoke(new Action(() => MessageBox.Show(owner, text, title, MessageBoxButtons.OK, icon)));
            }
            catch { }
        }

        static DialogResult YesNo(Form owner, string text, string title)
        {
            if (owner == null || owner.IsDisposed) return DialogResult.No;
            object box = owner.Invoke(new Func<DialogResult>(() =>
                MessageBox.Show(owner, text, title, MessageBoxButtons.YesNo, MessageBoxIcon.Question)));
            return box is DialogResult ? (DialogResult)box : DialogResult.No;
        }

        sealed class ProgressForm : Form
        {
            readonly Label _tip;
            readonly Label _num;
            readonly ProgressBar _bar;

            public ProgressForm(string title)
            {
                Text = "在下 更新";
                FormBorderStyle = FormBorderStyle.FixedDialog;
                StartPosition = FormStartPosition.CenterParent;
                MaximizeBox = false;
                MinimizeBox = false;
                ControlBox = false;
                ClientSize = new Size(420, 132);
                BackColor = Color.FromArgb(24, 28, 38);
                ForeColor = Color.FromArgb(220, 226, 238);

                _tip = new Label
                {
                    Text = title,
                    AutoSize = false,
                    Bounds = new Rectangle(22, 20, 376, 22),
                    Font = new Font("Microsoft YaHei UI", 10f, FontStyle.Bold),
                    ForeColor = Color.FromArgb(235, 240, 250),
                };
                _bar = new ProgressBar
                {
                    Bounds = new Rectangle(24, 52, 372, 10),
                    Minimum = 0,
                    Maximum = 100,
                    Style = ProgressBarStyle.Continuous,
                };
                _num = new Label
                {
                    Text = "准备中…",
                    AutoSize = false,
                    Bounds = new Rectangle(22, 76, 376, 20),
                    Font = new Font("Microsoft YaHei UI", 9f),
                    ForeColor = Color.FromArgb(150, 160, 180),
                };
                Controls.Add(_tip);
                Controls.Add(_bar);
                Controls.Add(_num);
            }

            public void SetTitle(string t) { _tip.Text = t; }

            public void Set(int pct, long done, long total)
            {
                if (pct < 0) pct = 0;
                if (pct > 100) pct = 100;
                _bar.Value = pct;
                _num.Text = (done / 1024.0 / 1024.0).ToString("0.0") + " MB / "
                          + (total / 1024.0 / 1024.0).ToString("0.0") + " MB   " + pct + "%";
            }
        }
    }
}
