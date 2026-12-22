// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌​​​‌‌​​​​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌​​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/**
 * 一个下载任务在移动端需要的那部分字段。
 * 只解析界面用得到的，任务对象本身很大，全解析纯属浪费。
 *
 * 作者：Holin
 */
public class TaskItem {

    public String id = "";
    public String name = "";
    public String protocol = "";
    public String status = "ready";
    public String errorText = "";
    public long downloaded = 0;
    public long size = 0;
    public long speed = 0;
    /** Go 的 time.Time 序列化成 ISO8601 字符串，字典序即时间序，直接拿来倒排。 */
    public String createdAt = "";
    public final List<VFile> files = new ArrayList<>();

    public static class VFile {
        public String name = "";
        public String path = "";
        public long size = 0;

        /** 播放器能解的视频容器，扩展名够用，不做 MIME 探测省一次 IO。 */
        public boolean isVideo() {
            String n = name.toLowerCase(Locale.ROOT);
            if (n.endsWith(".mp4") || n.endsWith(".mkv") || n.endsWith(".mov")
                    || n.endsWith(".webm") || n.endsWith(".m4v") || n.endsWith(".ts")
                    || n.endsWith(".avi") || n.endsWith(".flv") || n.endsWith(".wmv")
                    || n.endsWith(".mpg") || n.endsWith(".mpeg") || n.endsWith(".3gp")
                    || n.endsWith(".m2ts") || n.endsWith(".rmvb") || n.endsWith(".rm")) {
                return true;
            }
            return false;
        }
    }

    public static TaskItem from(JSONObject o) {
        TaskItem t = new TaskItem();
        t.id = o.optString("id", "");
        t.name = o.optString("name", "未命名");
        t.protocol = o.optString("protocol", "");
        t.status = o.optString("status", "ready");
        t.createdAt = o.optString("createdAt", "");

        JSONObject p = o.optJSONObject("progress");
        if (p != null) {
            t.downloaded = p.optLong("downloaded", 0);
            t.speed = p.optLong("speed", 0);
        }

        JSONObject err = o.optJSONObject("error");
        if (err != null) {
            t.errorText = err.optString("detail", "");
        }

        JSONObject meta = o.optJSONObject("meta");
        JSONObject res = meta != null ? meta.optJSONObject("res") : null;
        if (res != null) {
            t.size = res.optLong("size", 0);
            JSONArray fs = res.optJSONArray("files");
            if (fs != null) {
                for (int i = 0; i < fs.length(); i++) {
                    JSONObject f = fs.optJSONObject(i);
                    if (f == null) continue;
                    VFile v = new VFile();
                    v.name = f.optString("name", "");
                    v.path = f.optString("path", "");
                    if (v.path.isEmpty()) v.path = v.name;
                    v.size = f.optLong("size", 0);
                    t.files.add(v);
                }
            }
        }
        return t;
    }

    /** 进度千分比，给 ProgressBar 用。总量未知时按状态给。 */
    public int permille() {
        if (size > 0) {
            long d = Math.min(downloaded, size);
            return (int) Math.max(0, Math.min(1000, d * 1000 / size));
        }
        return "done".equals(status) ? 1000 : 0;
    }

    public boolean isRunning() {
        return "running".equals(status) || "wait".equals(status) || "ready".equals(status);
    }

    public boolean isDone() {
        return "done".equals(status);
    }

    public boolean isPaused() {
        return "pause".equals(status);
    }

    public boolean isError() {
        return "error".equals(status);
    }

    /** 有视频轨才给播放入口，不制造假按钮。 */
    public List<VFile> videos() {
        List<VFile> out = new ArrayList<>();
        for (VFile f : files) {
            if (f.isVideo() && f.size > 0) out.add(f);
        }
        return out;
    }

    public VFile mainVideo() {
        List<VFile> vs = videos();
        if (vs.isEmpty()) return null;
        VFile best = vs.get(0);
        for (VFile f : vs) {
            if (f.size > best.size) best = f;
        }
        return best;
    }
}
