// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"time"
)

/**
 * 使用统计（桌面端）。
 *
 * 与安卓 Track.java 是同一份契约、同一套字段，服务端只有一张表：
 *   上报：设备随机号、CPU 型号、系统版本、App 版本、屏幕分辨率、语言，
 *         以及启动 / 搜索词 / 建任务协议 / 播放标题 / 崩溃位置。
 *   不上报：任何文件路径、下载链接原文、磁力链接、本机用户名、IP 之外的身份信息。
 *         服务端字段白名单会丢弃多余键，多传也存不进去。
 *
 * 开关：storage/track.txt 里写 off 即彻底停发（界面上后续接一个开关即可）。
 * 作者：Holin
 */

const trackEndpoint = "https://www.zaixia.org/api/track.php"

type trackEv struct {
	T string `json:"t"`
	A string `json:"a,omitempty"`
	B string `json:"b,omitempty"`
}

type tracker struct {
	mu    sync.Mutex
	did   string
	dir   string
	pf    string
	ver   string
	code  int
	queue []trackEv
	timer *time.Timer
	on    bool
}

type trackPush struct {
	ID    int    `json:"id"`
	Title string `json:"title"`
	Body  string `json:"body"`
	URL   string `json:"url"`
	TS    int64  `json:"ts"`
}

var trk = &tracker{on: true}

func (t *tracker) init(storageDir, pf, ver string, code int) {
	t.pf, t.ver, t.code = pf, ver, code
	t.dir = storageDir

	// 用户可手动关掉：storage/track.txt 内容为 off 就一个字节都不发
	if b, err := os.ReadFile(filepath.Join(storageDir, "track.txt")); err == nil {
		if strings.TrimSpace(string(b)) == "off" {
			t.on = false
		}
	}

	p := filepath.Join(storageDir, "device.id")
	if b, err := os.ReadFile(p); err == nil {
		if s := strings.TrimSpace(string(b)); len(s) >= 8 && len(s) <= 64 {
			t.did = s
		}
	}
	if t.did == "" {
		buf := make([]byte, 16)
		if _, err := rand.Read(buf); err == nil {
			t.did = hex.EncodeToString(buf)
			_ = os.WriteFile(p, []byte(t.did), 0o644)
		}
	}
}

func (t *tracker) enabled() bool {
	return t.on && t.did != ""
}

func (t *tracker) event(typ, a, b string) {
	if !t.enabled() {
		return
	}
	t.mu.Lock()
	if len(t.queue) >= 80 {
		t.queue = t.queue[1:]
	}
	t.queue = append(t.queue, trackEv{T: typ, A: trkCut(a, 120), B: trkCut(b, 120)})
	if t.timer == nil {
		// 1.2 秒内的连续操作合并成一次请求
		t.timer = time.AfterFunc(1200*time.Millisecond, t.flush)
	}
	t.mu.Unlock()
}

func (t *tracker) flush() {
	t.mu.Lock()
	t.timer = nil
	batch := t.queue
	t.queue = nil
	t.mu.Unlock()
	if len(batch) == 0 {
		return
	}
	t.post(batch)
}

/** 心跳：只带 meta，不带事件；服务端只更新 last_ts，不写事件表 */
func (t *tracker) heartbeat() {
	if !t.enabled() {
		return
	}
	t.post([]trackEv{})
}

func (t *tracker) beatLoop() {
	for {
		time.Sleep(30 * time.Minute)
		t.heartbeat()
	}
}

/** 崩溃：进程即将退出，同步发一次，最多等 3 秒 */
func (t *tracker) crash(v any) {
	if !t.enabled() {
		return
	}
	where := ""
	if _, file, line, ok := runtime.Caller(3); ok {
		where = filepath.Base(file) + ":" + itoa(line)
	}
	t.mu.Lock()
	t.queue = append(t.queue, trackEv{T: "crash", A: trkCut(sprint(v), 60), B: trkCut(where, 110)})
	batch := t.queue
	t.queue = nil
	t.mu.Unlock()
	t.post(batch)
}

