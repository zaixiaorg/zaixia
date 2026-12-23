<div align="center">

<img src="https://www.zaixia.org/assets/screenshot/logo.png" width="96" alt="Zaixia">

[简体中文](README.md) · **繁體中文** · [English](README.en.md)

# 在下 · Zaixia

**把下載交給在下**

一個把「下載」這件事做完整的開源多協議下載器

Windows 桌面端 · Android 客戶端 · Linux 內核版 · 瀏覽器擴展 · 官網與內容管理系統

[官網](https://www.zaixia.org) · [下載](https://www.zaixia.org/download/) · [更新日誌](https://www.zaixia.org/changelog/) · [幫助中心](https://www.zaixia.org/help/)

<p>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-2563EB" alt="license"></a>
  <a href="https://github.com/zaixiaorg/zaixia/stargazers"><img src="https://img.shields.io/github/stars/zaixiaorg/zaixia?color=2563EB" alt="stars"></a>
  <img src="https://img.shields.io/badge/platform-Windows%20%7C%20Android%20%7C%20Linux%20%7C%20Chrome-2563EB" alt="platform">
</p>
</div>

---

## 這是什麼

在下一開始只是「給自己用的下載器」，後來稜角磨平了就成了現在這樣：**一個不設速度上限、不塞廣告、不做會員的多協議下載工具**，配一套自己的官網和內容後臺。

市面上不缺下載器，缺的是兩個東西：**速度不被故意卡住**，以及**搜索資源時能一步到位**。在下的取捨就圍繞這兩點：

- 下載不做任何人為限速，能跑多快取決於你的帶寬和種子的健康度；
- 找資源不用來回跳站點，磁力檢索、在線即看、資源庫三個入口就在搜索頁裡。

項目由四部分組成，全部在本倉庫：

| 模塊 | 技術棧 | 說明 |
|---|---|---|
| `desktop/` | C# / .NET 8 + WebView2 | Windows 桌面殼：窗口、懸浮小窗、託盤、自動更新 |
| `android/` | Java 17 + Media3 | Android 客戶端：原生界面、邊下邊播、一鍵搜索 |
| `extension/` | Manifest V3 | 瀏覽器擴展：連結嗅探與下載接管 |
| `site/` | 靜態 HTML + PHP 8 | 官網頁面 + 內容後臺（文章、數據大屏、素材庫、推送） |

> 下載內核（BT/DHT/ED2K/HTTP 並發）源碼已完整收錄於 [`core/`](core/)，Windows 7 分支版本見 [`win7/`](win7/)，構建方式見各目錄 README。內核源自 [Gopeed](https://github.com/GopeedLab/gopeed) 並做過大量針對性改造，因此**本倉庫整體遵循 GPL-3.0**，詳見 [LICENSE](LICENSE)。

## 功能

**下載**

- 多協議：HTTP / HTTPS、BitTorrent、磁力連結、雲盤分享連結
- 多任務並發、分片下載、斷點續傳、失敗自動重試
- 任務級限速開關（默認不限速）、做種管理、tracker 批量導入
- 下載完成可「邊下邊播」，安卓端直接拉起播放器看未下完的視頻

**找資源**

- 一鍵搜索：磁力聚合檢索（BitSearch / Knaben 多源聚合）
- 「磁力下載 / 在線即看 / 資源庫」三個頁籤，同一份結果三種用法
- 站外直達：內置常用磁力站入口，點一下用系統瀏覽器打開，本站不代理別人的頁面
- 資源庫：入庫資源帶健康度（做種數、是否可播），失效自動標記
- 站內搜索熱詞：客戶端搜索框的真實輸入按近 7 天聚合（緩存 10 分鐘），大屏熱詞榜與搜索推薦同一口徑，不搬運外部榜單

**桌面體驗**

- 懸浮小窗：右上角常駐，顯示實時速度與進度
- 瀏覽器接管：點磁力/直鏈自動交給在下，不用複製粘貼
- 自動更新：增量校驗 + 靜默替換，更新完不再重複提示

**內容站點**

- 官網：產品頁、下載頁、幫助中心、更新日誌、博客長尾文章
- 後臺：文章管理、App 數據大屏（在線/地域/機型/版本/事件）、素材庫（RSS 採集 + 相關性過濾）、定向推送、留言、友鏈

## 界面

官網首頁只放結論——首屏定調、三條主賣點、下載入口、開源信任條；能力矩陣、規格、吞吐邊界、界面、插件與技術問答在 [功能與規格](https://www.zaixia.org/features/) 頁，首頁只留導流入口。

| Windows 桌面端 | Android 客戶端 |
|---|---|
| <img src="https://www.zaixia.org/assets/screenshot/desktop.png" width="420"> | <img src="https://www.zaixia.org/assets/screenshot/android.png?v=20261224" width="220"> |

Android 1.3.12 實拍（1080×2340，左起：搜尋聚合、即播、我的）：

<img src="https://www.zaixia.org/assets/screenshot/android-flows.png?v=20261224" width="860">

番劇與多集劇集的選集：一個任務裡按集切換，不必等下完再播（圖上是一個 3 集任務的分集列表與單集體積）：

<img src="https://www.zaixia.org/assets/screenshot/android-series.png?v=20261224" width="300">

官網首頁（改版後只放結論，能力矩陣與規格細節在 [功能與規格](https://www.zaixia.org/features/) 頁）：

<img src="https://www.zaixia.org/assets/screenshot/homepage.png" width="860">

後臺數據大屏（設備、地域、事件、版本分布一屏看完）：

<img src="https://www.zaixia.org/assets/screenshot/admin-dashboard.png" width="860">

## 快速開始

不想編譯，直接用現成安裝包。兩條下載通道任選，文件完全一致：

- **[GitHub Releases](https://github.com/zaixiaorg/zaixia/releases/latest)**：海外與直鏈友好的首選
- **[官網下載頁](https://www.zaixia.org/download/)**：國內訪問更快

| 端 | 文件 | GitHub 下載 | 官網下載 |
| --- | --- | --- | --- |
| Windows 10 / 11（x64） | Zaixia-1.1.7-win64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.1.7/Zaixia-1.1.7-win64.zip) | [官網](https://www.zaixia.org/download/Zaixia-1.1.7-win64.zip) |
| Windows 7 SP1（x64） | Zaixia-1.0.8-win7-x64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.0.8/Zaixia-1.0.8-win7-x64.zip) | [官網](https://www.zaixia.org/download/Zaixia-1.0.8-win7-x64.zip) |
| Android 7.0+（arm64） | Zaixia-1.3.12-arm64.apk | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.3.12/Zaixia-1.3.12-arm64.apk) | [官網](https://www.zaixia.org/download/Zaixia-1.3.12-arm64.apk) |
| Chrome / Edge 88+ 擴展 | Zaixia-BrowserExt-1.1.0.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/ext-v1.1.0/Zaixia-BrowserExt-1.1.0.zip) | [官網](https://www.zaixia.org/download/Zaixia-BrowserExt-1.1.0.zip) |
| Linux x86_64（靜態編譯） | zaixia-linux-amd64.tar.gz | [Releases](https://github.com/zaixiaorg/zaixia/releases/latest) | [官網](https://www.zaixia.org/download/zaixia-linux-amd64.tar.gz) |

版本清單接口（客戶端自動更新用）：`https://www.zaixia.org/api/version.json`

## 從源碼構建

### Windows 桌面殼

需要 .NET 8 SDK、WebView2 Runtime（Win10/11 自帶）。

```powershell
cd desktop
dotnet build -c Release
# 產物：bin\Release\net8.0-windows\Zaixia.exe
```

殼只負責窗口與更新，下載內核需要放在同目錄的 `zaixia-core.exe`（見下方「內核」）。

### Android 客戶端

需要 JDK 17、Android SDK 35、Gradle 8.7。

```bash
cd android
./gradlew assembleRelease
# 產物：app/build/outputs/apk/release/app-release.apk
```

發布籤名走環境變量，密鑰文件不進倉庫：

```bash
export ZX_KEYSTORE=/path/to/keystore.jks
export ZX_STORE_PASS=****** ZX_KEY_ALIAS=****** ZX_KEY_PASS=******
```

調試編譯不需要籤名配置；跑 x86_64 模擬器時加 `-Pabis=x86_64` 單獨出一份測試包（正式包只發 arm64，內核 56MB，多一個 ABI 就翻倍）。

### 內核

內核源碼就在本倉庫 [`core/`](core/)，Go 編寫，`go build` 出 `zaixia-core.exe` / `zaixia-core`。桌面端與安卓端共用同一個內核，
任務欄位（`status` / `speed` / `progress` / `peers`）兩端同名同義。

```bash
cd core
git clone https://github.com/GopeedLab/gopeed ../gopeed-src   # 依賴按上遊獲取，倉庫不重複分發
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-s -w" -o zaixia-core.exe .
```

細節與 `replace` 處理見 [`core/README.md`](core/README.md)。

內核通過本地 HTTP + WebSocket 提供任務接口，殼與客戶端都只連 `127.0.0.1`，不監聽公網。

### Linux 內核版

同一份 `core/`，交叉編譯即可，產物是單文件靜態二進制——不依賴 glibc 特版本、不需要桌面環境：

```bash
cd core
CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath \
  -ldflags "-s -w -X github.com/GopeedLab/gopeed/pkg/base.Version=1.1.3" \
  -o zaixia-linux-amd64 .
```

跑起來後瀏覽器打開 `http://127.0.0.1:18930`。發布包裡附了 `start.sh`，可用 `PORT` / `ADDR` 環境變量改端口與監聽地址。

### 站點與後臺

純靜態頁 + PHP 8，無框架、無 Composer 依賴，扔到任意支持 PHP 的虛擬主機即可：

```
site/                  # 站點根目錄
├── features/          # 功能與規格（首頁拆出的詳情頁）
├── index.html         # 首頁（靜態，友鏈由後臺寫入標記區）
├── help/ download/ changelog/ blog/   # 內容頁
├── admin/             # 後臺入口（部署後請改成你自己的隨機目錄名）
└── api/               # version.json、埋點上報、搜索聚合
```

- 後臺首次訪問按提示設置管理員帳號，數據落在 SQLite（`/tmp/zaixia-data`，可改）。
- 採集與體檢走 URL 觸發的計劃任務：`admin/cron.php?k=<後臺生成的密鑰>`，因為多數虛擬主機禁用了 `exec`。
- **部署前務必**把 `site/admin/` 改成隨機目錄名（例如 `zx-a1b2c3`），這是第一層防護，密碼是第二層。

## 目錄結構

```
zaixia/
├── core/                  # 下載內核（Go）★ 三端共用，源碼在此
│   ├── main.go            # 入口 + HTTP/JSON 控制面
│   ├── store*.go          # 任務持久化、斷點續傳
│   ├── ratelimit.go       # 全局限速與調優
│   ├── peers.go upnp.go   # BT Peer 觀測、埠映射
│   ├── quark_peek.go      # 夸克分享預解析
│   └── track*.go          # 使用統計（可關）
├── desktop/               # Windows 桌面殼（C# / WPF + WebView2）
│   ├── Program.cs         # 入口、單實例、命令行參數
│   ├── ShellForm.cs       # 主窗口、導航攔截、截圖與調試參數
│   ├── FloatForm.cs       # 懸浮小窗
│   ├── LibWebForm.cs      # 資源庫窗口
│   ├── Updater.cs         # 自動更新
│   └── Backend.cs         # 內核進程拉起與健康檢查
├── android/               # Android 客戶端（Java）
│   ├── app/src/main/java/com/holin/zaixia/
│   │   ├── core/          # 內核進程管理、任務、搜索聚合
│   │   ├── ui/            # 原生界面（下載、搜索、即播、我的）
│   │   ├── player/        # ExoPlayer 邊下邊播
│   │   └── util/          # 埋點、存儲、網絡
│   └── core/              # 內核二進位落位目錄（構建時放入）
├── extension/             # 瀏覽器擴展（MV3）
├── win7/                  # Windows 7 分支（1.0.5 線，.NET Framework 4.8）
│   ├── core/              # Win7 內核源碼
│   └── desktop/           # Win7 桌面殼
├── site/                  # 官網 + 後臺
│   ├── admin/             # 後臺（PHP，單文件路由 + inc/ 面板）
│   ├── api/               # 公開接口
│   └── assets/            # 樣式、圖標、地圖數據
├── docs/                  # 架構、構建、部署文檔
└── assets/screenshot/     # 截圖
```

## 設計取捨

幾個刻意的決定，寫在前面省得被問：

1. **不做速度上限**。會員限速是行業慣例，但這個項目不靠它掙錢，所以不設。
2. **不碰隱私數據**。只採集設備型號、系統版本、匿名設備號、粗粒度地域（IP 庫本地解析，不外發第三方），不採集通訊錄、相冊、位置、剪貼板。埋點可在客戶端關閉。
3. **搜索結果不做導流**。「地址發布頁」「收藏不迷路」這類條目在服務端就被過濾掉，不佔結果位。
4. **後臺用單文件路由 + 面板分離**。虛擬主機上沒有 Composer、沒有 `exec`，能跑起來的方案就是最簡方案。
5. **安裝包不進 Git**。二進位走 Releases 與官網直鏈，倉庫只留源碼。

## 參與

- 提 Issue 請寫清楚：平臺、版本號（設置頁可複製）、復現步驟、期望結果。
- 提 PR 請一個 PR 只做一件事，涉及界面的附截圖。
- 安全問題請勿公開提 Issue，發郵件到 `imholin@foxmail.com`。

## 協議與致謝

本項目採用 **雙許可（Dual Licensing）**：

- **開源許可 · GPL-3.0-or-later**（見 [LICENSE](LICENSE)）
  個人使用、學習研究、企業內部自用、二次開發，全部免費。對外分發（含修改後再發布）必須同樣以 GPL-3.0 開源，並保留原作者署名與版權聲明。
- **商業許可**（見 [COMMERCIAL.md](COMMERCIAL.md)）
  把本項目代碼（含片段）集成進**閉源商業產品、SaaS 服務、硬體固件**而不公開原始碼的，必須另行取得商業授權。未經授權閉源商用即構成著作權侵權。

> 一句話：**個人隨便用，企業閉源用要買授權，開源分發繼續免費。**

- 內核基於 [Gopeed](https://github.com/GopeedLab/gopeed)（GPL-3.0）改造，感謝原作者。
- 地圖數據來自 [ECharts](https://echarts.apache.org/) 官方 GeoJSON，地理庫為純真 IP 庫（離線解析）。
- 圖標與界面視覺：Holin。

## 免責聲明

本項目僅提供下載傳輸能力，不存儲、不索引、不分發任何受版權保護的內容。資源檢索結果來自第三方公開索引，使用者應自行確保下載行為符合所在地法律法規與版權要求。因使用本軟體產生的任何後果由使用者自行承擔。

<div align="center">

**在下 · Zaixia** — 由 [Holin](https://github.com/zaixiaorg) 維護

</div>
