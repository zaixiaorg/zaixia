// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// 插件市场：把官方扩展索引搬进本地，安装走国内镜像下载 zip 再解压装载。
// 作者：Holin

import (
	"archive/zip"
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

const storeEndpoint = "https://gopeed.com/api/extensions"

// 官方站点在国内时通时不通，走一层缓存，翻页和切排序不用每次打网络。
var storeCache = struct {
	sync.Mutex
	m map[string]storeCacheEntry
}{m: map[string]storeCacheEntry{}}

type storeCacheEntry struct {
	body []byte
	at   time.Time
}

var storeClient = &http.Client{Timeout: 8 * time.Second}

func (a *app) handleStore(w http.ResponseWriter, r *http.Request) {
	// 主路径走内置清单：官方站点在国内经常整页超时，不能让它决定市场是否可用。
	if r.URL.Query().Get("source") == "local" {
		total := len(localExtensions)
		writeJSON(w, 200, map[string]any{
			"code": 0,
			"data": localExtensions,
			"pagination": map[string]any{
				"page": 1, "limit": total, "total": total,
				"totalPages": 1, "hasNext": false, "hasPrev": false,
			},
		})
		return
	}

	key := r.URL.RawQuery
	storeCache.Lock()
	if e, ok := storeCache.m[key]; ok && time.Since(e.at) < 2*time.Minute {
		body := e.body
		storeCache.Unlock()
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.Write(body)
		return
	}
	storeCache.Unlock()

	req, err := http.NewRequest(http.MethodGet, storeEndpoint+"?"+key, nil)
	if err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": err.Error()})
		return
	}
	req.Header.Set("User-Agent", "Zaixia/1.0 (+https://gopeed.com)")
	req.Header.Set("Accept", "application/json")

	resp, err := storeClient.Do(req)
	if err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "商店连接失败：" + err.Error()})
		return
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil || resp.StatusCode != http.StatusOK {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": fmt.Sprintf("商店返回异常：HTTP %d", resp.StatusCode)})
		return
	}

	storeCache.Lock()
	if len(storeCache.m) > 64 {
		storeCache.m = map[string]storeCacheEntry{}
	}
	storeCache.m[key] = storeCacheEntry{body: body, at: time.Now()}
	storeCache.Unlock()

	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Write(body)
}

type storeInstallReq struct {
	RepoURL string `json:"repoUrl"`
	Name    string `json:"name"`
	Title   string `json:"title"`
}

func (a *app) handleStoreInstall(w http.ResponseWriter, r *http.Request) {
	var req storeInstallReq
	if err := json.NewDecoder(io.LimitReader(r.Body, 1<<20)).Decode(&req); err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "参数错误"})
		return
	}
	if !strings.Contains(req.RepoURL, "://") || !strings.Contains(req.RepoURL, "/") {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "仓库地址不正确"})
		return
	}

	name := strings.TrimSpace(req.Name)
	if name == "" {
		name = path.Base(strings.TrimSuffix(req.RepoURL, "/"))
	}
	name = sanitizeDirName(name)
	if name == "" {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "插件名不可用"})
		return
	}

	dir := filepath.Join(a.exeDir, "extensions", name)
	if err := os.RemoveAll(dir); err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "旧版本清理失败：" + err.Error()})
		return
	}
	if err := a.fetchExtensionZip(req.RepoURL, dir); err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": err.Error()})
		return
	}

	ext, err := a.dl.InstallExtensionByFolder(dir, true)
	if err != nil {
		os.RemoveAll(dir)
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "插件装载失败：" + err.Error()})
		return
	}

	writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]string{
		"identity": ext.Identity,
		"title":    ext.Title,
		"version":  ext.Version,
	}})
}

// fetchExtensionZip 三个通道并发竞速，谁先给出可用包用谁。
// 单通道串行会踩到慢镜像（实测 ghproxy.net 单次要 89 秒），竞速后稳定在 4～6 秒。
func (a *app) fetchExtensionZip(repoURL, dir string) error {
	base := strings.TrimSuffix(strings.TrimSpace(repoURL), "/")
	base = strings.TrimSuffix(base, ".git")
	base = strings.TrimPrefix(base, "https://")
	base = strings.TrimPrefix(base, "http://")
	raw := "https://" + base + "/archive/refs/heads/"

	branches := []string{"main", "master"}
	var lastErr error

	for _, br := range branches {
		zipURL := raw + br + ".zip"
		candidates := []string{
			"https://ghfast.top/" + zipURL,
			"https://gh-proxy.com/" + zipURL,
			zipURL,
		}
		if err := raceDownload(candidates, dir); err != nil {
			lastErr = err
			// 兜底通道，慢但通常能用
			if err2 := raceDownload([]string{"https://ghproxy.net/" + zipURL}, dir); err2 == nil {
				return nil
			}
			continue
		}
		return nil
	}
	if lastErr == nil {
		lastErr = fmt.Errorf("所有镜像均不可用")
	}
	return fmt.Errorf("插件包下载失败：%v", lastErr)
}

func raceDownload(urls []string, dir string) error {
	type result struct {
		data []byte
		err  error
	}
	ch := make(chan result, len(urls))
	for _, u := range urls {
		go func(u string) {
			b, err := httpGetAll(u, 40*time.Second)
			ch <- result{data: b, err: err}
		}(u)
	}

	var lastErr error
	for i := 0; i < len(urls); i++ {
		r := <-ch
		if r.err != nil {
			lastErr = r.err
			continue
		}
		if err := unzipTo(r.data, dir); err != nil {
			os.RemoveAll(dir)
			lastErr = err
			continue
		}
		if _, err := os.Stat(filepath.Join(dir, "manifest.json")); err != nil {
			os.RemoveAll(dir)
			lastErr = fmt.Errorf("插件包里没有 manifest.json")
			continue
		}
		return nil
	}
	if lastErr == nil {
		lastErr = fmt.Errorf("没有可用响应")
	}
	return lastErr
}

