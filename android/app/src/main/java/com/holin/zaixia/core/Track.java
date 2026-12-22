// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌​​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.net.ConnectivityManager;
import android.net.NetworkCapabilities;
import android.net.Uri;
import android.os.Build;
import android.util.DisplayMetrics;
import android.util.Log;

import com.holin.zaixia.BuildConfig;
import com.holin.zaixia.MainActivity;
import com.holin.zaixia.R;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * 使用统计与官方消息。
 *
 * 收什么、不收什么，这里写死：
 *   收：随机设备号、机型、系统版本、App 版本、屏幕分辨率、语言、网络类型；
 *       以及启动 / 搜索词 / 建任务 / 播放标题 / 崩溃栈首帧这五类行为。
 *   不收：通讯录、短信、通话记录、相册、麦克风、摄像头、任何位置信息、
 *         IMEI / MAC / 安卓 ID / 手机号。这些字段服务端也没有对应的列，多传会被丢弃。
 *
 * 三条约定的工程细节：
 *   1. 全程子线程，超时 4 秒，失败静默丢弃——统计绝不能拖慢下载。
 *   2. 事件先进内存队列，1.2 秒内的连续操作合并成一次请求（用户连搜三个词只发一次）。
 *   3. 用户在「我的 → 使用统计」里可以一键关掉，关掉后连请求都不发。
 *
 * 作者：Holin
 */
public final class Track {

    private static final String TAG = "ZaixiaTrack";
    private static final String ENDPOINT = "https://www.zaixia.org/api/track.php";
    private static final String SP = "zx_track";
    private static final String CH_PUSH = "zaixia_push";

    private static Context app;
    private static String did = "";
    private static volatile boolean enabled = true;

    private static final Object LOCK = new Object();
    private static final List<String[]> QUEUE = new ArrayList<>();
    private static final AtomicBoolean POSTING = new AtomicBoolean(false);

    private static final ExecutorService IO = Executors.newSingleThreadExecutor(r -> {
        Thread t = new Thread(r, "zaixia-track");
        t.setDaemon(true);
        t.setPriority(Thread.MIN_PRIORITY);
        return t;
    });

    private Track() {
    }

    // ------------------------------------------------------------------ 生命周期

    /** Application.onCreate 调用。只读本地存储，不联网。 */
    public static void init(Context c) {
        if (c == null) return;
        try {
            app = c.getApplicationContext();
            SharedPreferences sp = app.getSharedPreferences(SP, Context.MODE_PRIVATE);
            String d = sp.getString("did", "");
            if (d == null || d.length() < 8) {
                // 随机 UUID，跟手机号、账号、设备硬件标识全部无关，卸载重装即换新
                d = UUID.randomUUID().toString().replace("-", "");
                sp.edit().putString("did", d).apply();
            }
            did = d;
            enabled = sp.getBoolean("on", true);
        } catch (Throwable t) {
            Log.w(TAG, "init 失败 " + t);
        }
    }

    public static boolean isOn() {
        return enabled;
    }

    /** 用户关闭/开启统计。关闭时清空待发队列，不发任何东西。 */
    public static void setOn(boolean on) {
        enabled = on;
        try {
            if (app != null) {
                app.getSharedPreferences(SP, Context.MODE_PRIVATE).edit().putBoolean("on", on).apply();
            }
        } catch (Throwable ignored) {
        }
        if (!on) {
            synchronized (LOCK) {
                QUEUE.clear();
            }
        }
    }

    // ------------------------------------------------------------------ 埋点入口

    public static void launch() {
        post("launch", "", "");
    }

    public static void search(String q) {
        if (q == null) return;
        String s = q.trim();
        if (s.isEmpty()) return;
        post("search", cut(s, 40), "");
    }

    /** kind：magnet / ed2k / http / ftp / other */
    public static void down(String kind) {
        post("down", cut(kind == null ? "" : kind, 16), "");
    }

    public static void play(String title) {
        post("play", cut(title == null ? "" : title, 60), "");
    }

    public static void pushOpen(String id) {
        post("push_open", cut(id == null ? "" : id, 24), "");
    }

