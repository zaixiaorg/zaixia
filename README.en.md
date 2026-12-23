<div align="center">

<img src="https://www.zaixia.org/assets/screenshot/logo.png" width="96" alt="Zaixia">

[简体中文](README.md) · [繁體中文](README.zh-TW.md) · **English**

# Zaixia (在下)

**Leave the downloading to Zaixia.**

An open-source, multi-protocol downloader that takes the whole job seriously

Windows desktop · Android app · Linux build · browser extension · website & content admin

[Website](https://www.zaixia.org) · [Download](https://www.zaixia.org/download/) · [Changelog](https://www.zaixia.org/changelog/) · [Help](https://www.zaixia.org/help/)

<p>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-2563EB" alt="license"></a>
  <a href="https://github.com/zaixiaorg/zaixia/stargazers"><img src="https://img.shields.io/github/stars/zaixiaorg/zaixia?color=2563EB" alt="stars"></a>
  <img src="https://img.shields.io/badge/platform-Windows%20%7C%20Android%20%7C%20Linux%20%7C%20Chrome-2563EB" alt="platform">
</p>
</div>

---

## What this is

Zaixia started as a downloader I built for myself. After enough polishing it became what it is today: **a multi-protocol download tool with no artificial speed caps, no ads, and no premium tier**, shipped with its own website and content admin.

The downloader market is not short of options. What it lacks is two things: **speed that is not deliberately throttled**, and **getting from "I want this" to a working task in one step**. Those two points drive every trade-off here:

- Downloads are never throttled by the app. Speed is limited only by your bandwidth and swarm health.
- You do not have to hop between sites to find something: magnet search, stream-before-finished, and the resource library all live inside the search page.

The project has four parts, all in this repository:

| Module | Stack | What it does |
|---|---|---|
| `desktop/` | C# / .NET 8 + WebView2 | Windows shell: window, floating widget, tray, auto-update |
| `android/` | Java 17 + Media3 | Android app: native UI, stream while downloading, one-tap search |
| `extension/` | Manifest V3 | Browser extension: link sniffing and download takeover |
| `site/` | Static HTML + PHP 8 | Website pages + content admin (articles, dashboard, media library, push) |

> The download engine (BT/DHT/ED2K/concurrent HTTP) is fully included under [`core/`](core/), and the Windows 7 branch lives in [`win7/`](win7/). Build instructions are in each directory's README. The engine is derived from [Gopeed](https://github.com/GopeedLab/gopeed) with substantial changes, so **the whole repository is GPL-3.0**, see [LICENSE](LICENSE).

## Features

**Downloading**

- Protocols: HTTP / HTTPS, BitTorrent, magnet links, cloud-drive share links
- Concurrent multi-task downloads, chunked transfer, resume, automatic retry
- Per-task speed limit switch (unlimited by default), seeding control, bulk tracker import
- Stream while downloading: on Android the player opens the partially downloaded video directly

**Finding things**

- One-tap search: aggregated magnet search (BitSearch / Knaben, multi-source)
- Three tabs over the same result set: magnet download, watch online, resource library
- External jump: built-in entries for common magnet sites, opened in your system browser — the site never proxies other people's pages
- Resource library: entries carry health info (seeders, playable or not), dead links flagged automatically
- In-site search hotwords: real queries typed into the client search box, aggregated over the last 7 days (10-minute cache). The dashboard ranking and the search suggestions share one source; no third-party charts are mirrored

**Desktop experience**

- Floating widget: pinned top-right, live speed and progress
- Browser takeover: clicking a magnet or direct link hands it to Zaixia, no copy-paste
- Auto-update: delta verification, silent replacement, no repeated prompts

**Content site**

- Website: product page, download page, help center, changelog, long-tail blog posts
- Admin: article management, app dashboard (online/geo/device model/version/events), media library (RSS collection with relevance filtering), targeted push, messages, friend links

## Screenshots

The homepage is conclusion-first — positioning, three selling points, download entry, and an open-source trust bar. The capability matrix, specs, throughput, UI, plugins and FAQ now live on the [Features & Specs](https://www.zaixia.org/features/) page.

| Windows desktop | Android app |
|---|---|
| <img src="https://www.zaixia.org/assets/screenshot/desktop.png" width="420"> | <img src="https://www.zaixia.org/assets/screenshot/android.png?v=20261224" width="220"> |

Android 1.3.12, captured on a 1080×2340 device (left to right: aggregated search, watch-while-downloading, settings):

<img src="https://www.zaixia.org/assets/screenshot/android-flows.png?v=20261224" width="860">

Episode picking for series and multi-episode anime: one task, switch episodes without waiting for the whole season (the shot shows a 3-episode task with per-episode size):

<img src="https://www.zaixia.org/assets/screenshot/android-series.png?v=20261224" width="300">

Homepage (conclusion-first after the redesign; the full capability matrix and specs live on the [Features & Specs](https://www.zaixia.org/features/) page):

<img src="https://www.zaixia.org/assets/screenshot/homepage.png" width="860">

Admin dashboard (devices, geography, events, version spread on one screen):

<img src="https://www.zaixia.org/assets/screenshot/admin-dashboard.png" width="860">

## Quick start

If you do not want to build anything, grab a release. Two channels, identical files:

- **[GitHub Releases](https://github.com/zaixiaorg/zaixia/releases/latest)** — best for direct and international downloads
- **[Website download page](https://www.zaixia.org/download/)** — faster from mainland China

| Platform | File | GitHub | Website |
| --- | --- | --- | --- |
| Windows 10 / 11 (x64) | Zaixia-1.1.7-win64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.1.7/Zaixia-1.1.7-win64.zip) | [Site](https://www.zaixia.org/download/Zaixia-1.1.7-win64.zip) |
| Windows 7 SP1 (x64) | Zaixia-1.0.8-win7-x64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.0.8/Zaixia-1.0.8-win7-x64.zip) | [Site](https://www.zaixia.org/download/Zaixia-1.0.8-win7-x64.zip) |
| Android 7.0+ (arm64) | Zaixia-1.3.12-arm64.apk | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.3.12/Zaixia-1.3.12-arm64.apk) | [Site](https://www.zaixia.org/download/Zaixia-1.3.12-arm64.apk) |
| Chrome / Edge 88+ | Zaixia-BrowserExt-1.1.0.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/ext-v1.1.0/Zaixia-BrowserExt-1.1.0.zip) | [Site](https://www.zaixia.org/download/Zaixia-BrowserExt-1.1.0.zip) |
| Linux x86_64 (static build) | zaixia-linux-amd64.tar.gz | [Releases](https://github.com/zaixiaorg/zaixia/releases/latest) | [Site](https://www.zaixia.org/download/zaixia-linux-amd64.tar.gz) |

Version manifest used by the auto-updater: `https://www.zaixia.org/api/version.json`

## Building from source

### Windows shell

Requires the .NET 8 SDK and the WebView2 Runtime (bundled with Windows 10/11).

```powershell
cd desktop
dotnet build -c Release
# output: bin\Release\net8.0-windows\Zaixia.exe
```

The shell only handles the window and updates. The engine must sit next to it as `zaixia-core.exe` (see Engine below).

### Android app

Requires JDK 17, Android SDK 35, Gradle 8.7.

```bash
cd android
./gradlew assembleRelease
# output: app/build/outputs/apk/release/app-release.apk
```

Release signing comes from environment variables; the keystore never enters the repo:

```bash
export ZX_KEYSTORE=/path/to/keystore.jks
export ZX_STORE_PASS=****** ZX_KEY_ALIAS=****** ZX_KEY_PASS=******
```

Debug builds need no signing config. To run on an x86_64 emulator, build a separate test APK with `-Pabis=x86_64` — official builds ship arm64 only, since the engine is 56 MB and every extra ABI doubles the size.

### Engine

The engine source is [`core/`](core/), written in Go; `go build` produces `zaixia-core.exe` / `zaixia-core`. Desktop and Android share the same engine, so task fields (`status` / `speed` / `progress` / `peers`) mean exactly the same thing on both ends.

```bash
cd core
git clone https://github.com/GopeedLab/gopeed ../gopeed-src   # dependency fetched from upstream, not redistributed here
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-s -w" -o zaixia-core.exe .
```

Details and `replace` handling: [`core/README.md`](core/README.md).

The engine exposes its task API over local HTTP + WebSocket. Shells and clients only connect to `127.0.0.1`; nothing listens publicly.

### Linux build

Same `core/`, cross-compiled. The output is a single static binary — no specific glibc version, no desktop environment required:

```bash
cd core
CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath \
  -ldflags "-s -w -X github.com/GopeedLab/gopeed/pkg/base.Version=1.1.3" \
  -o zaixia-linux-amd64 .
```

Then open `http://127.0.0.1:18930`. The release bundle ships `start.sh`; use `PORT` / `ADDR` to change the port and bind address.

### Website and admin

Plain static pages plus PHP 8 — no framework, no Composer dependencies. Drop it on any PHP-capable host:

```
site/                  # document root
├── index.html         # homepage (static; friend links written by the admin)
├── help/ download/ changelog/ blog/   # content pages
├── admin/             # admin entry (rename to a random directory after deployment)
└── api/               # version.json, telemetry, search aggregation
```

- The admin asks you to create the first account on first visit. Data lives in SQLite (`/tmp/zaixia-data`, configurable).
- Collection and health checks run as URL-triggered cron jobs: `admin/cron.php?k=<key>` — most shared hosts disable `exec`.
- **Before deploying**, rename `site/admin/` to something random (e.g. `zx-a1b2c3`). That is the first layer of protection; the password is the second.

## Repository layout

```
zaixia/
├── core/                  # download engine (Go) ★ shared by all clients
│   ├── main.go            # entry + HTTP/JSON control plane
│   ├── store*.go          # task persistence, resume
│   ├── ratelimit.go       # global rate limiting and tuning
│   ├── peers.go upnp.go   # BT peer observation, port mapping
│   ├── quark_peek.go      # Quark share pre-parser
│   └── track*.go          # usage telemetry (can be disabled)
├── desktop/               # Windows shell (C# / WPF + WebView2)
│   ├── Program.cs         # entry, single instance, CLI args
│   ├── ShellForm.cs       # main window, navigation interception
│   ├── FloatForm.cs       # floating widget
│   ├── LibWebForm.cs      # resource library window
│   ├── Updater.cs         # auto-update
│   └── Backend.cs         # engine process and health checks
├── android/               # Android app (Java)
│   ├── app/src/main/java/com/holin/zaixia/
│   │   ├── core/          # engine process, tasks, search aggregation
│   │   ├── ui/            # native UI (downloads, search, player, profile)
│   │   ├── player/        # ExoPlayer stream-while-downloading
│   │   └── util/          # telemetry, storage, network
│   └── core/              # engine binary drop-in location
├── extension/             # browser extension (MV3)
├── win7/                  # Windows 7 branch (1.0.5 line, .NET Framework 4.8)
│   ├── core/              # Win7 engine source
│   └── desktop/           # Win7 shell
├── site/                  # website + admin
│   ├── admin/             # admin (PHP, single-file router + inc/ panels)
│   ├── api/               # public endpoints
│   └── assets/            # styles, icons, map data
├── docs/                  # architecture, build, deployment docs
└── assets/screenshot/     # screenshots
```

## Design decisions

A few deliberate choices, written down so nobody has to ask:

1. **No speed caps.** Throttling free users is the industry norm; this project does not earn money that way, so there is none.
2. **No private data.** Only device model, OS version, an anonymous device id and coarse region are collected (IP resolved locally, never sent to a third party). No contacts, photos, location or clipboard. Telemetry can be disabled in the client.
3. **No search-result funneling.** "New address page" and "bookmark us" style entries are filtered server-side and never occupy a result slot.
4. **Single-file router with separated panels in the admin.** No Composer, no `exec` on shared hosting — the simplest thing that runs is the right thing.
5. **No binaries in Git.** Builds ship through Releases and the site's direct links; the repo keeps source only.

## Contributing

- Issues: state platform, version (copyable from the settings page), reproduction steps and expected result.
- PRs: one concern per PR; include screenshots for UI changes.
- Security: do not open a public issue. Email `imholin@foxmail.com`.

## License

This project uses **dual licensing**:

- **Open source · GPL-3.0-or-later** (see [LICENSE](LICENSE))
  Personal use, study, internal enterprise use and further development are all free. Any redistribution (including modified versions) must stay GPL-3.0 and keep the original author's attribution and copyright notice.
- **Commercial license** (see [COMMERCIAL.md](COMMERCIAL.md))
  Integrating this code (including fragments) into **closed-source commercial products, SaaS offerings or hardware firmware** without publishing your source requires a separate commercial license. Closed-source commercial use without one is copyright infringement.

> In one line: **free for individuals, buy a license for closed-source commercial use, free to redistribute under GPL.**

- Engine derived from [Gopeed](https://github.com/GopeedLab/gopeed) (GPL-3.0) — thanks to the original authors.
- Map data from [ECharts](https://echarts.apache.org/) official GeoJSON; geo database is the offline Chunzhen IP library.
- Icons and visual design: Holin.

## Disclaimer

This project provides transfer capability only. It does not store, index or distribute any copyrighted content. Search results come from third-party public indexes; users are responsible for ensuring their downloads comply with local law and copyright requirements. Any consequence of using this software rests with the user.

<div align="center">

**Zaixia (在下)** — maintained by [Holin](https://github.com/zaixiaorg)

</div>