func httpGetAll(u string, timeout time.Duration) ([]byte, error) {
	client := &http.Client{Timeout: timeout}
	req, err := http.NewRequest(http.MethodGet, u, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "Zaixia/1.0")
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	return io.ReadAll(io.LimitReader(resp.Body, 64<<20))
}

// unzipTo 会去掉仓库归档自带的那层顶层目录（repo-main/）。
func unzipTo(data []byte, dest string) error {
	zr, err := zip.NewReader(bytes.NewReader(data), int64(len(data)))
	if err != nil {
		return err
	}
	prefix := ""
	for _, f := range zr.File {
		n := strings.ReplaceAll(f.Name, "\\", "/")
		i := strings.Index(n, "/")
		if i <= 0 {
			prefix = ""
			break
		}
		head := n[:i+1]
		if prefix == "" {
			prefix = head
		} else if !strings.HasPrefix(n, prefix) {
			prefix = ""
			break
		}
	}

	if err := os.MkdirAll(dest, 0o755); err != nil {
		return err
	}
	for _, f := range zr.File {
		name := strings.TrimPrefix(strings.ReplaceAll(f.Name, "\\", "/"), prefix)
		if name == "" || strings.HasSuffix(name, "/") {
			continue
		}
		if strings.Contains(name, "..") {
			continue
		}
		target := filepath.Join(dest, filepath.FromSlash(name))
		if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
			return err
		}
		rc, err := f.Open()
		if err != nil {
			return err
		}
		out, err := os.Create(target)
		if err != nil {
			rc.Close()
			return err
		}
		_, copyErr := io.Copy(out, rc)
		out.Close()
		rc.Close()
		if copyErr != nil {
			return copyErr
		}
	}
	return nil
}

func sanitizeDirName(s string) string {
	s = strings.TrimSpace(s)
	var b strings.Builder
	for _, r := range s {
		switch {
		case r >= 'a' && r <= 'z', r >= 'A' && r <= 'Z', r >= '0' && r <= '9', r == '-', r == '_', r == '.':
			b.WriteRune(r)
		}
	}
	return strings.Trim(b.String(), ".")
}

// 图标缓存：商店里的 icon 基本都在 raw.githubusercontent.com，国内直连基本拿不到，
// 走镜像取一次后放内存，界面就不会出现一排空白方块。
var iconCache = struct {
	sync.Mutex
	m map[string][]byte
}{m: map[string][]byte{}}

func (a *app) handleStoreIcon(w http.ResponseWriter, r *http.Request) {
	raw := r.URL.Query().Get("u")
	if raw == "" {
		http.NotFound(w, r)
		return
	}
	pu, err := url.Parse(raw)
	if err != nil || (pu.Scheme != "https" && pu.Scheme != "http") {
		http.NotFound(w, r)
		return
	}
	switch pu.Host {
	case "raw.githubusercontent.com", "gopeed.com", "avatars.githubusercontent.com", "cdn.jsdelivr.net":
	default:
		http.NotFound(w, r)
		return
	}

	iconCache.Lock()
	data, ok := iconCache.m[raw]
	iconCache.Unlock()

	if !ok {
		cands := []string{raw}
		if pu.Host == "raw.githubusercontent.com" {
			cands = []string{"https://ghfast.top/" + raw, "https://gh-proxy.com/" + raw, raw}
		}
		cl := &http.Client{Timeout: 7 * time.Second}
		for _, c := range cands {
			req, err := http.NewRequest("GET", c, nil)
			if err != nil {
				continue
			}
			req.Header.Set("User-Agent", "Zaixia/1.0")
			resp, err := cl.Do(req)
			if err != nil {
				continue
			}
			if resp.StatusCode != 200 {
				resp.Body.Close()
				continue
			}
			buf, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
			resp.Body.Close()
			if err != nil || len(buf) < 64 {
				continue
			}
			data = buf
			break
		}
		if len(data) == 0 {
			http.NotFound(w, r)
			return
		}
		iconCache.Lock()
		if len(iconCache.m) < 400 {
			iconCache.m[raw] = data
		}
		iconCache.Unlock()
	}

	w.Header().Set("Content-Type", http.DetectContentType(data))
	w.Header().Set("Cache-Control", "public, max-age=86400")
	w.Write(data)
}

// handleExtRemove 彻底卸载：先删插件目录，再删记录。
// 只删记录的话，下次启动 loadExtensions 会把目录里的插件又装回来。
func (a *app) handleExtRemove(w http.ResponseWriter, r *http.Request) {
	var req struct {
		Identity string `json:"identity"`
	}
	if err := json.NewDecoder(io.LimitReader(r.Body, 1<<16)).Decode(&req); err != nil || req.Identity == "" {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "参数错误"})
		return
	}
	if ext, err := a.dl.GetExtension(req.Identity); err == nil && ext != nil && ext.DevPath != "" {
		if err := os.RemoveAll(ext.DevPath); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1, "msg": "删除插件目录失败：" + err.Error()})
			return
		}
	}
	if err := a.dl.DeleteExtension(req.Identity); err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": err.Error()})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0})
}
