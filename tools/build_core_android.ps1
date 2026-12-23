# Zaixia android core cross-build (author: Holin)
# MUST use -buildmode=pie so the ELF has PT_INTERP (/system/bin/linker64) and Entry != 0.
# A c-shared build has Entry=0 and no INTERP: ProcessBuilder cannot exec it.
# Usage: powershell -NoProfile -File F:\ai\tools\build_core_android.ps1 -Abi arm64 -Ver 1.3.10
param(
    [ValidateSet('arm64', 'x86_64')][string]$Abi = 'arm64',
    [string]$Ver = '1.3.10'
)
$ErrorActionPreference = 'Stop'

$NDK    = 'F:\ai\tools\android\sdk\ndk\27.0.12077973\toolchains\llvm\prebuilt\windows-x86_64\bin'
$GO     = 'F:\ai\tools\go\bin\go.exe'
$SRC    = 'F:\ai\projects\zaixia-core'
$OUTDIR = 'F:\ai\projects\zaixia-android\core'

$env:GOCACHE = 'F:\ai\tools\go-build-cache'
$env:GOFLAGS = '-mod=mod'
$env:CGO_ENABLED = '1'
$env:CGO_LDFLAGS = '-landroid -llog'
$env:GOOS = 'android'

if ($Abi -eq 'arm64') {
    $env:GOARCH = 'arm64'
    $env:CC  = "$NDK\aarch64-linux-android24-clang.cmd"
    $env:CXX = "$NDK\aarch64-linux-android24-clang++.cmd"
    $suffix = 'arm64'
} else {
    $env:GOARCH = 'amd64'
    $env:CC  = "$NDK\x86_64-linux-android24-clang.cmd"
    $env:CXX = "$NDK\x86_64-linux-android24-clang++.cmd"
    $suffix = 'x86_64'
}
$env:AR = "$NDK\llvm-ar.exe"

New-Item -ItemType Directory -Path $OUTDIR -Force | Out-Null
$out = Join-Path $OUTDIR "zaixia-core-android-$suffix"

Push-Location $SRC
try {
    & $GO build -buildmode=pie -trimpath -ldflags "-s -w -X main.buildVer=$Ver" -o $out .
    if ($LASTEXITCODE -ne 0) { throw "go build failed: $Abi" }
} finally {
    Pop-Location
}

$f = Get-Item $out
$re = "$NDK\llvm-readelf.exe"
$hdr = (& $re -h $out | Select-String -Pattern 'Entry point').ToString()
$itp = (& $re -l $out | Select-String -Pattern 'Requesting program interpreter').ToString()
Write-Host "OUT : $($f.FullName)"
Write-Host "SIZE: $($f.Length) bytes"
Write-Host "HDR : $hdr"
Write-Host "ITP : $itp"
if ($hdr -match '0x0\s*$' -or [string]::IsNullOrWhiteSpace($itp)) {
    throw "ELF check failed: not an executable PIE (entry=0 or missing INTERP)"
}
Write-Host "ELF OK: executable PIE" -ForegroundColor Green
