// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌​​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.os.Handler;
import android.os.Looper;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.ArrayList;
import java.util.List;

/**
 * 资源库客户端。
 *
 * 和 SearchApi 的区别：这里拿的是"站点目录"（后台巡检过的活站点），不是种子。
 * 一个请求几百 KB，进程内缓存 30 分钟，切来切去不重复拉。
 *
 * 作者：Holin
 */
public final class NavApi {

    private static final String ENDPOINT = "https://www.zaixia.org/api/nav.php?limit=500";
    private static final long TTL = 30L * 60L * 1000L;
    private static final Handler UI = new Handler(Looper.getMainLooper());

    private static List<NavItem> cache = null;
    private static long cacheAt = 0L;

    public interface Cb {
        void onOk(List<NavItem> list);

        void onErr(String msg);
    }

    private NavApi() {
    }

    /** 有缓存直接用，网络失败但有旧数据也照旧展示（资源库不该因为一次断网变空白） */
    public static void load(boolean force, Cb cb) {
        if (!force && cache != null && System.currentTimeMillis() - cacheAt < TTL) {
            final List<NavItem> hit = cache;
            UI.post(() -> cb.onOk(hit));
            return;
        }
        new Thread(() -> {
            try {
                List<NavItem> list = fetch();
                if (!list.isEmpty()) {
                    cache = list;
                    cacheAt = System.currentTimeMillis();
                }
                final List<NavItem> out = list.isEmpty() && cache != null ? cache : list;
                UI.post(() -> {
                    if (out.isEmpty()) cb.onErr("资源库是空的，稍后再试");
                    else cb.onOk(out);
                });
            } catch (Exception e) {
                if (cache != null) {
                    final List<NavItem> old = cache;
                    UI.post(() -> cb.onOk(old));
                } else {
                    UI.post(() -> cb.onErr(e.getMessage() == null ? "网络异常" : e.getMessage()));
                }
            }
        }).start();
    }

    private static List<NavItem> fetch() throws Exception {
        HttpURLConnection c = (HttpURLConnection) new URL(ENDPOINT).openConnection();
        List<NavItem> out = new ArrayList<>();
        try {
            c.setConnectTimeout(6000);
            c.setReadTimeout(12000);
            c.setRequestMethod("GET");
            c.setUseCaches(false);
            c.setRequestProperty("Accept", "application/json");
            c.setRequestProperty("User-Agent", "Zaixia-Android/" + com.holin.zaixia.BuildConfig.VERSION_NAME);
            if (c.getResponseCode() != 200) throw new Exception("服务返回 " + c.getResponseCode());
            String text = readAll(c.getInputStream());
            JSONObject root = new JSONObject(text);
            JSONArray arr = root.optJSONArray("list");
            if (arr == null) return out;
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o == null) continue;
                NavItem it = new NavItem();
                it.cat = o.optString("cat", "");
                it.name = o.optString("name", "");
                it.url = o.optString("url", "");
                it.des = o.optString("des", "");
                it.icon = o.optString("icon", "");
                it.tag = o.optString("tag", "other");
                it.qurl = o.optString("qurl", "");
                if (it.name.isEmpty() || !it.url.startsWith("http")) continue;
                out.add(it);
            }
            return out;
        } finally {
            c.disconnect();
        }
    }

    private static String readAll(InputStream in) throws Exception {
        try (InputStream src = in; ByteArrayOutputStream bos = new ByteArrayOutputStream()) {
            byte[] buf = new byte[8192];
            int n;
            while ((n = src.read(buf)) > 0) bos.write(buf, 0, n);
            return bos.toString("UTF-8");
        }
    }
}
