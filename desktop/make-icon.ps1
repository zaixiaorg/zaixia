Add-Type -AssemblyName System.Drawing

$sizes = @(256, 64, 48, 32, 16)
$pngs = @{}

foreach ($s in $sizes) {
    $bmp = New-Object System.Drawing.Bitmap $s, $s
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.Clear([System.Drawing.Color]::Transparent)

    # 深色圆角底板
    $rad = [Math]::Max(3.0, $s * 0.22)
    $d = $rad * 2
    $w = $s - 1.0
    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $path.AddArc(0, 0, $d, $d, 180, 90)
    $path.AddArc($w - $d, 0, $d, $d, 270, 90)
    $path.AddArc($w - $d, $w - $d, $d, $d, 0, 90)
    $path.AddArc(0, $w - $d, $d, $d, 90, 90)
    $path.CloseFigure()
    $bg = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 12, 17, 23))
    $g.FillPath($bg, $path)

    $cx = $s / 2.0

    # 上方琥珀菱形
    $cy = $s * 0.40
    $k = $s * 0.30
    $rect = New-Object System.Drawing.RectangleF ($cx - $k), ($cy - $k), ($k * 2), ($k * 2)
    $grad = New-Object System.Drawing.Drawing2D.LinearGradientBrush $rect, ([System.Drawing.Color]::FromArgb(255, 255, 199, 97)), ([System.Drawing.Color]::FromArgb(255, 224, 138, 0)), 45.0
    $pts = @(
        [System.Drawing.PointF]::new($cx, ($cy - $k)),
        [System.Drawing.PointF]::new(($cx + $k * 0.78), ($cy - $k * 0.30)),
        [System.Drawing.PointF]::new($cx, ($cy + $k * 0.38)),
        [System.Drawing.PointF]::new(($cx - $k * 0.78), ($cy - $k * 0.30))
    )
    $g.FillPolygon($grad, $pts)

    # 下方青色菱形
    $cy2 = $s * 0.68
    $k2 = $s * 0.20
    $cyan = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(200, 45, 212, 191))
    $pts2 = @(
        [System.Drawing.PointF]::new($cx, ($cy2 - $k2)),
        [System.Drawing.PointF]::new(($cx + $k2 * 0.8), $cy2),
        [System.Drawing.PointF]::new($cx, ($cy2 + $k2)),
        [System.Drawing.PointF]::new(($cx - $k2 * 0.8), $cy2)
    )
    $g.FillPolygon($cyan, $pts2)

    # 两侧横纹
    $lw = [Math]::Max(1.2, $s * 0.035)
    $penC = New-Object System.Drawing.Pen ([System.Drawing.Color]::FromArgb(235, 45, 212, 191)), $lw
    $penA = New-Object System.Drawing.Pen ([System.Drawing.Color]::FromArgb(235, 245, 165, 36)), $lw
    $g.DrawLine($penC, ($s * 0.09), ($s * 0.42), ($s * 0.25), ($s * 0.42))
    $g.DrawLine($penA, ($s * 0.75), ($s * 0.42), ($s * 0.91), ($s * 0.42))

    $g.Dispose()
    $ms = New-Object System.IO.MemoryStream
    $bmp.Save($ms, [System.Drawing.Imaging.ImageFormat]::Png)
    $pngs[$s] = $ms.ToArray()
    $bmp.Dispose()
}

# 组装 ICO（PNG 压缩格式，Vista+ 支持）
$out = New-Object System.IO.MemoryStream
$bw = New-Object System.IO.BinaryWriter($out)
$bw.Write([UInt16]0)
$bw.Write([UInt16]1)
$bw.Write([UInt16]$sizes.Count)

$offset = 6 + 16 * $sizes.Count
foreach ($s in $sizes) {
    $data = $pngs[$s]
    $dim = 0
    if ($s -lt 256) { $dim = $s }
    $bw.Write([Byte]$dim)
    $bw.Write([Byte]$dim)
    $bw.Write([Byte]0)
    $bw.Write([Byte]0)
    $bw.Write([UInt16]1)
    $bw.Write([UInt16]32)
    $bw.Write([UInt32]$data.Length)
    $bw.Write([UInt32]$offset)
    $offset += $data.Length
}
foreach ($s in $sizes) { $bw.Write($pngs[$s]) }
$bw.Flush()

[IO.File]::WriteAllBytes((Join-Path $PSScriptRoot 'app.ico'), $out.ToArray())
$bw.Dispose()
$preview = Join-Path (Split-Path $PSScriptRoot -Parent) 'assets\icon-preview.png'
if(-not (Test-Path (Split-Path $preview -Parent))){ New-Item -ItemType Directory -Path (Split-Path $preview -Parent) -Force | Out-Null }
[IO.File]::WriteAllBytes($preview, $pngs[256])
"ICO_OK " + [math]::Round((Get-Item (Join-Path $PSScriptRoot 'app.ico')).Length / 1KB, 1) + " KB"
