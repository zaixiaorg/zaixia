// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌‌​​‌‌​‌‌‌‌​‌‌​​‌​​​‌​​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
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
 * 在线影视搜索客户端。
 *
 * 和 SearchApi 走同一套约定：只请求本站接口，绝不直连采集站。
 * 原因很实在——采集站对国内宽带基本超时，对香港机房才通，
 * 手机直连的结果就是"一直在转圈"。
 *
 * 序号机制同 SearchApi：连续改词时旧结果直接失效，不会盖掉新结果。
 *
 * 作者：Holin
 */
public final class VodApi {

    private static final String ENDPOINT = "https://www.zaixia.org/api/vod.php";
    private static final Handler UI = new Handler(Looper.getMainLooper());
    private static final AtomicInteger SEQ = new AtomicInteger(0);

    public interface Cb {
        void onOk(Result r);

        void onErr(String msg);
    }

    public static final class Result {
        public final List<VodItem> items = new ArrayList<>();
        public double elapsed = 0;
        public int total = 0;
        /** 这次请求里活着几个采集源 / 一共几个 */
        public int srcOk = 0;
        public int srcAll = 0;
    }

    private VodApi() {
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
                    if (SEQ.get() == seq) cb.onErr(m == null || m.isEmpty() ? "在线片库连不上，请检查网络" : m);
                });
            }
        }, "zaixia-vod").start();
    }

    public static void cancel() {
        SEQ.incrementAndGet();
    }

    private static Result doSearch(String q, int limit) throws Exception {
        String url = ENDPOINT + "?q=" + URLEncoder.encode(q, "UTF-8") + "&limit=" + limit;
        HttpURLConnection c = (HttpURLConnection) new URL(url).openConnection();
        c.setConnectTimeout(8000);
        // 影视接口要并发拉 14 个采集源，比磁力搜索慢，读超时必须放宽
        c.setReadTimeout(20000);
        c.setRequestProperty("User-Agent", "Zaixia/1.2 (Android)");
        c.setRequestProperty("Accept", "application/json");
        try {
            int code = c.getResponseCode();
            if (code == 429) throw new Exception("搜得太快了，歇一秒再试");
            if (code != 200) throw new Exception("在线片库暂时不可用（" + code + "）");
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
        if (j.optInt("code", -1) != 0) throw new Exception(j.optString("msg", "在线片库返回异常"));

        Result r = new Result();
        r.total = j.optInt("total", 0);
        r.elapsed = j.optDouble("elapsed", 0);

        JSONArray src = j.optJSONArray("sources");
        if (src != null) {
            for (int i = 0; i < src.length(); i++) {
                JSONObject s = src.optJSONObject(i);
                if (s == null) continue;
                r.srcAll++;
                if (s.optBoolean("ok", false)) r.srcOk++;
            }
        }

        JSONArray arr = j.optJSONArray("items");
        if (arr != null) {
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o == null) continue;
                VodItem it = new VodItem();
                it.name = o.optString("name", "").trim();
                it.source = o.optString("source", "");
                it.via = o.optString("via", "title");
                it.year = o.optString("year", "").trim();
                it.area = o.optString("area", "").trim();
                it.type = o.optString("type", "").trim();
                it.remarks = o.optString("remarks", "").trim();
                it.cover = o.optString("cover", "").trim();
                it.play = o.optString("play", "").trim();
                it.actor = o.optString("actor", "").trim();
                it.updated = o.optLong("updated", 0);
                // 没有播放地址的一律不进列表：能看见却点不动，比不显示更伤
                if (it.name.isEmpty() || it.play.isEmpty()) continue;
                r.items.add(it);
            }
        }
        return r;
    }
}