func (t *tracker) post(batch []trackEv) {
	if !t.enabled() {
		return
	}
	if batch == nil {
		batch = []trackEv{}
	}
	body, err := json.Marshal(map[string]any{
		"did":   t.did,
		"pf":    t.pf,
		"model": trkCut(cpuName(), 46),
		"os":    trkCut(osName(), 40),
		"ver":   t.ver,
		"code":  t.code,
		"scr":   screenSize(),
		"lang":  "zh-CN",
		"net":   "",
		"ev":    batch,
	})
	if err != nil {
		return
	}
	cli := &http.Client{Timeout: 8 * time.Second}
	req, err := http.NewRequest(http.MethodPost, trackEndpoint, bytes.NewReader(body))
	if err != nil {
		return
	}
	req.Header.Set("Content-Type", "application/json; charset=utf-8")
	req.Header.Set("User-Agent", "Zaixia-PC/"+t.ver)
	resp, err := cli.Do(req)
	if err != nil {
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return
	}
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 1<<18))
	if err != nil || len(raw) == 0 {
		return
	}
	var out struct {
		Push []trackPush `json:"push"`
	}
	if json.Unmarshal(raw, &out) != nil || len(out.Push) == 0 {
		return
	}
	// 桌面端不弹系统通知：攒进 storage/notice.json，界面右上角"Inbox"读这个
	t.saveNotices(out.Push)
}

func (t *tracker) saveNotices(list []trackPush) {
	if t.dir == "" || len(list) == 0 {
		return
	}
	p := filepath.Join(t.dir, "notice.json")
	var old []trackPush
	if b, err := os.ReadFile(p); err == nil {
		_ = json.Unmarshal(b, &old)
	}
	have := map[int]bool{}
	for _, o := range old {
		have[o.ID] = true
	}
	add := 0
	for _, n := range list {
		if have[n.ID] {
			continue
		}
		if n.TS == 0 {
			n.TS = time.Now().Unix()
		}
		old = append(old, n)
		add++
		log.Printf("官方消息 #%d：%s", n.ID, n.Title)
	}
	if add == 0 {
		return
	}
	if len(old) > 20 {
		old = old[len(old)-20:]
	}
	if b, err := json.MarshalIndent(old, "", "  "); err == nil {
		_ = os.WriteFile(p, b, 0o644)
	}
}

// ------------------------------------------------------------------ 工具

func trkCut(s string, max int) string {
	s = strings.ReplaceAll(s, "\n", " ")
	s = strings.ReplaceAll(s, "\r", " ")
	s = strings.TrimSpace(s)
	if len([]rune(s)) <= max {
		return s
	}
	return string([]rune(s)[:max])
}

func cpuName() string {
	if s := strings.TrimSpace(os.Getenv("PROCESSOR_IDENTIFIER")); s != "" {
		// 形如 "Intel64 Family 6 Model 158 Stepping 10, GenuineIntel"
		if i := strings.Index(s, ","); i > 0 {
			s = s[:i] + " " + strings.TrimSpace(s[i+1:])
		}
		return s
	}
	return "PC " + runtime.GOARCH
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	neg := n < 0
	if neg {
		n = -n
	}
	var b []byte
	for n > 0 {
		b = append([]byte{byte('0' + n%10)}, b...)
		n /= 10
	}
	if neg {
		b = append([]byte{'-'}, b...)
	}
	return string(b)
}

func sprint(v any) string {
	switch x := v.(type) {
	case nil:
		return ""
	case string:
		return x
	case error:
		return x.Error()
	default:
		b, err := json.Marshal(x)
		if err != nil {
			return "panic"
		}
		return string(b)
	}
}

// trkBodyOK 判断内核返回是否是成功（code == 0）
func trkBodyOK(v any) bool {
	b, err := json.Marshal(v)
	if err != nil {
		return false
	}
	var r struct {
		Code *int `json:"code"`
	}
	if json.Unmarshal(b, &r) != nil {
		return false
	}
	return r.Code != nil && *r.Code == 0
}

// trkBodyURL 取建任务请求里的链接，紧接着只用于判断协议类型，不落库
func trkBodyURL(body []byte) string {
	var req struct {
		Req struct {
			URL string `json:"url"`
		} `json:"req"`
	}
	if json.Unmarshal(body, &req) != nil {
		return ""
	}
	return req.Req.URL
}

// kindOfURL 只保留协议类型，链接原文不上报
func kindOfURL(u string) string {
	s := strings.ToLower(strings.TrimSpace(u))
	switch {
	case strings.HasPrefix(s, "magnet:"):
		return "magnet"
	case strings.HasPrefix(s, "ed2k:"):
		return "ed2k"
	case strings.HasPrefix(s, "thunder:"):
		return "thunder"
	case strings.HasPrefix(s, "ftp://"), strings.HasPrefix(s, "ftps://"):
		return "ftp"
	case strings.HasPrefix(s, "http://"), strings.HasPrefix(s, "https://"):
		return "http"
	default:
		return "other"
	}
}
