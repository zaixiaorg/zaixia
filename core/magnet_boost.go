// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// 磁力补强：给没带 tracker 的 magnet 补一组公共 tracker。
//
// 为什么要做这一层：BT 找 peer 只有 DHT 和 tracker 两条路。国内家庭宽带与
// 移动网络对 DHT 的 UDP 常被丢包或限速，只有 xt=urn:btih 的裸磁力经常十几分钟
// 拿不到元数据——界面上就是「下载中 · 0 B / 大小待定」，用户以为软件坏了。
// 补上公共 tracker 后，即使 DHT 不通，还有 HTTP/UDP tracker 帮着找 peer。
//
// 实测对照（同一份资源）：带 tracker 的磁力 8 秒拿到元数据、40 秒下完 794 MB；
// 裸磁力在受限网络下长时间停在 0 B。magnet 里已有 tr 的不覆盖，只去重追加。

import (
	"encoding/json"
	"net/url"
	"strings"
)

// 公共 tracker，全部为开放注册的公开服务，不涉及私有站点。
var builtinTrackers = []string{
	"udp://tracker.opentrackr.org:1337/announce",
	"udp://open.demonii.com:1337/announce",
	"udp://open.stealth.si:80/announce",
	"udp://tracker.torrent.eu.org:451/announce",
	"udp://exodus.desync.com:6969/announce",
	"udp://tracker.openbittorrent.com:6969/announce",
	"udp://tracker.tiny-vps.com:6969/announce",
	"udp://opentracker.io:6969/announce",
	"udp://tracker.dler.org:6969/announce",
	"https://tracker.tamersunion.org:443/announce",
}

// boostMagnet 给 magnet 补 tracker。已经有 tr 的也补，但只补 key 不同的，
// 避免同一条 tracker 重复出现。
func boostMagnet(raw string) string {
	u, err := url.Parse(raw)
	if err != nil || !strings.EqualFold(u.Scheme, "magnet") {
		return raw
	}
	q := u.Query()
	xt := q.Get("xt")
	if !strings.HasPrefix(strings.ToLower(xt), "urn:btih:") {
		// ed2k、v2 以外的形态不碰
		return raw
	}

	have := map[string]bool{}
	for _, t := range q["tr"] {
		have[strings.TrimSpace(t)] = true
	}

	added := 0
	for _, t := range builtinTrackers {
		if have[t] {
			continue
		}
		q.Add("tr", t)
		added++
	}
	if added == 0 {
		return raw
	}
	u.RawQuery = q.Encode()
	return u.String()
}

// boostTaskBody 改写建任务请求体：只动 bt 磁力，其它协议原样返回。
func boostTaskBody(body []byte) []byte {
	if len(body) == 0 {
		return body
	}
	var payload map[string]any
	if err := json.Unmarshal(body, &payload); err != nil {
		return body
	}
	req, ok := payload["req"].(map[string]any)
	if !ok || req == nil {
		return body
	}
	raw, ok := req["url"].(string)
	if !ok || raw == "" {
		return body
	}
	next := boostMagnet(raw)
	if next == raw {
		return body
	}
	req["url"] = next
	if _, has := req["rawUrl"]; has {
		req["rawUrl"] = next
	}
	out, err := json.Marshal(payload)
	if err != nil {
		return body
	}
	return out
}
