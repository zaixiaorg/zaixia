# 在下 Zaixia · 安卓测试版构建脚本（手工 aapt2 + d8 + apksigner，不依赖 Gradle）
# 作者：Holin
# 用法：先在 F:\ai 下执行  powershell -File F:\ai\projects\zaixia-android\build.ps1

$ErrorActionPreference = 'Stop'

$Root      = 'F:\ai\projects\zaixia-android'
$Android   = 'F:\ai\tools\android'
$JDK       = "$Android\jdk"
$BT        = "$Android\sdk\build-tools\34.0.0"
$Platform  = "$Android\sdk\platforms\android-35\android.jar"
$CoreBin   = 'F:\ai\projects\zaixia-android\core\zaixia-core-android-arm64'   # Go 内核（android/arm64）
$WebDir    = 'F:\ai\projects\zaixia-core\dist'                  # 前端静态资源

$Src       = "$Root\app\src\main"
$Build     = "$Root\build"
$Out       = "$Root\out\Zaixia-1.0.1-beta-arm64.apk"

$env:JAVA_HOME = $JDK
$java  = "$JDK\bin\java.exe"
$javac = "$JDK\bin\javac.exe"
$keytool = "$JDK\bin\keytool.exe"

function Step($msg) { Write-Host "==> $msg" -ForegroundColor Cyan }

# 0. 清场
if (Test-Path $Build) { Remove-Item $Build -Recurse -Force }
New-Item -ItemType Directory -Path "$Build\gen","$Build\classes","$Build\dex","$Build\apk" -Force | Out-Null
New-Item -ItemType Directory -Path "$Root\out" -Force | Out-Null

# 1. 编译资源
Step "aapt2 compile 资源"
& "$BT\aapt2.exe" compile --dir "$Src\res" -o "$Build\res.zip"
if ($LASTEXITCODE -ne 0) { throw "aapt2 compile 失败" }

# 2. 链接资源，生成基础 APK 与 R.java
Step "aapt2 link 生成资源包与 R.java"
& "$BT\aapt2.exe" link -o "$Build\base.apk" -I $Platform --manifest "$Src\AndroidManifest.xml" -R "$Build\res.zip" --java "$Build\gen" --min-sdk-version 24 --target-sdk-version 34 --auto-add-overlay
if ($LASTEXITCODE -ne 0) { throw "aapt2 link 失败" }

# 3. 编译 Java
Step "javac 编译 Java 源码"
$javaFiles = @()
$javaFiles += (Get-ChildItem "$Build\gen" -Recurse -Filter *.java).FullName
$javaFiles += (Get-ChildItem "$Src\java" -Recurse -Filter *.java).FullName
# 不用 -bootclasspath 覆盖：lambda 需要 JDK 自带的 LambdaMetafactory，d8 会把 lambda desugar 掉
& $javac -source 8 -target 8 -encoding UTF-8 -nowarn -cp $Platform -d "$Build\classes" $javaFiles
if ($LASTEXITCODE -ne 0) { throw "javac 失败" }

# 4. dex
Step "d8 生成 classes.dex"
$classFiles = (Get-ChildItem "$Build\classes" -Recurse -Filter *.class).FullName
& "$BT\d8.bat" --lib $Platform --min-api 24 --output "$Build\dex" $classFiles
if ($LASTEXITCODE -ne 0) { throw "d8 失败" }

# 5. 组装 APK：资源包 + classes.dex + 内核二进制 + 前端资源
Step "组装 APK（dex + lib + assets）"
Copy-Item "$Build\base.apk" "$Build\apk\unsigned.apk" -Force
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$apkPath = "$Build\apk\unsigned.apk"
$zip = [System.IO.Compression.ZipFile]::Open($apkPath, 'Update')

function Add-FileToZip($zip, $entryName, $filePath) {
    $existing = $zip.GetEntry($entryName)
    if ($existing) { $existing.Delete() }
    $entry = $zip.CreateEntry($entryName, [System.IO.Compression.CompressionLevel]::Optimal)
    $es = $entry.Open()
    $fs = [System.IO.File]::OpenRead($filePath)
    $fs.CopyTo($es)
    $fs.Close()
    $es.Close()
}

Add-FileToZip $zip 'classes.dex' "$Build\dex\classes.dex"
# 内核按原生库命名放进 lib/arm64-v8a，系统安装时自动赋予执行权限
Add-FileToZip $zip 'lib/arm64-v8a/libzaixia-core.so' $CoreBin
# 前端资源一并放进 assets，便于后续替换界面不动内核
if (Test-Path $WebDir) {
    foreach ($f in Get-ChildItem $WebDir -File) {
        Add-FileToZip $zip ("assets/web/" + $f.Name) $f.FullName
    }
}
$zip.Dispose()

# 6. 对齐
Step "zipalign 对齐"
& "$BT\zipalign.exe" -p -f 4 "$apkPath" "$Build\apk\aligned.apk"
if ($LASTEXITCODE -ne 0) { throw "zipalign 失败" }

# 7. 签名（首次自动生成 Holin 测试密钥）
$ks = "$Root\zaixia-release.jks"
if (-not (Test-Path $ks)) {
    Step "生成签名密钥（一次性，之后复用）"
    & $keytool -genkeypair -v -keystore $ks -alias zaixia -keyalg RSA -keysize 2048 -validity 10000 `
        -storepass zaixia2026 -keypass zaixia2026 `
        -dname "CN=Holin, OU=Zaixia, O=Zaixia, L=Wenzhou, ST=Zhejiang, C=CN"
    if ($LASTEXITCODE -ne 0) { throw "keytool 失败" }
}

Step "apksigner 签名"
& "$BT\apksigner.bat" sign --ks $ks --ks-key-alias zaixia --ks-pass pass:zaixia2026 --key-pass pass:zaixia2026 `
    --out $Out "$Build\apk\aligned.apk"
if ($LASTEXITCODE -ne 0) { throw "apksigner 失败" }

Step "校验签名"
& "$BT\apksigner.bat" verify --verbose $Out | Select-Object -First 8

$apk = Get-Item $Out
Write-Host ""
Write-Host ("APK: {0}" -f $apk.FullName) -ForegroundColor Green
Write-Host ("体积: {0:N2} MB" -f ($apk.Length / 1MB)) -ForegroundColor Green
Write-Host ("MD5:  {0}" -f (Get-FileHash $Out -Algorithm MD5).Hash.ToLower()) -ForegroundColor Green
