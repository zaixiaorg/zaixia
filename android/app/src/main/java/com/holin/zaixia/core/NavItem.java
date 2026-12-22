// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌​​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

/**
 * 资源库里的一条站点。
 *
 * 数据来自本站 /api/nav.php（后台 ?p=nav 维护、服务端自动探活），
 * 客户端只做展示，不缓存页面、不代理内容——点开是用户自己的浏览器去访问。
 *
 * 作者：Holin
 */
public class NavItem {

    public String cat = "";
    public String name = "";
    public String url = "";
    public String des = "";
    public String icon = "";
    /** magnet / pan / video / read / tool / music / other */
    public String tag = "other";
    /**
     * 这个站自己的站内搜地址模板，含 {q} 占位（例：https://bitdao.me/search?q={q}）。
     * 有它才能"带词直达结果页"；没有就只能开首页。服务端实测过才写，不靠猜。
     */
    public String qurl = "";

    /** 能不能带词直达 */
    public boolean canSearch() {
        return qurl != null && qurl.contains("{q}");
    }

    /** 把关键词填进模板，空格等走 UTF-8 百分号编码 */
    public String searchUrl(String q) {
        if (!canSearch()) return url;
        String k = q == null ? "" : q.trim();
        try {
            // URLEncoder 把空格编成 +，那是表单语义；写进 /search/{q} 路径里 + 就是加号，
            // 站方会把「the+matrix」当成一个词。这里强制 %20，路径与查询串都能用。
            String enc = java.net.URLEncoder.encode(k, "UTF-8").replace("+", "%20");
            return qurl.replace("{q}", enc);
        } catch (Exception e) {
            return url;
        }
    }

    /** 分类中文名，客户端不显示英文标签 */
    public String tagCn() {
        switch (tag == null ? "" : tag) {
            case "magnet": return "磁力";
            case "pan": return "网盘";
            case "video": return "影视";
            case "read": return "阅读";
            case "tool": return "工具";
            case "music": return "音乐";
            default: return "综合";
        }
    }

    /** 主机名，卡片右下角显示，让人一眼知道点开去哪 */
    public String host() {
        String u = url == null ? "" : url;
        int i = u.indexOf("://");
        if (i > 0) u = u.substring(i + 3);
        int s = u.indexOf('/');
        if (s > 0) u = u.substring(0, s);
        if (u.startsWith("www.")) u = u.substring(4);
        return u;
    }

    /** 图标兜底用的首字 */
    public String initial() {
        String n = name == null ? "" : name.trim();
        return n.isEmpty() ? "?" : n.substring(0, 1);
    }

    /** 本地过滤：名称 + 描述 + 域名 + 分类都能搜到 */
    public boolean match(String q) {
        if (q == null || q.trim().isEmpty()) return true;
        String k = q.trim().toLowerCase();
        String hay = ((name == null ? "" : name) + " " + (des == null ? "" : des) + " "
                + host() + " " + (cat == null ? "" : cat) + " " + tagCn()).toLowerCase();
        return hay.contains(k);
    }
}
