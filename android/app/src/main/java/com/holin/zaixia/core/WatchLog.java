// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌‌‌​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​​‌‌​‌‌​‌​​​​‌​​‌‌​​​‌‌​‌‌‌‌​‌‌​​‌‌‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/**
 * 最近观看记录（作者：Holin）。
 *
 * 为什么要有它：在线即看是"点开就走"的路径，用户看到一半退出，
 * 下次回来搜同一个片得重新点、重新拖进度。手机端最伤的就是这种断点。
 *
 * 存储用 SharedPreferences + JSON字符串，不上数据库：
 * 记录上限 12 条，一条几百字节，SQLite 的建表与事务成本换不来任何收益。
 *
 * 去重键是「片名」（2026-12 改）：同一部片在不同采集站的地址不一样，
 * 但用户眼里它就是同一部片。以前按 url 去重，换一个源再看，列表里就多出一张
 * 一模一样的海报（一个 00:38、一个未开始），看着像 bug。现在同名合并成一条，
 * 地址用最后打开的那个，进度取更靠后的那个。
 *
 * 作者：Holin
 */
public final class WatchLog {

    private static final String SP_NAME = "zx_watch";
    private static final String K_LIST = "recent";
    private static final int MAX = 12;

    public static final class Item {
        public String title = "";
        public String url = "";
        public String source = "";
        public String cover = "";
        public long pos = 0;
        public long dur = 0;
        public long at = 0;
        public boolean online = false;
        /** 还没试过的备选源，被撤链时跟着换 */
        public String[] alts = new String[0];

        public int pct() {
            if (dur <= 0) return 0;
            long p = pos * 100 / dur;
            return (int) Math.max(0, Math.min(100, p));
        }

        public boolean finished() {
            return dur > 0 && pct() >= 98;
        }

        /** 列表右下角那行：看完的标"已看完"，没时长的标"未开始"，别的给进度 */
        public String progressText() {
            if (finished()) return "已看完";
            if (dur <= 0) return pos > 0 ? "看了 " + fmt(pos) : "未开始";
            return fmt(pos) + " / " + fmt(dur);
        }

        public static String fmt(long ms) {
            long t = Math.max(0, ms) / 1000;
            long h = t / 3600;
            long m = (t % 3600) / 60;
            long s = t % 60;
            if (h > 0) return String.format(Locale.US, "%d:%02d:%02d", h, m, s);
            return String.format(Locale.US, "%02d:%02d", m, s);
        }
    }

    private WatchLog() {
    }

    public static List<Item> list(Context c) {
        List<Item> out = new ArrayList<>();
        if (c == null) return out;
        String raw = sp(c).getString(K_LIST, "");
        if (raw == null || raw.isEmpty()) return out;
        try {
            JSONArray arr = new JSONArray(raw);
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o == null) continue;
                Item it = new Item();
                it.title = o.optString("title", "");
                it.url = o.optString("url", "");
                it.source = o.optString("source", "");
                it.cover = o.optString("cover", "");
                it.pos = o.optLong("pos", 0);
                it.dur = o.optLong("dur", 0);
                it.at = o.optLong("at", 0);
                it.online = o.optBoolean("online", false);
                JSONArray ar = o.optJSONArray("alts");
                if (ar != null && ar.length() > 0) {
                    it.alts = new String[ar.length()];
                    for (int k = 0; k < ar.length(); k++) it.alts[k] = ar.optString(k, "");
                }
                if (it.url.isEmpty()) continue;
                // 老版本按 url 去重，存的可能是同一部片的重复条目：读的时候顺手去重
                boolean dup = false;
                for (Item e : out) {
                    if (sameKey(e, it)) {
                        if (it.pos > e.pos) {
                            e.pos = it.pos;
                            e.dur = it.dur;
                            e.url = it.url;
                        }
                        dup = true;
                        break;
                    }
                }
                if (dup) continue;
                out.add(it);
            }
        } catch (Exception ignored) {
        }
        return out;
    }

    /** 写入一条：同片的先删再插到最前，保持"最近看的在最上面" */
    public static void put(Context c, Item it) {
        if (c == null || it == null || it.url == null || it.url.isEmpty()) return;
        List<Item> cur = list(c);
        List<Item> next = new ArrayList<>();
        // 同名合并：新记录没带进度时，把旧记录的进度继承过来，
        // 否则"换了个源从头点开一次"会把已经看到的 38 秒冲成"未开始"
        for (Item o : cur) {
            if (!sameKey(o, it)) continue;
            if (it.pos <= 0 && o.pos > 0) {
                it.pos = o.pos;
                it.dur = o.dur;
            }
            if (it.cover.isEmpty()) it.cover = o.cover;
        }
        next.add(it);
        for (Item o : cur) {
            if (sameKey(o, it)) continue;
            next.add(o);
        }
        while (next.size() > MAX) next.remove(next.size() - 1);
        save(c, next);
    }

    /** 片名相同就算同一部片；片名拿不到时退回地址比较，别把两条不相干的记录合了 */
    private static boolean sameKey(Item a, Item b) {
        String ta = a.title == null ? "" : a.title.trim();
        String tb = b.title == null ? "" : b.title.trim();
        if (!ta.isEmpty() && !tb.isEmpty()) return ta.equals(tb);
        return a.url != null && a.url.equals(b.url);
    }

    public static void remove(Context c, String url) {
        if (c == null || url == null) return;
        List<Item> cur = list(c);
        List<Item> next = new ArrayList<>();
        for (Item o : cur) {
            if (!o.url.equals(url)) next.add(o);
        }
        save(c, next);
    }

    public static void clear(Context c) {
        if (c == null) return;
        sp(c).edit().remove(K_LIST).apply();
    }

    private static void save(Context c, List<Item> items) {
        JSONArray arr = new JSONArray();
        for (Item it : items) {
            JSONObject o = new JSONObject();
            try {
                o.put("title", it.title);
                o.put("url", it.url);
                o.put("source", it.source);
                o.put("cover", it.cover);
                o.put("pos", it.pos);
                o.put("dur", it.dur);
                o.put("at", it.at);
                o.put("online", it.online);
                if (it.alts != null && it.alts.length > 0) {
                    JSONArray a = new JSONArray();
                    for (String u : it.alts) if (u != null && !u.isEmpty()) a.put(u);
                    o.put("alts", a);
                }
            } catch (Exception ignored) {
            }
            arr.put(o);
        }
        sp(c).edit().putString(K_LIST, arr.toString()).apply();
    }

    private static SharedPreferences sp(Context c) {
        return c.getSharedPreferences(SP_NAME, Context.MODE_PRIVATE);
    }
}
