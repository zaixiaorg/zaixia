# 部署

站点是「静态 HTML + 少量 PHP」，没有框架、没有 Composer、没有常驻进程，任何支持 PHP 8 的虚拟主机都能跑。

## 1. 目录落位

```
站点根目录/
├── index.html          # 首页（静态，友链由后台写入 <!--links--> 标记区）
├── style.css  app.js
├── 404.html
├── help/ download/ changelog/ blog/ feedback/ verify/ icons/
├── download/           # 安装包（不进 Git，单独上传）
├── api/                # version.json、埋点上报、搜索聚合
└── <随机目录>/          # 后台，见第 3 节
```

## 2. 后台目录必须改名

仓库里的目录叫 `site/admin/`，**上线前必须改成一个只有你知道的随机串**，例如 `zx-a1b2c3`：

```bash
mv site/admin site/zx-a1b2c3
```

后台代码内部的所有跳转都基于「当前目录」，改名不需要改代码。

> 这是第一层防护：扫描器每天都在扫 `/admin/`。密码是第二层。

## 3. 首次登录

1. 打开 `https://你的域名/<随机目录>/`
2. 按页面提示创建管理员账号（数据层初始化时会生成一个一次性引导口令，写在页面提示里）
3. 登录后立即在「设置」里改密码、开启二次确认

管理员密码以 `password_hash` 存储，库里没有明文。

## 4. 数据目录

默认落在 `/tmp/zaixia-data`（SQLite + JSON）。如果主机 `/tmp` 会被清理，改成站点根目录之外的固定路径：

```php
// site/<随机目录>/inc/boot.php
const DATA_DIR = '/home/youruser/zaixia-data';
```

目录权限 `0750`，属主与 PHP-FPM 用户一致。备份 = 打包这个目录。

## 5. 定时任务

虚拟主机普遍禁用 `exec`，所以定时任务走 URL 触发：

```
# 每天 06:20 采集素材
https://你的域名/<随机目录>/cron.php?k=<后台生成的密钥>

# 每天 07:10 资源库体检（dry=1 只统计不写库）
https://你的域名/<随机目录>/cron.php?job=libprobe&k=<同一把密钥>
```

密钥在「后台 → 素材库」页底部生成与重置，重置后记得同步改计划任务地址。

## 6. 更新发版

1. 本地改 `site/api/version.json`：`version`、`code`、`size`、`md5`、`notes`
2. 安装包上传到 `download/`
3. 上传 `index.html`、`download/index.html`、`changelog/index.html` 三处版本串
4. 验证：

```bash
curl -s https://你的域名/api/version.json | head -20
curl -sI https://你的域名/download/包名.zip | grep -i content-length
```

`content-length` 必须等于 `version.json` 里的 `size`，否则客户端会判定包损坏。

## 7. 安全基线

- 后台目录随机化 + `admin` 目录禁止目录列表（`Options -Indexes`）
- `robots.txt` 里 `Disallow: /<随机目录>/`，并给后台加 `X-Robots-Tag: noindex`
- 上传目录（`download/`）只允许静态读取，禁止执行 PHP
- 数据库文件不在 Web 根内
- 开启 HTTPS，HSTS 一年
- 后台登录失败 5 次锁 10 分钟（代码内置）
