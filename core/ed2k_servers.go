// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​‌​‌​‌‌​​‌​​​​‌‌​​‌​​‌‌​‌​‌‌​‌​‌‌‌‌‌​‌‌‌​​‌‌​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​‌‌​​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/GopeedLab/gopeed/pkg/base"
	serverproto "github.com/monkeyWie/goed2k/protocol/server"
)

// ED2K 服务器列表订阅。
//
// 内核默认把 serverMet 指到 upd.emule-security.org，每建一次 ED2K 客户端就去
// 外网拉一次 .met。国内这个域名时通时不通，拉不到就等于零服务器可用，只能靠
// Kad/DHT 找人，冷门资源几乎没速度。
//
// 这里的做法：由本进程按订阅源把 server.met 拉下来落地到 storage/ed2k/，
// 再把内核配置的 serverMet 指向本地 file:// 路径。好处是内核对文件的支持是
// 原生的（loadServerMet 认 file:// 与裸路径），既不用改内核，也不依赖外网
// 可达性——只要落地成功过一次，之后每次启动都能用最新那份。

// 订阅源按顺序尝试，第一个成功落地的就用它。
// 两个源都是 eMule 社区常见公开源，实测国内直连可达（1~2 秒）。
var ed2kMetSources = []string{
	"https://upd.emule-security.org/server.met",
	"https://edk.peerates.net/server.met",
}

const (
	ed2kRefreshInterval = 24 * time.Hour // 同一份列表超过这个时间就重拉
	ed2kRetryTick       = 6 * time.Hour  // 后台多久看一次是否该刷新
	ed2kFetchTimeout    = 12 * time.Second
)

type ed2kSubState struct {
	Count     int    `json:"count"`     // 服务器条数
	Source    string `json:"source"`    // 本次生效的订阅源
	Bytes     int    `json:"bytes"`     // server.met 字节数
	UpdatedAt int64  `json:"updatedAt"` // 落地时间（unix 秒）
	Error     string `json:"error"`     // 最近一次失败原因；成功后清空
	MetPath   string `json:"metPath"`   // 本地文件路径
	AgeSec    int64  `json:"ageSec"`    // 距今多少秒
}

var (
	ed2kSubMu sync.Mutex
	ed2kCfgMu sync.Mutex
	ed2kHTTP  = &http.Client{Timeout: ed2kFetchTimeout}
)

func (a *app) ed2kDir() string      { return filepath.Join(a.storage, "ed2k") }
func (a *app) ed2kMetPath() string  { return filepath.Join(a.ed2kDir(), "server.met") }
func (a *app) ed2kStatePath() string { return filepath.Join(a.ed2kDir(), "state.json") }

// metSourcePath 返回给内核配置用的 serverMet 值。
//
// 这里不能用 file:// URL：内核把 URL 的 Path 原样交给 os.ReadFile，而
// "file:///F:/x" 的 Path 是 "/F:/x"，Windows 上带前导斜杠读不到（实测报
// "filename syntax is incorrect"）；"file://F:/x" 的 Path 又变成 "/x"，
// 要靠当前工作目录的盘符碰运气。裸绝对路径最稳：url.Parse 把 "F:" 当成
// scheme，匹配不上 file/http/https 分支，会自然回落到按本地路径读取。
func metSourcePath(p string) string {
	if abs, err := filepath.Abs(p); err == nil {
		return abs
	}
	return p
}

func (a *app) readED2KState() ed2kSubState {
	var st ed2kSubState
	if b, err := os.ReadFile(a.ed2kStatePath()); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	st.MetPath = a.ed2kMetPath()
	if st.UpdatedAt > 0 {
		st.AgeSec = int64(time.Since(time.Unix(st.UpdatedAt, 0)).Seconds())
	}
	return st
}

func (a *app) writeED2KState(st ed2kSubState) {
	st.MetPath = a.ed2kMetPath()
	st.AgeSec = 0
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return
	}
	_ = writeFileAtomic(a.ed2kStatePath(), b)
}

// refreshED2KServers 按订阅源拉一次 server.met。多源逐个试，全部失败时保留
// 上一次落地的文件（能用就别删），只把失败原因记进状态给界面看。
func (a *app) refreshED2KServers() ed2kSubState {
	ed2kSubMu.Lock()
	defer ed2kSubMu.Unlock()

	if err := os.MkdirAll(a.ed2kDir(), 0o755); err != nil {
		st := a.readED2KState()
		st.Error = "创建目录失败: " + err.Error()
		return st
	}

	old := a.readED2KState()
	var lastErr string
	for _, src := range ed2kMetSources {
		data, err := fetchBytes(src)
		if err != nil {
			lastErr = src + " 拉取失败: " + err.Error()
			continue
		}
		met, err := serverproto.ParseServerMet(data)
		if err != nil {
			lastErr = src + " 解析失败: " + err.Error()
			continue
		}
		addrs := met.Addresses()
		if len(addrs) == 0 {
			lastErr = src + " 解析出 0 个服务器"
			continue
		}
		if err := writeFileAtomic(a.ed2kMetPath(), data); err != nil {
			lastErr = "写入 server.met 失败: " + err.Error()
			continue
		}
		st := ed2kSubState{
			Count:     len(addrs),
			Source:    src,
			Bytes:     len(data),
			UpdatedAt: time.Now().Unix(),
		}
		a.writeED2KState(st)
		log.Printf("ED2K 服务器列表已更新：%d 个服务器，来自 %s", len(addrs), src)
		return st
	}

	old.Error = lastErr
	if old.Error == "" {
		old.Error = "订阅源全部不可用"
	}
	a.writeED2KState(old)
	log.Printf("ED2K 服务器列表更新失败：%s", old.Error)
	return old
}

