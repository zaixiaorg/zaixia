// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌​‌​‌‌‌​​​​​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.util.Log;
import android.util.TypedValue;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AlertDialog;
import androidx.core.content.FileProvider;

import com.holin.zaixia.BuildConfig;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.security.MessageDigest;
import java.util.Locale;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 版本自更新：拉服务器清单 → 比对 code → 下载 → MD5 校验 → 拉起系统安装器。
 *
 * 三个刻意的设计：
 * 1. 比 code（单调整数）不比版本字符串，"1.10.0" 和 "1.9.0" 才不会比错。
 * 2. 校验 MD5 才允许安装。传输链路被劫持或文件被篡改成半个包，直接丢弃。
 * 3. 整个流程失败都能退，静默检查失败绝不打扰用户（车库里的手机没网是常态）。
 *
 * 作者：Holin
 */
public final class Update {

    private static final String TAG = "ZaixiaUpdate";
    /** 版本清单地址，与桌面端、官网共用同一份真源 */
    public static final String ENDPOINT = "https://www.zaixia.org/api/version.json";
    private static final String CHANNEL = "android";
    private static final String SP = "zx_update";
    /** 同一份结果 6 小时内不重复请求，省流量也省服务器 */
    private static final long TTL = 6L * 3600L * 1000L;

    private static final ExecutorService IO = Executors.newCachedThreadPool();
    private static final Handler UI = new Handler(Looper.getMainLooper());

    private Update() {
    }

    public static final class Info {
        /** 服务器有没有给出明确答复（用于区分"已是最新"和"没连上"） */
        public boolean reachable;
        public boolean hasNew;
        public String version = "";
        public int code;
        public String url = "";
        public long size;
        public String md5 = "";
        public String notes = "";
        public boolean force;
        public String error = "";
        public long fetchedAt;

        public String sizeText() {
            if (size <= 0) return "";
            double mb = size / 1048576.0;
            return String.format(Locale.ROOT, "%.1f MB", mb);
        }
    }

    // ---------------------------------------------------------------- 检查

    /**
     * 检查更新。可在任意线程调用（内部阻塞），不要放主线程。
     *
     * @param force true 时忽略 6 小时节流，用户手点就用 true
     */
    public static Info check(Context ctx, boolean force) {
        Info cached = load(ctx);
        if (!force && cached != null && cached.fetchedAt > 0
                && System.currentTimeMillis() - cached.fetchedAt < TTL) {
            return cached;
        }
        Info fresh = fetch();
        if (fresh == null) {
            // 网络失败：有旧结果就用旧结果（仍能提示「有新版本」），没有就标记不可达
            if (cached != null) return cached;
            Info bad = new Info();
            bad.error = "网络不可用";
            return bad;
        }
        fresh.fetchedAt = System.currentTimeMillis();
        save(ctx, fresh);
        Log.i(TAG, "latest=" + fresh.version + " code=" + fresh.code + " hasNew=" + fresh.hasNew);
        return fresh;
    }

