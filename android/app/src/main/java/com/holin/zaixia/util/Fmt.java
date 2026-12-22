// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌‌​‌​​​‌‌​‌​​‌​‌‌​‌‌​​​​‌​‌‌‌‌​‌​​​‌‌​​‌‌​‌‌​‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.util;

import java.util.Locale;

/**
 * 数值格式化。下载器里最常看的就是这几个数字，单独拎出来统一口径。
 * 作者：Holin
 */
public final class Fmt {

    private Fmt() {
    }

    public static String size(long bytes) {
        if (bytes <= 0) return "0 B";
        double v = bytes;
        String[] u = {"B", "KB", "MB", "GB", "TB"};
        int i = 0;
        while (v >= 1024 && i < u.length - 1) {
            v /= 1024;
            i++;
        }
        if (i == 0) return String.format(Locale.US, "%d %s", (long) v, u[i]);
        return String.format(Locale.US, "%.1f %s", v, u[i]);
    }

    public static String speed(long bytesPerSec) {
        if (bytesPerSec <= 0) return "";
        return size(bytesPerSec) + "/s";
    }

    /** 剩余时间，只在速度有效时给，否则返回空串而不是 "--"。 */
    public static String eta(long total, long done, long speed) {
        if (total <= 0 || speed <= 0 || done >= total) return "";
        long left = total - done;
        long sec = left / speed;
        if (sec < 60) return sec + " 秒";
        if (sec < 3600) return (sec / 60) + " 分";
        return (sec / 3600) + " 时 " + ((sec % 3600) / 60) + " 分";
    }
}
