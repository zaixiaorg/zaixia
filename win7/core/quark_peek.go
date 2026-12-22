// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​​‌​‌‌‌​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​‌​‌‌​‌​‌‌‌‌‌​‌‌‌​​​​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// 夸克分享预览：不依赖登录态，先把分享里有什么、多大列出来。
// 背景：夸克的分享页允许匿名读取文件列表，但取下载直链必须先转存到自己网盘，
// 这一步必须登录态。所以没配 Cookie 时，先让用户看见内容再决定要不要去配。
// 作者：Holin

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
)

const quarkDrive = "https://drive-pc.quark.cn/1/clouddrive"
const quarkUA = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) quark-cloud-drive/2.5.20 Chrome/100.0.4896.160 Electron/18.3.5.4-b478491100 Safari/537.36 Channel/pckk_other_ch"

var (
	quarkShareRe = regexp.MustCompile(`/s/([a-zA-Z0-9]+)`)
	quarkPwdRe   = regexp.MustCompile(`[?&#](?:pwd|password|pw)=([a-zA-Z0-9]{4})`)
)

var quarkClient = &http.Client{Timeout: 20 * time.Second}

type quarkFile struct {
	Name  string `json:"name"`
	Size  int64  `json:"size"`
	IsDir bool   `json:"isDir"`
	Path  string `json:"path"`
}

type quarkPeekResp struct {
	Title string      `json:"title"`
	Count int         `json:"count"`
	Size  int64       `json:"size"`
	Files []quarkFile `json:"files"`
	Trunc bool        `json:"truncated"`
}

func (a *app) handleQuarkPeek(w http.ResponseWriter, r *http.Request) {
	raw := strings.TrimSpace(r.URL.Query().Get("url"))
	if raw == "" {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "缺少 url 参数"})
		return
	}
	res, err := quarkPeek(raw)
	if err != nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": err.Error()})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": res})
}

func quarkPeek(shareURL string) (*quarkPeekResp, error) {
	m := quarkShareRe.FindStringSubmatch(shareURL)
	if m == nil {
		return nil, fmt.Errorf("不是夸克分享链接")
	}
	pwdID := m[1]
	passcode := ""
	if pm := quarkPwdRe.FindStringSubmatch(shareURL); pm != nil {
		passcode = pm[1]
	}

	// 1) 换 stoken
	tokBody, _ := json.Marshal(map[string]string{"pwd_id": pwdID, "passcode": passcode})
	tokRaw, err := quarkPost(quarkDrive+"/share/sharepage/token?pr=ucpro&fr=pc", tokBody)
	if err != nil {
		return nil, fmt.Errorf("连接夸克失败：%v", err)
	}
	var tok struct {
		Code    int    `json:"code"`
		Message string `json:"message"`
		Data    struct {
			Stoken string `json:"stoken"`
			Title  string `json:"title"`
		} `json:"data"`
	}
	_ = json.Unmarshal(tokRaw, &tok)
	if tok.Code == 41008 {
		return nil, fmt.Errorf("该分享需要提取码，请把链接换成带 ?pwd=xxxx 的完整形式")
	}
	if tok.Code != 0 || tok.Data.Stoken == "" {
		msg := tok.Message
		if msg == "" {
			msg = "分享不可用"
		}
		return nil, fmt.Errorf("%s (code %d)", msg, tok.Code)
	}

	res := &quarkPeekResp{Title: tok.Data.Title}

	// 2) 递归列目录（限深度 3、总量 300，防止超大分享拖死界面）
	var walk func(fid, prefix string, depth int)
	walk = func(fid, prefix string, depth int) {
		if depth > 3 || len(res.Files) >= 300 {
			return
		}
		list, err := quarkList(pwdID, tok.Data.Stoken, fid)
		if err != nil {
			return
		}
		for _, it := range list {
			if len(res.Files) >= 300 {
				res.Trunc = true
				return
			}
			isDir := it.FileType == 0
			name := it.FileName
			if isDir {
				res.Files = append(res.Files, quarkFile{Name: name, IsDir: true, Path: prefix})
				walk(it.Fid, prefix+name+"/", depth+1)
				continue
			}
			res.Files = append(res.Files, quarkFile{Name: name, Size: it.Size, Path: prefix})
			res.Count++
			res.Size += it.Size
		}
	}
	walk("0", "", 0)

	if len(res.Files) == 0 {
		return nil, fmt.Errorf("这个分享里没有可读取的文件（可能已失效或被限制）")
	}
	return res, nil
}

type quarkListItem struct {
	Fid      string `json:"fid"`
	FileName string `json:"file_name"`
	FileType int    `json:"file_type"`
	Size     int64  `json:"size"`
}

func quarkList(pwdID, stoken, dirFid string) ([]quarkListItem, error) {
	q := url.Values{}
	q.Set("pr", "ucpro")
	q.Set("fr", "pc")
	q.Set("pwd_id", pwdID)
	q.Set("stoken", stoken)
	q.Set("pdir_fid", dirFid)
	q.Set("force", "0")
	q.Set("_page", "1")
	q.Set("_size", "100")
	q.Set("_fetch_banner", "0")
	q.Set("_fetch_share", "0")
	q.Set("_fetch_total", "1")
	q.Set("_sort", "file_type:asc,updated_at:desc")

	u := quarkDrive + "/share/sharepage/detail?" + q.Encode()
	req, err := http.NewRequest(http.MethodGet, u, nil)
	if err != nil {
		return nil, err
	}
	quarkHeaders(req)
	resp, err := quarkClient.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 8<<20))

	var out struct {
		Code int `json:"code"`
		Data struct {
			List []quarkListItem `json:"list"`
		} `json:"data"`
	}
	if err := json.Unmarshal(body, &out); err != nil {
		return nil, err
	}
	return out.Data.List, nil
}

func quarkPost(u string, body []byte) ([]byte, error) {
	req, err := http.NewRequest(http.MethodPost, u, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	quarkHeaders(req)
	req.Header.Set("Content-Type", "application/json;charset=UTF-8")
	resp, err := quarkClient.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	return io.ReadAll(io.LimitReader(resp.Body, 4<<20))
}

func quarkHeaders(req *http.Request) {
	req.Header.Set("User-Agent", quarkUA)
	req.Header.Set("Referer", "https://pan.quark.cn/")
	req.Header.Set("Origin", "https://pan.quark.cn")
	req.Header.Set("Accept", "application/json, text/plain, */*")
}
