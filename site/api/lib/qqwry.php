<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​​‌​‌‌‌‌​‌‌‌​​​‌​‌‌‌​​​‌​‌‌‌​‌‌‌​‌‌‌​​‌​​‌‌‌‌​​‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 纯真 IP 库（QQWry.dat）读取器
 * Holin 2026-12
 *
 * 为什么换掉 ip-api：
 *  1. 外网接口 45 次/分钟就限流，后台「补地理」一跑就 429，页面上就会出现一片空白
 *  2. 每台设备首见都要多打一次 HTTP，埋点延迟平白多几百毫秒
 *  3. 国外接口对国内 IP 的省市粒度本来就粗，还经常把联通标成电信
 * 本地库是纯内存二分，0 网络、0 延迟、547,698 条网段，国内到市、国外到国家。
 *
 * 数据结构（.dat 是二进制，非文本）：
 *  [0-3] 第一索引区偏移  [4-7] 最后索引区偏移
 *  索引区每条 7 字节：4 字节起始 IP（小端）+ 3 字节记录偏移
 *  记录区：1 字节标志（0=直接字符串 1/2=重定向到别处）
 */
declare(strict_types=1);

final class QQWry
{
    private const CANDIDATES = [
        '/tmp/zaixia-data/qqwry.dat',
        '/www/wwwroot/www.zaixia.org/download/.qqwry.dat',
    ];

    private static ?self $inst = null;
    private static bool $tried = false;

    /** @var resource|null */
    private $fp = null;
    private int $first = 0;
    private int $last  = 0;
    private int $count = 0;
    private string $file = '';

    private function __construct(string $file)
    {
        $fp = @fopen($file, 'rb');
        if (!$fp) return;
        $this->fp    = $fp;
        $this->file  = $file;
        $head = (string)fread($fp, 8);
        if (strlen($head) < 8) { fclose($fp); $this->fp = null; return; }
        $a = unpack('Vfirst/Vlast', $head);
        $this->first = (int)$a['first'];
        $this->last  = (int)$a['last'];
        $this->count = (int)(($this->last - $this->first) / 7) + 1;
    }

    /** 单例：一个请求里只开一次文件 */
    public static function get(): ?self
    {
        if (self::$inst instanceof self) return self::$inst;
        if (self::$tried) return null;
        self::$tried = true;

        foreach (self::CANDIDATES as $f) {
            if (!is_file($f)) continue;
            $o = new self($f);
            if ($o->ok()) { self::$inst = $o; return $o; }
        }
        return null;
    }

    public function ok(): bool
    {
        return $this->fp !== null && $this->count > 0;
    }

    public function meta(): array
    {
        return ['file' => $this->file, 'segments' => $this->count, 'bytes' => $this->fp ? (int)@filesize($this->file) : 0];
    }

    /**
     * 查一个 IPv4。
     * @return array{country:string,province:string,city:string,isp:string,area:string,ip:string}|null
     */
    public function lookup(string $ip): ?array
    {
        if (!$this->ok()) return null;
        $ipNum = ip2long($ip);
        if ($ipNum === false) return null;
        $ipNum = (int)sprintf('%u', $ipNum);

        // 二分：找最后一个 start <= ipNum 的段
        $lo = 0; $hi = $this->count - 1; $hit = -1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $start = $this->readStart($mid);
            if ($ipNum < $start) {
                $hi = $mid - 1;
            } else {
                $hit = $mid;
                $lo  = $mid + 1;
            }
        }
        if ($hit < 0) return null;

        $rec = $this->readOffset3($this->first + $hit * 7 + 4);
        if ($rec <= 0) return null;

        [$countryRaw, $areaRaw] = $this->readRecord($rec);
        $countryRaw = $this->gbk($countryRaw);
        $areaRaw    = $this->gbk($areaRaw);

