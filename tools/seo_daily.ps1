# -*- coding: utf-8 -*-
# 在下 Zaixia 官网 SEO / GEO 每日自动巡检
# 作者：Holin  2026-12
#
# 做什么：
#   1. 跑 seo_auto.py all（version.json 回填 llms、重生成 sitemap、全站审计）
#   2. 审计不达标就自动 fix（补 OG/twitter/JSON-LD/canonical/description、补 robots、重写 sitemap）
#   3. 只有本地文件内容变了才上传服务器（md5 比对，状态记在 logs\seo\.state.json）
#   4. 每天把 sitemap 的 URL 提交给 IndexNow（Bing / Yandex / Naver / Seznam）
#   5. 写日志到 F:\ai\logs\seo\yyyyMMdd.log，只留最近 30 天
#
# 用法：pwsh -NoProfile -ExecutionPolicy Bypass -File F:\ai\tools\seo_daily.ps1
# 计划任务：Zaixia-SEO-Daily，每天 03:30

$ErrorActionPreference = 'Continue'

$logDir = 'F:\ai\logs\seo'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

$py    = $null
foreach ($cand in @(
    'C:\Users\Administrator\AppData\Local\Doubao\User Data\sandbox_runtime\bases\443d029cf52a32ab98529bf54f395ce1\python\python.exe',
    'F:\ai\tools\python\python.exe',
    'F:\ai\python\python.exe',
    'python.exe'
)) {
    try {
        $ok = (& $cand -c "print('ok')" 2>&1) -join ''
        if ($ok -match 'ok') { $py = $cand; break }
    } catch { }
}
if (-not $py) {
    Add-Content -LiteralPath (Join-Path $logDir 'python-missing.log') -Value ((Get-Date -Format 'yyyy-MM-dd HH:mm:ss') + ' 找不到可用的 python，巡检跳过') -Encoding utf8
    exit 1
}
$tool  = 'F:\ai\tools\seo_auto.py'
$up    = 'F:\ai\tools\up_static.py'
$site  = 'F:\ai\projects\zaixia-site\deploy'
$stateFile = Join-Path $logDir '.state.json'

New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$logFile = Join-Path $logDir ((Get-Date -Format 'yyyyMMdd') + '.log')

function Log([string]$m) {
    Add-Content -LiteralPath $logFile -Value (('[' + (Get-Date -Format 'HH:mm:ss') + '] ' + $m)) -Encoding utf8
}

Log '--- 每日巡检开始 ---'

# 1) 全流程
$out = (& $py $tool all 2>&1) -join "`n"
Log $out

$score = 0
if ($out -match '总分 (\d+) / 100') { $score = [int]$matches[1] }
$clean = ($out -match '页面级问题 0 条') -and ($out -match 'llms 漂移 0 条') -and ($out -match 'robots 缺口 0 个')
Log ('审计结果：分数 ' + $score + '，达标=' + $clean)

# 2) 不达标自动修一次
if (-not $clean) {
    Log '发现不达标项，执行自动修复'
    $fixOut = (& $py $tool fix 2>&1) -join "`n"
    Log $fixOut
    if ($fixOut -match '总分 (\d+) / 100') { $score = [int]$matches[1] }
    $clean = ($fixOut -match '页面级问题 0 条')
}

# 3) 只上传内容真的变了的文件
$targets = @(
    @('llms.txt', ''), @('llms-full.txt', ''), @('robots.txt', ''), @('sitemap.xml', ''),
    @('index.html', ''), @('404.html', ''),
    @('changelog\index.html', 'changelog'),
    @('docs\index.html', 'docs'), @('docs\api.html', 'docs'), @('docs\architecture.html', 'docs'),
    @('docs\build.html', 'docs'), @('docs\deploy.html', 'docs'), @('docs\install.html', 'docs'),
    @('download\index.html', 'download'),
    @('features\index.html', 'features'),
    @('help\index.html', 'help'),
    @('verify\index.html', 'verify')
)
Get-ChildItem -LiteralPath $site -Filter '*.txt' -File | Where-Object { $_.Name -match '^[0-9a-f]{8,128}\.txt$' } | ForEach-Object {
    $targets += , @($_.Name, '')
}

$state = @{}
if (Test-Path -LiteralPath $stateFile) {
    try {
        $saved = Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json
        foreach ($p in $saved.PSObject.Properties) { $state[$p.Name] = $p.Value }
    } catch { Log '状态文件损坏，按空状态处理' }
}

$uploaded = 0
foreach ($t in $targets) {
    $rel = $t[0]; $dir = $t[1]
    $abs = Join-Path $site $rel
    if (-not (Test-Path -LiteralPath $abs)) { continue }
    $md5 = (Get-FileHash -LiteralPath $abs -Algorithm MD5).Hash.ToLower()
    if ($state.ContainsKey($rel) -and $state[$rel] -eq $md5) { continue }
    $r = (& $py $up $abs $dir 2>&1) -join ' '
    Log ('上传 ' + $rel + ' -> ' + $r)
    if ($r -match 'status.: true') { $state[$rel] = $md5; $uploaded++ }
}
Log ('本次上传文件数：' + $uploaded)
try {
    $state | ConvertTo-Json -Depth 3 | Set-Content -LiteralPath $stateFile -Encoding utf8
} catch { Log '状态文件写入失败' }

# 4) 提交 IndexNow（内容有变化才提交，全量 sitemap）
if ($uploaded -gt 0) {
    Log ((& $py $tool ping 2>&1) -join ' ')
} else {
    Log '内容无变化，跳过 IndexNow 提交'
}

# 5) 清理 30 天前日志
$cut = (Get-Date).AddDays(-30)
Get-ChildItem -LiteralPath $logDir -Filter '*.log' -File | Where-Object { $_.LastWriteTime -lt $cut } | ForEach-Object {
    Remove-Item -LiteralPath $_.FullName -Force
}

Log '--- 每日巡检结束 ---'
