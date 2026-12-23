# 在下 Zaixia 安卓端构建入口
# 作者：Holin
# 用法：.\gbuild.ps1 assembleRelease   /   .\gbuild.ps1 assembleDebug   /   .\gbuild.ps1 clean

$ErrorActionPreference = 'Stop'

$env:JAVA_HOME        = 'F:\ai\tools\android\jdk'
$env:ANDROID_HOME     = 'F:\ai\tools\android\sdk'
$env:ANDROID_SDK_ROOT = 'F:\ai\tools\android\sdk'
$env:GRADLE_USER_HOME = 'F:\ai\tools\gradle-home'   # 缓存也落在 F 盘，不碰 C 盘
$env:PATH             = "$env:JAVA_HOME\bin;$env:PATH"

Set-Location 'F:\ai\projects\zaixia-android'

# 注意：单元素数组会被 PowerShell 自动展开成标量，aste splatting 时会被按字符拆开，
# 所以这里显式声明成 [string[]]，再拼上公共参数。
[string[]]$tasks = @()
if ($args.Count -gt 0) {
    $tasks = [string[]]$args
} else {
    $tasks = @('assembleRelease')
}
$tasks += @('--no-daemon', '--console=plain', '--stacktrace')

& 'F:\ai\tools\gradle-8.7\bin\gradle.bat' @tasks
exit $LASTEXITCODE
