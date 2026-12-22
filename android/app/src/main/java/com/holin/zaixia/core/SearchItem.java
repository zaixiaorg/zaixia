// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​​‌‌​‌‌​​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​​‌‌​‌‌​‌​​​​‌​​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import com.holin.zaixia.util.Fmt;

import java.util.Locale;

/**
 * 一条搜索结果（BT 资源）。
 *
 * 服务器 /api/search.php 已把磁力链接拼好，客户端不再自己拼 tracker，
 * 只负责展示与投喂给内核。这样换源、换 tracker 都不用发版。
 *
 * 作者：Holin
 */
public class SearchItem {

    public String name = "";
    public String hash = "";
    public String magnet = "";
    public String source = "";
    public long size = 0L;
    public int seeders = 0;
    public int leechers = 0;
    public int files = 0;
    /** 是否像视频：决定要不要给"边下边播"的暗示 */
    public boolean video = false;

    /** 做种数分档，给热度上色用 */
    public int heat() {
        if (seeders >= 100) return 3;
        if (seeders >= 20) return 2;
        if (seeders >= 5) return 1;
        return 0;
    }

    public String sizeText() {
        return Fmt.size(size);
    }

    /** "22.7 GB · 18 做种 · apibay" */
    public String metaText() {
        StringBuilder sb = new StringBuilder();
        if (size > 0) sb.append(sizeText()).append(" · ");
        sb.append(seeders).append(" 做种");
        if (leechers > 0) sb.append(" · ").append(leechers).append(" 下载中");
        if (source != null && source.length() > 0) {
            sb.append(" · ").append(source.toUpperCase(Locale.ROOT));
        }
        return sb.toString();
    }

    /** 文件名太长会撑爆卡片，去掉常见后缀噪音便于阅读 */
    public String displayName() {
        if (name == null) return "";
        return name.trim();
    }
}