        $parsed = $this->split($countryRaw, $areaRaw);
        $parsed['area'] = trim(preg_replace('/\s+/', ' ', $countryRaw . ' ' . $areaRaw) ?? '');
        $parsed['ip']   = $ip;
        return $parsed;
    }

    private function readStart(int $index): int
    {
        fseek($this->fp, $this->first + $index * 7);
        $b = (string)fread($this->fp, 4);
        if (strlen($b) < 4) return 0;
        $v = unpack('V', $b);
        return (int)sprintf('%u', $v[1]);
    }

    private function readOffset3(int $pos): int
    {
        fseek($this->fp, $pos);
        $b = (string)fread($this->fp, 3);
        if (strlen($b) < 3) return 0;
        return ord($b[0]) + (ord($b[1]) << 8) + (ord($b[2]) << 16);
    }

    /** 从 pos 读 C 字符串（GBK 原样返回），上限 200 字节防跑飞 */
    private function readCStr(int $pos): string
    {
        fseek($this->fp, $pos);
        $out = '';
        while (!feof($this->fp) && strlen($out) < 200) {
            $c = (string)fread($this->fp, 1);
            if ($c === '' || $c === "\0") break;
            $out .= $c;
        }
        return $out;
    }

    /**
     * 记录区结构（实测本库）：
     *   [4B 起始IP][1B 标志][3B 字符串偏移]
     * 标志 1/2 表示真实内容在偏移处，字符串区是「国家–省–市\0描述\0」两段。
     */
    private function readRecord(int $rec): array
    {
        fseek($this->fp, $rec + 4);
        $b = (string)fread($this->fp, 1);
        if ($b === '') return ['', ''];

        $flag = ord($b[0]);
        if ($flag === 1 || $flag === 2) {
            $p = $this->readOffset3($rec + 5);
            if ($p <= 0) return ['', ''];
            $country = $this->readCStr($p);
            $area    = $this->readCStr($p + strlen($country) + 1);
            return [$country, $area];
        }

        // 少数内联记录：字符串直接跟在头后面
        $country = $this->readCStr($rec + 5);
        $area    = $this->readCStr($rec + 5 + strlen($country) + 1);
        return [$country, $area];
    }

    private function gbk(string $s): string
    {
        if ($s === '' || !preg_match('/[\x80-\xff]/', $s)) return $s;
        // 用 GB18030 而不是 GBK：分隔符 –（U+2013）落在 GBK 扩展区，GBK 会转成乱码
        $r = @iconv('GB18030', 'UTF-8//IGNORE', $s);
        return $r === false ? $s : $r;
    }

    /* ---------- 拆成 国/省/市/运营商 ---------- */

    private const ISPS = [
        '电信', '联通', '移动', '铁通', '广电', '教育网', '长城宽带', '鹏博士',
        '歌华', '方正宽带', '中电华通', '阿里云', '腾讯云', '华为云', '百度云',
        '金山云', '亚马逊', '微软', '谷歌', 'Cloudflare', 'DigitalOcean',
        'Linode', 'Vultr', 'OVH', 'Hetzner', 'AWS', 'Azure', 'GCP', 'Oracle',
        'Akamai', 'Fastly', 'CN2', 'BGP', 'IDC',
    ];

    /** @return array{country:string,province:string,city:string,isp:string} */
    private function split(string $countryRaw, string $areaRaw): array
    {
        $out = ['country' => '', 'province' => '', 'city' => '', 'isp' => ''];
        $raw = trim($countryRaw);
        if ($raw === '') return $out;

        if (preg_match('/^(局域网|本机地址|保留地址|未知|IANA|纯真)/u', $raw)) {
            $out['country'] = '内网';
            $out['isp'] = $this->pickIsp($raw . ' ' . $areaRaw);
            return $out;
        }

        // 库里用 – (en dash) 分层，老记录也有用空格或连字符的
        $parts = preg_split('/[–—\-]+|\s{2,}/u', $raw) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static fn($s) => $s !== ''));
        if (!$parts) return $out;

        $out['country'] = $parts[0];
        if (isset($parts[1])) $out['province'] = $parts[1];
        if (isset($parts[2])) $out['city'] = $parts[2];
        if (isset($parts[3]) && $out['city'] !== '' && mb_strlen($parts[3]) <= 12) {
            $out['city'] .= $parts[3];
        }

        if ($out['country'] === '中国') {
            $out['province'] = (string)preg_replace(
                '/(省|市|自治区|特别行政区|壮族自治区|回族自治区|维吾尔自治区)$/u', '', $out['province']);
            $out['city'] = (string)preg_replace('/(市|地区|自治州|盟|县)$/u', '', $out['city']);
            if ($out['city'] === '' && in_array($out['province'], ['北京', '天津', '上海', '重庆'], true)) {
                $out['city'] = $out['province'];
            }
        } else {
            // 国外：把「国家」之后剩余的文本按州/省/市/县/郡截一刀，
            // 挡住 "美国 加利福尼亚州洛杉矶Sharktech数据中心" 这种把机房名也塞进省里的写法
            $tail = trim((string)mb_substr($raw, mb_strlen($out['country'])));
            $tail = ltrim($tail, " –—-");
            if ($out['province'] === '' && $tail !== '') {
                if (preg_match('/^(.{2,14}?(?:州|省|市|县|郡|区))/u', $tail, $m)) {
                    $out['province'] = $m[1];
                } else {
                    $out['province'] = mb_substr($tail, 0, 14);
                }
            }
        }

        $out['isp'] = $this->pickIsp($raw . ' ' . $areaRaw);
        return $out;
    }

    private function pickIsp(string $all): string
    {
        foreach (self::ISPS as $s) {
            if (mb_stripos($all, $s) !== false) return $s;
        }
        return '';
    }
}
