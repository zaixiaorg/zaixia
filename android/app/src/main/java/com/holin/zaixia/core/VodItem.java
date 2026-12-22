// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​‌​‌‌​​‌‌​‌‌‌‌​‌‌​​‌​​​‌​​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

/**
 * 在线影视条目（来源：本站 /api/vod.php）。
 *
 * 和 SearchItem 的根本区别：SearchItem 给的是磁力，要先下再播；
 * 这里给的是 m3u8，点开就播。所以 play 为空的行在解析阶段就被丢掉了，
 * 不允许"能看见但点不动"的卡片存在。
 *
 * 作者：Holin
 */
public final class VodItem {

    public String name = "";
    public String source = "";
    /** title=片名命中；credit=靠演员/导演命中，界面上要标主演，否则用户会觉得结果莫名其妙 */
    public String via = "title";
    public String year = "";
    public String area = "";
    public String type = "";
    public String remarks = "";
    public String cover = "";
    public String play = "";
    public String actor = "";
    public long updated = 0;

    /** 年份 · 地区 · 类型，空段自动跳过，不留"· ·" */
    public String meta() {
        StringBuilder b = new StringBuilder();
        if (notBlank(year)) b.append(year);
        if (notBlank(area)) join(b, area);
        if (notBlank(type)) join(b, type.replace(",", " / ").replace("，", " / "));
        return b.toString();
    }

    /** 主演精简：采集站的演员表经常几十个名字，列表里只留前三个 */
    public String credit() {
        if (!notBlank(actor)) return "";
        String[] ps = actor.split("[,，/、]");
        StringBuilder b = new StringBuilder();
        int n = 0;
        for (String p : ps) {
            String t = p.trim();
            if (t.isEmpty()) continue;
            if (n >= 3) {
                b.append(" 等");
                break;
            }
            if (n > 0) b.append(" / ");
            b.append(t);
            n++;
        }
        return b.toString();
    }

    /** 列表复用比对用。同一部片在不同采集站的 play 地址不同，所以必须带上 source */
    public String key() {
        return source + "|" + name + "|" + play;
    }

    private static void join(StringBuilder b, String s) {
        if (b.length() > 0) b.append(" · ");
        b.append(s);
    }

    private static boolean notBlank(String s) {
        return s != null && !s.trim().isEmpty();
    }
}