    private static Info fetch() {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(ENDPOINT).openConnection();
            c.setConnectTimeout(4000);
            c.setReadTimeout(6000);
            c.setRequestMethod("GET");
            c.setUseCaches(false);
            c.setRequestProperty("Accept", "application/json");
            c.setRequestProperty("User-Agent", "Zaixia-Android/" + BuildConfig.VERSION_NAME);
            if (c.getResponseCode() != 200) return null;
            String text = readAll(c.getInputStream());
            JSONObject root = new JSONObject(text);
            JSONObject platforms = root.optJSONObject("platforms");
            if (platforms == null) return null;
            JSONObject o = platforms.optJSONObject(CHANNEL);
            if (o == null) return null;

            Info i = new Info();
            i.reachable = true;
            i.version = o.optString("version", "");
            i.code = o.optInt("code", 0);
            i.url = o.optString("url", "");
            i.size = o.optLong("size", 0);
            i.md5 = o.optString("md5", "").toLowerCase(Locale.ROOT);
            i.force = o.optBoolean("force", false);
            StringBuilder sb = new StringBuilder();
            JSONArray notes = o.optJSONArray("notes");
            if (notes != null) {
                for (int k = 0; k < notes.length(); k++) {
                    String s = notes.optString(k, "");
                    if (!s.isEmpty()) {
                        if (sb.length() > 0) sb.append('\n');
                        sb.append("· ").append(s);
                    }
                }
            }
            i.notes = sb.toString();
            i.hasNew = i.code > BuildConfig.VERSION_CODE && !i.url.isEmpty();
            return i;
        } catch (Exception e) {
            Log.w(TAG, "检查更新失败：" + e.getMessage());
            return null;
        } finally {
            if (c != null) c.disconnect();
        }
    }

    // ---------------------------------------------------------------- 缓存

    private static SharedPreferences sp(Context ctx) {
        return ctx.getSharedPreferences(SP, Context.MODE_PRIVATE);
    }

    private static void save(Context ctx, Info i) {
        sp(ctx).edit()
                .putBoolean("reachable", i.reachable)
                .putBoolean("hasNew", i.hasNew)
                .putString("version", i.version)
                .putInt("code", i.code)
                .putString("url", i.url)
                .putLong("size", i.size)
                .putString("md5", i.md5)
                .putString("notes", i.notes)
                .putBoolean("force", i.force)
                .putLong("at", i.fetchedAt)
                .apply();
    }

    private static Info load(Context ctx) {
        SharedPreferences p = sp(ctx);
        if (!p.contains("at")) return null;
        Info i = new Info();
        i.reachable = p.getBoolean("reachable", false);
        i.hasNew = p.getBoolean("hasNew", false);
        i.version = p.getString("version", "");
        i.code = p.getInt("code", 0);
        i.url = p.getString("url", "");
        i.size = p.getLong("size", 0);
        i.md5 = p.getString("md5", "");
        i.notes = p.getString("notes", "");
        i.force = p.getBoolean("force", false);
        i.fetchedAt = p.getLong("at", 0);
        return i;
    }

    /** 上次检查到的新版本还在不在（用于「我的」页红点，不触发网络） */
    public static boolean pendingNew(Context ctx) {
        Info i = load(ctx);
        return i != null && i.hasNew && i.code > BuildConfig.VERSION_CODE;
    }

    /** 只读上次结果，绝不联网。用于页面刷新红字。 */
    public static Info cached(Context ctx) {
        return load(ctx);
    }

    /** 同一个新版本只自动弹一次提示，避免每次冷启动都骚扰 */
    public static boolean shouldPrompt(Context ctx, int code) {
        return sp(ctx).getInt("prompted", 0) < code;
    }

    public static void markPrompted(Context ctx, int code) {
        sp(ctx).edit().putInt("prompted", code).apply();
    }

    // ---------------------------------------------------------------- 下载安装

    /** 被「未知来源」权限拦下、等用户授权后要继续下载的那次更新 */
    private static volatile Info pendingPerm;

    /**
     * 从「允许安装未知应用」页面返回时调用。权限已给就自动接着下载，
     * 省掉「返回后再点一次更新」这种反人类的第二步。
     */
    public static void resumePending(Activity act) {
        final Info i = pendingPerm;
        if (i == null || act == null) return;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            boolean ok;
            try {
                ok = act.getPackageManager().canRequestPackageInstalls();
            } catch (Exception e) {
                ok = true;
            }
            if (!ok) return;
        }
        pendingPerm = null;
        downloadAndInstall(act, i);
    }

    /** 下载并拉起系统安装器。只能在 Activity 里调（要弹对话框）。 */
    public static void downloadAndInstall(final Activity act, final Info info) {
        if (info == null || info.url == null || info.url.isEmpty()) {
            toast(act, "缺少下载地址");
            return;
        }
        // Android 8.0 起安装未知来源应用是「按应用授权」，先引导开权限，回来后自动续上
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            boolean allowed;
            try {
                allowed = act.getPackageManager().canRequestPackageInstalls();
            } catch (Exception e) {
                allowed = true;
            }
            if (!allowed) {
                pendingPerm = info;
                try {
                    Intent it = new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                            Uri.parse("package:" + act.getPackageName()));
                    act.startActivity(it);
                    toast(act, "请允许「在下」安装应用，返回后会自动开始下载");
                } catch (Exception e) {
                    toast(act, "请在系统设置里允许安装未知来源应用");
                }
                return;
            }
        }
        pendingPerm = null;

        final File apk = new File(act.getCacheDir(), "zaixia-update.apk");
        if (apk.exists() && !apk.delete()) {
            Log.w(TAG, "旧安装包删不掉，继续覆盖");
        }

        final ProgressBar bar = new ProgressBar(act, null, android.R.attr.progressBarStyleHorizontal);
        bar.setMax(1000);
        bar.setProgress(0);
        final TextView label = new TextView(act);
        label.setText("0%");
        label.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        label.setPadding(0, dp(act, 8), 0, 0);

        LinearLayout box = new LinearLayout(act);
        box.setOrientation(LinearLayout.VERTICAL);
        int pad = dp(act, 20);
        box.setPadding(pad, dp(act, 6), pad, 0);
        box.addView(bar);
        box.addView(label);

        // 点「取消」要真的停下：只 dismiss 对话框的话，后台线程会把包装完再弹安装器
        final java.util.concurrent.atomic.AtomicBoolean cancel =
                new java.util.concurrent.atomic.AtomicBoolean(false);

        final AlertDialog dlg = new AlertDialog.Builder(act)
                .setTitle("正在下载 v" + (info.version.isEmpty() ? "新版本" : info.version))
                .setView(box)
                .setCancelable(false)
                .setNegativeButton("取消", (d, w) -> {
                    cancel.set(true);
                    d.dismiss();
                })
                .create();
        dlg.show();

        IO.execute(() -> {
            HttpURLConnection c = null;
            try {
                c = (HttpURLConnection) new URL(info.url).openConnection();
                c.setConnectTimeout(8000);
                c.setReadTimeout(30000);
                c.setRequestMethod("GET");
                c.setInstanceFollowRedirects(true);
                c.setRequestProperty("User-Agent", "Zaixia-Android/" + BuildConfig.VERSION_NAME);
                int status = c.getResponseCode();
                if (status != 200) throw new RuntimeException("HTTP " + status);
                long total = c.getContentLength();  // 服务器没给就是 -1

                MessageDigest md = MessageDigest.getInstance("MD5");
                long done = 0;
                int lastPct = -1;
                try (InputStream in = c.getInputStream();
                     FileOutputStream out = new FileOutputStream(apk)) {
                    byte[] buf = new byte[1 << 16];
                    int n;
                    while ((n = in.read(buf)) > 0) {
                        if (cancel.get()) break;
                        out.write(buf, 0, n);
                        md.update(buf, 0, n);
                        done += n;
                        final long cur = done;
                        final long tot = total;
                        if (tot > 0) {
                            final int pct = (int) (cur * 100 / tot);
                            if (pct != lastPct) {
                                lastPct = pct;
                                UI.post(() -> {
                                    bar.setProgress(pct * 10);
                                    label.setText(pct + "%　" + human(cur) + " / " + human(tot));
                                });
                            }
                        } else {
                            UI.post(() -> label.setText("已下载 " + human(cur)));
                        }
                    }
                }

                if (cancel.get()) {
                    apk.delete();
                    UI.post(dlg::dismiss);
                    Log.i(TAG, "用户取消下载，已丢弃半包");
                    return;
                }

                String actual = hex(md.digest());
                if (!info.md5.isEmpty() && !info.md5.equalsIgnoreCase(actual)) {
                    apk.delete();
                    UI.post(() -> {
                        dlg.dismiss();
                        toast(act, "安装包校验不通过，已丢弃。请到官网重新下载");
                    });
                    Log.e(TAG, "MD5 不匹配 expected=" + info.md5 + " actual=" + actual);
                    return;
                }

                UI.post(() -> {
                    dlg.dismiss();
                    try {
                        launchInstall(act, apk);
                    } catch (Exception e) {
                        toast(act, "无法拉起安装器：" + e.getMessage());
                    }
                });
            } catch (Exception e) {
                apk.delete();
                UI.post(() -> {
                    dlg.dismiss();
                    toast(act, "下载失败：" + e.getMessage());
                });
                Log.e(TAG, "下载失败", e);
            } finally {
                if (c != null) c.disconnect();
            }
        });
    }

    /** 兜底：直接丢给浏览器下载（权限被 ROM 拦住时的退路） */
    public static void openInBrowser(Activity act, Info info) {
        try {
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse(info.url));
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            act.startActivity(i);
        } catch (Exception e) {
            toast(act, "没有可用的浏览器");
        }
    }

    private static void launchInstall(Activity act, File apk) {
        Uri uri = FileProvider.getUriForFile(act, act.getPackageName() + ".fileprovider", apk);
        Intent i = new Intent(Intent.ACTION_VIEW);
        i.setDataAndType(uri, "application/vnd.android.package-archive");
        i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
        act.startActivity(i);
    }

    // ---------------------------------------------------------------- 小工具

    private static String readAll(InputStream in) throws Exception {
        if (in == null) return "";
        try (InputStream src = in; ByteArrayOutputStream bos = new ByteArrayOutputStream()) {
            byte[] buf = new byte[8192];
            int n;
            while ((n = src.read(buf)) > 0) bos.write(buf, 0, n);
            return bos.toString("UTF-8");
        }
    }

    private static String hex(byte[] bs) {
        StringBuilder sb = new StringBuilder(bs.length * 2);
        for (byte b : bs) sb.append(String.format(Locale.ROOT, "%02x", b));
        return sb.toString();
    }

    private static String human(long b) {
        if (b < 1024) return b + " B";
        if (b < 1048576) return String.format(Locale.ROOT, "%.0f KB", b / 1024.0);
        return String.format(Locale.ROOT, "%.1f MB", b / 1048576.0);
    }

    private static int dp(Context ctx, int v) {
        return (int) (v * ctx.getResources().getDisplayMetrics().density + 0.5f);
    }

    private static void toast(Context ctx, String s) {
        try {
            Toast.makeText(ctx, s, Toast.LENGTH_SHORT).show();
        } catch (Exception ignored) {
        }
    }
}
