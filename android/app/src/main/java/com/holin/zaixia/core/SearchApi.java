// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​​‌‌​‌‌​​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​​‌‌​‌‌​‌​​​​‌​​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.os.Handler;
import android.os.Looper;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.atomic.AtomicInteger;

/**
 * 资源搜索客户端。
 *
 * 请求本站 /api/search.php 而不是直连索引站——国内手机网络连不上 apibay/nyaa，
 * 必须由香港服务器代理出口。客户端只认这一个地址。
 *
 * 并发策略：每次搜索自增序号，回调时序号不是最新的就丢弃，
 * 用户连续改关键词时不会出现"旧结果盖掉新结果"。
 *
 * 作者：Holin
 */
public final class SearchApi {

    private static final String ENDPOINT = "https://www.zaixia.org/api/search.php";
    private static final Handler UI = new Handler(Looper.getMainLooper());
    private static final AtomicInteger SEQ = new AtomicInteger(0);

    public interface Cb {
        void onOk(Result r);

        void onErr(String msg);
    }

    public static final class Result {
        public final List<SearchItem> items = new ArrayList<>();
        public final List<String> translated = new ArrayList<>();
        public double elapsed = 0;
        public boolean cached = false;
        public int total = 0;
    }

    private SearchApi() {
    }

    public static void search(String q, int limit, Cb cb) {
        final int seq = SEQ.incrementAndGet();
        final String query = q == null ? "" : q.trim();
        new Thread(() -> {
            try {
                Result r = doSearch(query, limit);
                UI.post(() -> {
                    if (SEQ.get() == seq) cb.onOk(r);
                });
            } catch (Exception e) {
                String m = e.getMessage();
                UI.post(() -> {
                    if (SEQ.get() == seq) cb.onErr(m == null || m.isEmpty() ? "搜索失败，请检查网络" : m);
                });
            }
        }, "zaixia-search").start();
    }

    /** 用户输入变化时调用，让在途请求的结果失效 */
    public static void cancel() {
        SEQ.incrementAndGet();
    }

    private static Result doSearch(String q, int limit) throws Exception {
        String url = ENDPOINT + "?q=" + URLEncoder.encode(q, "UTF-8") + "&limit=" + limit;
        HttpURLConnection c = (HttpURLConnection) new URL(url).openConnection();
        c.setConnectTimeout(8000);
        c.setReadTimeout(15000);
        c.setRequestProperty("User-Agent", "Zaixia/1.1 (Android)");
        c.setRequestProperty("Accept", "application/json");
        try {
            int code = c.getResponseCode();
            if (code != 200) throw new Exception("服务暂时不可用（" + code + "）");
            return parse(read(c.getInputStream()));
        } finally {
            c.disconnect();
        }
    }

    private static String read(InputStream in) throws Exception {
        ByteArrayOutputStream bos = new ByteArrayOutputStream();
        byte[] buf = new byte[8192];
        int n;
        while ((n = in.read(buf)) > 0) bos.write(buf, 0, n);
        in.close();
        return new String(bos.toByteArray(), "UTF-8");
    }

    private static Result parse(String body) throws Exception {
        JSONObject j = new JSONObject(body);
        if (j.optInt("code", -1) != 0) throw new Exception(j.optString("msg", "搜索失败"));

        Result r = new Result();
        r.total = j.optInt("total", 0);
        r.elapsed = j.optDouble("elapsed", 0);
        r.cached = j.optBoolean("cached", false);

        JSONArray tr = j.optJSONArray("translated");
        if (tr != null) {
            for (int i = 0; i < tr.length(); i++) r.translated.add(tr.optString(i));
        }

        JSONArray arr = j.optJSONArray("items");
        if (arr != null) {
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o == null) continue;
                SearchItem it = new SearchItem();
                it.name = o.optString("name", "");
                it.hash = o.optString("hash", "");
                it.magnet = o.optString("magnet", "");
                it.source = o.optString("source", "");
                it.size = o.optLong("size", 0);
                it.seeders = o.optInt("seeders", 0);
                it.leechers = o.optInt("leechers", 0);
                it.files = o.optInt("files", 0);
                it.video = o.optBoolean("video", false);
                if (it.magnet.isEmpty() || it.name.isEmpty()) continue;
                r.items.add(it);
            }
        }
        return r;
    }
}
