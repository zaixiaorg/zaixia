// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​‌​‌​‌‌‌‌​​​​‌‌‌​‌​​​‌​‌‌‌‌‌​‌‌​​​‌‌​‌‌​‌​​​​‌‌​​‌​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// 网盘插件凭据自检。
// 现实里“昨天还能下，今天突然不行”八成是 Cookie / Token 过期，
// 但插件只会抛一句 dry 的报错。这里提供一键核验：直接拿配置里的凭据
// 去对方接口问一句“我是谁”，能报出昵称就说明凭据活着。
// 作者：Holin

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

var extCheckClient = &http.Client{Timeout: 15 * time.Second}

type extCheckResult struct {
	OK    bool   `json:"ok"`
	Msg   string `json:"msg"`
	User  string `json:"user"`
	Extra string `json:"extra"`
}

func (a *app) handleExtTest(w http.ResponseWriter, r *http.Request) {
	identity := strings.TrimSpace(r.URL.Query().Get("identity"))
	if identity == "" {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "缺少 identity 参数"})
		return
	}
	ext, err := a.dl.GetExtension(identity)
	if err != nil || ext == nil {
		writeJSON(w, 200, map[string]any{"code": 1, "msg": "插件没装上，先去市场安装"})
		return
	}
	get := func(name string) string {
		for _, s := range ext.Settings {
			if s != nil && strings.EqualFold(s.Name, name) {
				if v, ok := s.Value.(string); ok {
					return strings.TrimSpace(v)
				}
			}
		}
		return ""
	}

	var res extCheckResult
	switch {
	case strings.Contains(strings.ToLower(identity), "quark"):
		res = checkQuarkCookie(get("cookie"))
	case strings.Contains(strings.ToLower(identity), "baiduwp"), strings.Contains(strings.ToLower(identity), "baidu"):
		res = checkBaiduToken(get("clientId"), get("clientSecret"), get("refreshToken"))
	default:
		res = extCheckResult{Msg: "这个插件没有可核验的凭据"}
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": res})
}

// 夸克：account/info 需要登录态，能拿到昵称和会员状态
func checkQuarkCookie(cookie string) extCheckResult {
	if cookie == "" {
		return extCheckResult{Msg: "还没填 Cookie"}
	}
	req, err := http.NewRequest(http.MethodGet, "https://pan.quark.cn/account/info?fr=pc&platform=pc", nil)
	if err != nil {
		return extCheckResult{Msg: err.Error()}
	}
	req.Header.Set("Cookie", cookie)
	req.Header.Set("User-Agent", quarkUA)
	req.Header.Set("Referer", "https://pan.quark.cn/")
	req.Header.Set("Accept", "application/json, text/plain, */*")
	resp, err := extCheckClient.Do(req)
	if err != nil {
		return extCheckResult{Msg: "连不上夸克：" + err.Error()}
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<16))

	var j struct {
		Code    int    `json:"code"`
		Message string `json:"message"`
		Data    struct {
			Nickname   string `json:"nickname"`
			MemberType string `json:"member_type"`
			Mobile     string `json:"mobile"`
		} `json:"data"`
	}
	if err := json.Unmarshal(body, &j); err != nil {
		return extCheckResult{Msg: "夸克返回的不是预期格式，可能被风控拦截"}
	}
	if j.Code != 0 || j.Data.Nickname == "" {
		msg := j.Message
		if msg == "" {
			msg = fmt.Sprintf("返回码 %d，Cookie 可能已失效", j.Code)
		}
		return extCheckResult{Msg: "Cookie 不可用：" + msg}
	}
	vip := "普通账号"
	if strings.EqualFold(j.Data.MemberType, "SUPER_VIP") || strings.EqualFold(j.Data.MemberType, "VIP") {
		vip = "会员（" + j.Data.MemberType + "）"
	}
	return extCheckResult{OK: true, Msg: "Cookie 有效", User: j.Data.Nickname, Extra: vip}
}

// 百度：先用 refresh_token 换 access_token，再查 uinfo
func checkBaiduToken(clientID, clientSecret, refreshToken string) extCheckResult {
	if refreshToken == "" {
		return extCheckResult{Msg: "还没填 Refresh Token"}
	}
	if clientID == "" || clientSecret == "" {
		return extCheckResult{Msg: "Client ID / Secret 没填全，换不到 access_token"}
	}
	form := url.Values{}
	form.Set("grant_type", "refresh_token")
	form.Set("refresh_token", refreshToken)
	form.Set("client_id", clientID)
	form.Set("client_secret", clientSecret)
	resp, err := extCheckClient.PostForm("https://openapi.baidu.com/oauth/2.0/token", form)
	if err != nil {
		return extCheckResult{Msg: "连不上百度开放平台：" + err.Error()}
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<16))

	var tk struct {
		AccessToken      string `json:"access_token"`
		Error            string `json:"error"`
		ErrorDescription string `json:"error_description"`
	}
	_ = json.Unmarshal(body, &tk)
	if tk.AccessToken == "" {
		d := tk.ErrorDescription
		if d == "" {
			d = tk.Error
		}
		if d == "" {
			d = "换 token 失败"
		}
		return extCheckResult{Msg: "Refresh Token 不可用：" + d}
	}

	uinfoURL := "https://pan.baidu.com/rest/2.0/xpan/nas?method=uinfo&access_token=" + url.QueryEscape(tk.AccessToken)
	req, _ := http.NewRequest(http.MethodGet, uinfoURL, nil)
	req.Header.Set("User-Agent", "pan.baidu.com")
	resp2, err := extCheckClient.Do(req)
	if err != nil {
		return extCheckResult{Msg: "拿到 token 但查用户信息失败：" + err.Error()}
	}
	defer resp2.Body.Close()
	body2, _ := io.ReadAll(io.LimitReader(resp2.Body, 1<<16))
	var ui struct {
		Errno       int    `json:"errno"`
		BaiduName   string `json:"baidu_name"`
		NetdiskName string `json:"netdisk_name"`
		VipType     int    `json:"vip_type"`
	}
	_ = json.Unmarshal(body2, &ui)
	if ui.BaiduName == "" && ui.NetdiskName == "" {
		return extCheckResult{Msg: fmt.Sprintf("token 有值但查不到账号（errno=%d）", ui.Errno)}
	}
	name := ui.NetdiskName
	if name == "" {
		name = ui.BaiduName
	}
	vip := "非会员（下载会被限速）"
	if ui.VipType > 0 {
		vip = fmt.Sprintf("会员（vip_type=%d）", ui.VipType)
	}
	return extCheckResult{OK: true, Msg: "授权有效", User: name, Extra: vip}
}
