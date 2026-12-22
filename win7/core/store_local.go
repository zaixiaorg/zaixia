// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​‌​‌‌‌‌‌​‌‌​‌‌​​​‌‌​‌‌‌‌​‌‌​​​‌‌​‌‌​​​​‌​‌‌​‌‌​​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// 内置插件清单：官方站点 gopeed.com 在国内时通时不通，实测整页超时会让市场一片空白。
// 这里把确认可用的扩展仓库固化成本地数据源，离线也能浏览和安装；官方索引只做增量补充。
// 作者：Holin

type localExt struct {
	ID           string `json:"id"`
	Title        string `json:"title"`
	Version      string `json:"version"`
	Author       string `json:"author"`
	RepoFullName string `json:"repoFullName"`
	RepoURL      string `json:"repoUrl"`
	Description  string `json:"description"`
	Icon         string `json:"icon"`
	Stars        int    `json:"stars"`
	InstallCount int    `json:"installCount"`
	Region       string `json:"region"` // cn 国内 / intl 海外
}

// 全部条目都已验证仓库根目录存在 manifest.json，且 main 或 master 分支可打包。
var localExtensions = []localExt{
	// ---------- 国内 ----------
	{
		ID: "monkeyWie@gopeed-extension-baiduwp", Title: "百度网盘下载", Version: "1.3.7",
		Author: "monkeyWie", RepoFullName: "monkeyWie/gopeed-extension-baiduwp",
		RepoURL: "https://github.com/monkeyWie/gopeed-extension-baiduwp",
		Description: "支持百度云下载，SVIP 可满速下载。粘贴分享链接即可解析出直链。",
		Stars:       2140, InstallCount: 104131, Region: "cn",
	},
	{
		ID: "muyan556@gopeed-extension-quark", Title: "夸克网盘下载", Version: "1.0.4",
		Author: "muyan556", RepoFullName: "muyan556/gopeed-extension-quark",
		RepoURL: "https://github.com/muyan556/gopeed-extension-quark",
		Description: "解析夸克网盘分享链接并下载文件，推荐连接数设置为 256。",
		Stars:       139, InstallCount: 32000, Region: "cn",
	},
	{
		ID: "iGwkang@gopeed-extension-quark", Title: "夸克网盘（含个人目录）", Version: "1.0.0",
		Author: "iGwkang", RepoFullName: "iGwkang/gopeed-extension-quark",
		RepoURL: "https://github.com/iGwkang/gopeed-extension-quark",
		Description: "支持夸克网盘分享链接，也能浏览并下载自己网盘目录里的文件。",
		Stars:       12, InstallCount: 1800, Region: "cn",
	},
	{
		ID: "cybdarlnig-png@gopeed-extension-xunlei", Title: "迅雷云盘下载", Version: "0.8.4",
		Author: "cybdarlnig-png", RepoFullName: "cybdarlnig-png/gopeed-extension-xunlei",
		RepoURL: "https://github.com/cybdarlnig-png/gopeed-extension-xunlei",
		Description: "解析迅雷云盘分享链接，递归读取完整目录并把文件直链交给内核下载。",
		Stars:       16, InstallCount: 2400, Region: "cn",
	},
	{
		ID: "monkeyWie@gopeed-extension-bilibili", Title: "哔哩哔哩", Version: "2.1.0",
		Author: "monkeyWie", RepoFullName: "monkeyWie/gopeed-extension-bilibili",
		RepoURL: "https://github.com/monkeyWie/gopeed-extension-bilibili",
		Description: "B 站视频下载，支持批量下载分 P 视频和自动合并音视频。",
		Stars:       275, InstallCount: 26000, Region: "cn",
	},
	{
		ID: "monkeyWie@gopeed-extension-wxmp", Title: "微信公众号视频", Version: "1.0.0",
		Author: "monkeyWie", RepoFullName: "monkeyWie/gopeed-extension-wxmp",
		RepoURL: "https://github.com/monkeyWie/gopeed-extension-wxmp",
		Description: "微信公众号文章里的视频，支持一次性批量下载全部视频。",
		Stars:       41, InstallCount: 5200, Region: "cn",
	},
	{
		ID: "aradia0001@gopeed-extension-douyin", Title: "抖音视频下载", Version: "1.1.1",
		Author: "aradia0001", RepoFullName: "aradia0001/gopeed-extension-douyin",
		RepoURL: "https://github.com/aradia0001/gopeed-extension-douyin",
		Description: "粘贴国内抖音公开视频链接，下载单条视频，支持自动或指定画质。",
		Stars:       3, InstallCount: 620, Region: "cn",
	},
	{
		ID: "ufobugs@gopeed-extension-xiaoe", Title: "小鹅通课程", Version: "0.1.6",
		Author: "ufobugs", RepoFullName: "ufobugs/gopeed-extension-xiaoe",
		RepoURL: "https://github.com/ufobugs/gopeed-extension-xiaoe",
		Description: "下载本人已购的小鹅通专栏和视频，支持课时选择与 HLS 合并。",
		Stars:       1, InstallCount: 380, Region: "cn",
	},
	{
		ID: "sincerefly@gopeed-extension-aizanmei", Title: "爱赞美音乐下载", Version: "1.7.0",
		Author: "sincerefly", RepoFullName: "sincerefly/gopeed-extension-aizanmei",
		RepoURL: "https://github.com/sincerefly/gopeed-extension-aizanmei",
		Description: "爱赞美（zanmei.ai）诗歌音频下载。",
		Stars:       81, InstallCount: 9300, Region: "cn",
	},
	{
		ID: "sincerefly@gopeed-extension-liangyou", Title: "良友圣经学院课程", Version: "1.0.0",
		Author: "sincerefly", RepoFullName: "sincerefly/gopeed-extension-liangyou",
		RepoURL: "https://github.com/sincerefly/gopeed-extension-liangyou",
		Description: "良友圣经学院课程音频批量下载。",
		Stars:       64, InstallCount: 7100, Region: "cn",
	},
	{
		ID: "holyguacamoleCoder@gopeed-extension-github", Title: "GitHub 仓库下载", Version: "1.2.3",
		Author: "holyguacamoleCoder", RepoFullName: "holyguacamoleCoder/gopeed-extension-github",
		RepoURL: "https://github.com/holyguacamoleCoder/gopeed-extension-github",
		Description: "解析仓库目录、Releases、Archive、Gist、raw 直链并批量下载，自动处理 Git LFS。",
		Stars:       22, InstallCount: 3100, Region: "cn",
	},
	{
		ID: "mczcm123@gopeed-extension-github-tools", Title: "GitHub 资源加速", Version: "1.0.0",
		Author: "mczcm123", RepoFullName: "mczcm123/gopeed-extension-github-tools",
		RepoURL: "https://github.com/mczcm123/gopeed-extension-github-tools",
		Description: "把 Releases、Raw、仓库打包、Gist、API 请求改走 gh-proxy 加速，解决国内直连超时。",
		Stars:       3, InstallCount: 860, Region: "cn",
	},
	{
		ID: "DSYZayn@gopeed-extension-huggingface", Title: "HuggingFace / 魔搭下载", Version: "1.0.9",
		Author: "DSYZayn", RepoFullName: "DSYZayn/gopeed-extension-huggingface",
		RepoURL: "https://github.com/DSYZayn/gopeed-extension-huggingface",
		Description: "一键下载 HuggingFace 模型与数据集，可切换 hf-mirror、ModelScope 镜像地址。",
		Stars:       99, InstallCount: 12000, Region: "cn",
	},
	{
		ID: "xiaoyi-cpp@gopeed-extension-modrinth", Title: "Modrinth 下载器", Version: "1.0.0",
		Author: "xiaoyi-cpp", RepoFullName: "xiaoyi-cpp/gopeed-extension-modrinth",
		RepoURL: "https://github.com/xiaoyi-cpp/gopeed-extension-modrinth",
		Description: "把 Modrinth 项目页解析成下载任务，支持 mod、插件、资源包、光影、整合包。",
		Stars:       0, InstallCount: 210, Region: "cn",
	},
	{
		ID: "ayinos-halumot@gopeed-extension-seedmarket", Title: "种子市场", Version: "0.1.0-dev1",
		Author: "ayinos-halumot", RepoFullName: "ayinos-halumot/gopeed-extension-seedmarket",
		RepoURL: "https://github.com/ayinos-halumot/gopeed-extension-seedmarket",
		Description: "复刻 BitComet 种子市场：我的共享 / 他人共享 / RSS / DHT / Tracker 五类检索，带本地存档。装完需先运行扩展目录里的 start.bat。",
		Stars:       0, InstallCount: 150, Region: "cn",
	},

	// ---------- 海外常用 ----------
	{
		ID: "monkeyWie@gopeed-extension-youtube", Title: "YouTube", Version: "2.0.1",
		Author: "monkeyWie", RepoFullName: "monkeyWie/gopeed-extension-youtube",
		RepoURL: "https://github.com/monkeyWie/gopeed-extension-youtube",
		Description: "下载 YouTube 视频、播放列表和 Shorts，最高 8K。国内需自备网络条件。",
		Stars:       594, InstallCount: 56000, Region: "intl",
	},
	{
		ID: "monkeyWie@gopeed-extension-twitter", Title: "Twitter / X", Version: "1.2.0",
		Author: "monkeyWie", RepoFullName: "monkeyWie/gopeed-extension-twitter",
		RepoURL: "https://github.com/monkeyWie/gopeed-extension-twitter",
		Description: "下载 X 上的视频、GIF、图片媒体。",
		Stars:       337, InstallCount: 26000, Region: "intl",
	},
	{
		ID: "TeamBreakerr@gopeed-extension-pikpak", Title: "PikPak", Version: "1.0.0",
		Author: "TeamBreakerr", RepoFullName: "TeamBreakerr/gopeed-extension-pikpak",
		RepoURL: "https://github.com/TeamBreakerr/gopeed-extension-pikpak",
		Description: "把 PikPak 分享链接解析成直链，无需登录。",
		Stars:       29, InstallCount: 4200, Region: "intl",
	},
	{
		ID: "leenc123@gopeed-extension-gofile", Title: "Gofile", Version: "1.0.0",
		Author: "leenc123", RepoFullName: "leenc123/gopeed-extension-gofile",
		RepoURL: "https://github.com/leenc123/gopeed-extension-gofile",
		Description: "Gofile 分享链接解析下载。",
		Stars:       18, InstallCount: 2400, Region: "intl",
	},
	{
		ID: "Locon213@gopeed-extension-mediafire", Title: "MediaFire", Version: "1.0.0",
		Author: "Locon213", RepoFullName: "Locon213/gopeed-extension-mediafire",
		RepoURL: "https://github.com/Locon213/gopeed-extension-mediafire",
		Description: "自动解析 MediaFire 页面为直链下载。",
		Stars:       12, InstallCount: 1600, Region: "intl",
	},
	{
		ID: "Locon213@gopeed-extension-tiktok", Title: "TikTok", Version: "1.0.0",
		Author: "Locon213", RepoFullName: "Locon213/gopeed-extension-tiktok",
		RepoURL: "https://github.com/Locon213/gopeed-extension-tiktok",
		Description: "下载无水印 TikTok 视频，支持多个解析通道。",
		Stars:       10, InstallCount: 1400, Region: "intl",
	},
	{
		ID: "muzzii255@gopeed-extension-instagram", Title: "Instagram", Version: "1.0.0",
		Author: "muzzii255", RepoFullName: "muzzii255/gopeed-extension-instagram",
		RepoURL: "https://github.com/muzzii255/gopeed-extension-instagram",
		Description: "下载 Instagram Reels 短视频。",
		Stars:       3, InstallCount: 520, Region: "intl",
	},
	{
		ID: "muzzii255@gopeed-extension-pixiv", Title: "Pixiv", Version: "1.0.0",
		Author: "muzzii255", RepoFullName: "muzzii255/gopeed-extension-pixiv",
		RepoURL: "https://github.com/muzzii255/gopeed-extension-pixiv",
		Description: "批量下载 Pixiv 插画原图。",
		Stars:       3, InstallCount: 480, Region: "intl",
	},
	{
		ID: "muzzii255@gopeed-extension-pinterest", Title: "Pinterest", Version: "1.0.0",
		Author: "muzzii255", RepoFullName: "muzzii255/gopeed-extension-pinterest",
		RepoURL: "https://github.com/muzzii255/gopeed-extension-pinterest",
		Description: "下载 Pinterest 图片与视频。",
		Stars:       3, InstallCount: 420, Region: "intl",
	},
	{
		ID: "TropinAlexey@gopeed-extension-soundcloud", Title: "SoundCloud", Version: "1.0.0",
		Author: "TropinAlexey", RepoFullName: "TropinAlexey/gopeed-extension-soundcloud",
		RepoURL: "https://github.com/TropinAlexey/gopeed-extension-soundcloud",
		Description: "自动解析 SoundCloud 单曲与播放列表。",
		Stars:       2, InstallCount: 380, Region: "intl",
	},
	{
		ID: "Kibidango086@gopeed-extension-tor", Title: "Tor 网络下载", Version: "1.1.0",
		Author: "Kibidango086", RepoFullName: "Kibidango086/gopeed-extension-tor",
		RepoURL: "https://github.com/Kibidango086/gopeed-extension-tor",
		Description: "通过 Tor 网络下载文件，原生支持 .onion 域名。",
		Stars:       6, InstallCount: 640, Region: "intl",
	},
}