    /** 30 分钟一次，只更新台账在线时间，不写事件表。 */
    public static void heartbeat() {
        if (app == null || !enabled) return;
        IO.execute(() -> flush(true, true));
    }

    /**
     * 崩溃上报。进程马上就要被系统杀掉，所以走同步：另起线程发，最多等 1.6 秒。
     * 只带栈首帧，堆栈全文留在本地日志里，服务端字段就 120 字符。
     */
    public static void crash(Throwable e) {
        if (app == null || !enabled || e == null) return;
        try {
            String head = e.getClass().getSimpleName();
            StackTraceElement[] st = e.getStackTrace();
            String frame = "";
            for (StackTraceElement s : st) {
                if (s.getClassName().startsWith("com.holin.zaixia")) {
                    frame = s.getFileName() + ":" + s.getLineNumber() + " " + s.getMethodName();
                    break;
                }
            }
            synchronized (LOCK) {
                QUEUE.add(new String[]{"crash", cut(head, 60), cut(frame, 110)});
            }
        } catch (Throwable ignored) {
        }
        try {
            Thread t = new Thread(() -> flush(true, false), "zaixia-track-crash");
            t.setDaemon(true);
            t.start();
            t.join(1600);
        } catch (Throwable ignored) {
        }
    }

    // ------------------------------------------------------------------ 发送

    private static void post(String t, String a, String b) {
        if (app == null || !enabled || did.isEmpty()) return;
        synchronized (LOCK) {
            if (QUEUE.size() >= 80) QUEUE.remove(0);   // 断网久了不无限堆
            QUEUE.add(new String[]{t, a, b});
        }
        IO.execute(() -> {
            try {
                Thread.sleep(1200);   // 合并 1.2 秒内的连续操作
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                return;
            }
            flush(false, false);
        });
    }

    private static void flush(boolean force, boolean heartbeatOnly) {
        if (app == null || did.isEmpty() || !enabled) return;
        if (!POSTING.compareAndSet(false, true)) return;

        List<String[]> batch = new ArrayList<>();
        try {
            if (!heartbeatOnly) {
                synchronized (LOCK) {
                    batch.addAll(QUEUE);
                    QUEUE.clear();
                }
            }
            if (batch.isEmpty() && !force) return;

            JSONObject body = meta();
            JSONArray ev = new JSONArray();
            for (String[] e : batch) {
                JSONObject o = new JSONObject();
                o.put("t", e[0]);
                if (!e[1].isEmpty()) o.put("a", e[1]);
                if (!e[2].isEmpty()) o.put("b", e[2]);
                ev.put(o);
            }
            body.put("ev", ev);
            // 没有通知权限就别拉推送：服务端一取就记为已投递，白拉一次等于永久丢掉这条
            if (!canNotify()) body.put("nopush", 1);

            byte[] raw = body.toString().getBytes(StandardCharsets.UTF_8);
            HttpURLConnection c = null;
            try {
                c = (HttpURLConnection) new URL(ENDPOINT).openConnection();
                c.setConnectTimeout(4000);
                c.setReadTimeout(6000);
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/json; charset=utf-8");
                c.setRequestProperty("User-Agent", "Zaixia/" + BuildConfig.VERSION_NAME);
                try (OutputStream os = c.getOutputStream()) {
                    os.write(raw);
                }
                if (c.getResponseCode() != 200) return;
                String text = readAll(c.getInputStream());
                if (text.isEmpty()) return;
                JSONObject r = new JSONObject(text);
                notifyPush(r.optJSONArray("push"));
            } finally {
                if (c != null) c.disconnect();
            }
        } catch (Throwable t) {
            Log.w(TAG, "上报失败 " + t);
        } finally {
            POSTING.set(false);
            boolean again;
            synchronized (LOCK) {
                again = !QUEUE.isEmpty();
            }
            if (again && enabled) {
                IO.execute(() -> flush(false, false));
            }
        }
    }