// tuneED2KServerMet 在启动早期把内核的 serverMet 指向本地文件。
// 只在"当前值是默认外网源、为空、或已经是我们设的 file:// "时才接管，
// 用户自己填过别的地址就不动他。
func (a *app) tuneED2KServerMet(cfg *base.DownloaderStoreConfig) bool {
	if cfg == nil {
		return false
	}
	if _, err := os.Stat(a.ed2kMetPath()); err != nil {
		return false // 还没有本地副本，先让内核走默认外网源
	}
	if cfg.ProtocolConfig == nil {
		cfg.ProtocolConfig = map[string]any{}
	}
	m, ok := cfg.ProtocolConfig["ed2k"].(map[string]any)
	if !ok || m == nil {
		m = map[string]any{}
		cfg.ProtocolConfig["ed2k"] = m
	}
	want := metSourcePath(a.ed2kMetPath())
	cur := asString(m["serverMet"])
	if cur == want {
		return false
	}
	// 认三种可以接管的旧值：空、内核默认外网源、以及本地路径（含早期写过的
	// file:// 形式，需要一并迁移成裸路径）。其余一律视为用户自定义。
	isLocal := strings.HasPrefix(cur, "file://") ||
		(len(cur) > 2 && cur[1] == ':' && (cur[2] == '\\' || cur[2] == '/'))
	if cur != "" && !strings.Contains(cur, "emule-security") && !isLocal {
		return false
	}
	m["serverMet"] = want
	log.Printf("ED2K 服务器列表改用本地副本：%s", want)
	return true
}

// syncED2KConfig 在后台刷新成功后调用，让新落地的那份立刻被内核读到。
func (a *app) syncED2KConfig() {
	ed2kCfgMu.Lock()
	defer ed2kCfgMu.Unlock()
	cfg, err := a.dl.GetConfig()
	if err != nil {
		log.Printf("读取配置失败，跳过 ED2K 订阅同步: %v", err)
		return
	}
	if !a.tuneED2KServerMet(cfg) {
		return
	}
	if err := a.dl.PutConfig(cfg); err != nil {
		log.Printf("写回 ED2K 订阅配置失败: %v", err)
	}
}

// startED2KUpdater 后台维护服务器列表：启动时按缓存新鲜度决定要不要拉，
// 之后每 6 小时看一次，超过 24 小时就重拉。
func (a *app) startED2KUpdater() {
	go func() {
		st := a.readED2KState()
		stale := st.Count == 0 || st.UpdatedAt == 0 ||
			time.Since(time.Unix(st.UpdatedAt, 0)) > ed2kRefreshInterval
		if stale {
			a.refreshED2KServers()
			a.syncED2KConfig()
		} else {
			log.Printf("ED2K 服务器列表沿用本地副本：%d 个，%d 小时前更新",
				st.Count, int64(time.Since(time.Unix(st.UpdatedAt, 0)).Hours()))
		}
		t := time.NewTicker(ed2kRetryTick)
		defer t.Stop()
		for range t.C {
			cur := a.readED2KState()
			if cur.Count > 0 && time.Since(time.Unix(cur.UpdatedAt, 0)) <= ed2kRefreshInterval {
				continue
			}
			a.refreshED2KServers()
			a.syncED2KConfig()
		}
	}()
}

// handleED2KServers：GET 查状态，POST 立即刷新。
func (a *app) handleED2KServers(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		st := a.refreshED2KServers()
		a.syncED2KConfig()
		writeJSON(w, 200, map[string]any{"code": 0, "data": st})
		return
	}
	st := a.readED2KState()
	writeJSON(w, 200, map[string]any{"code": 0, "data": st})
}

func fetchBytes(src string) ([]byte, error) {
	req, err := http.NewRequest(http.MethodGet, src, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "Zaixia/1.0 (+https://www.zaixia.org)")
	resp, err := ed2kHTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return nil, err
	}
	if len(data) < 8 {
		return nil, fmt.Errorf("返回内容过短（%d 字节）", len(data))
	}
	return data, nil
}

// writeFileAtomic 先写临时文件再改名，避免刷新中途被杀进程留下半个 .met。
func writeFileAtomic(path string, data []byte) error {
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, 0o644); err != nil {
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return nil
}

func asString(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	return ""
}