    private static JSONObject meta() throws Exception {
        JSONObject m = new JSONObject();
        m.put("did", did);
        m.put("pf", "android");
        String brand = (Build.MANUFACTURER == null ? "" : Build.MANUFACTURER.trim());
        String model = (Build.MODEL == null ? "" : Build.MODEL.trim());
        String full = model.toLowerCase(Locale.US).startsWith(brand.toLowerCase(Locale.US))
                ? model : (brand + " " + model).trim();
        m.put("model", cut(full, 46));
        m.put("os", "Android " + Build.VERSION.RELEASE + "/" + Build.VERSION.SDK_INT);
        m.put("ver", BuildConfig.VERSION_NAME);
        m.put("code", BuildConfig.VERSION_CODE);
        DisplayMetrics dm = app.getResources().getDisplayMetrics();
        m.put("scr", dm.widthPixels + "x" + dm.heightPixels);
        m.put("lang", Locale.getDefault().toLanguageTag());
        m.put("net", net());
        return m;
    }

    private static String net() {
        try {
            ConnectivityManager cm = (ConnectivityManager) app.getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) return "";
            NetworkCapabilities nc = cm.getNetworkCapabilities(cm.getActiveNetwork());
            if (nc == null) return "none";
            if (nc.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)) return "wifi";
            if (nc.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)) return "cell";
            if (nc.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET)) return "eth";
            return "other";
        } catch (Throwable t) {
            return "";
        }
    }

    private static boolean canNotify() {
        if (Build.VERSION.SDK_INT < 33) return true;
        try {
            return app.checkSelfPermission("android.permission.POST_NOTIFICATIONS")
                    == PackageManager.PERMISSION_GRANTED;
        } catch (Throwable t) {
            return false;
        }
    }

    // ------------------------------------------------------------------ 官方消息

    private static void notifyPush(JSONArray arr) {
        if (arr == null || arr.length() == 0) return;
        if (!canNotify()) return;
        try {
            NotificationManager nm = (NotificationManager) app.getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm == null) return;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                NotificationChannel ch = new NotificationChannel(
                        CH_PUSH, "官方消息", NotificationManager.IMPORTANCE_DEFAULT);
                ch.setDescription("版本公告与功能更新提醒");
                nm.createNotificationChannel(ch);
            }
            SharedPreferences sp = app.getSharedPreferences(SP, Context.MODE_PRIVATE);
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o == null) continue;
                int id = o.optInt("id", 0);
                if (id <= 0) continue;
                String key = "p" + id;
                if (sp.getBoolean(key, false)) continue;   // 本地也记一份，绝不重复打扰
                sp.edit().putBoolean(key, true).apply();

                String title = o.optString("title", "在下");
                String body = o.optString("body", "");
                String url = o.optString("url", "");

                Intent it;
                if (url.isEmpty()) {
                    it = new Intent(app, MainActivity.class);
                    it.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP);
                } else {
                    it = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
                    it.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                }
                int flags = Build.VERSION.SDK_INT >= Build.VERSION_CODES.M
                        ? PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT
                        : PendingIntent.FLAG_UPDATE_CURRENT;
                PendingIntent pi = PendingIntent.getActivity(app, 8000 + id, it, flags);

                Notification.Builder b = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O
                        ? new Notification.Builder(app, CH_PUSH)
                        : new Notification.Builder(app);
                b.setContentTitle(title)
                        .setContentText(body)
                        .setSmallIcon(R.mipmap.ic_launcher)
                        .setContentIntent(pi)
                        .setAutoCancel(true)
                        .setShowWhen(true);
                if (!body.isEmpty()) {
                    b.setStyle(new Notification.BigTextStyle().bigText(body));
                }
                nm.notify(9000 + id, b.build());
            }
        } catch (Throwable t) {
            Log.w(TAG, "通知失败 " + t);
        }
    }

    // ------------------------------------------------------------------ 工具

    private static String cut(String s, int max) {
        if (s == null) return "";
        s = s.replace('\n', ' ').replace('\r', ' ').trim();
        return s.length() <= max ? s : s.substring(0, max);
    }

    private static String readAll(InputStream in) {
        if (in == null) return "";
        try (InputStream src = in; ByteArrayOutputStream bos = new ByteArrayOutputStream()) {
            byte[] buf = new byte[4096];
            int n;
            while ((n = src.read(buf)) > 0) bos.write(buf, 0, n);
            return bos.toString("UTF-8");
        } catch (Throwable t) {
            return "";
        }
    }
}
