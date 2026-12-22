<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​‌‌​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌​​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
require_once __DIR__ . '/boot.php';

/**
 * 订阅源解析
 *
 * 支持三种：RSS 2.0 / Atom / GitHub Releases JSON。
 * 不用 SimplePie、不用 Composer——服务器没有 shell，装不了依赖。
 * SimpleXML 走 libxml 内部错误抑制，源站 XML 有脏字符也不会 500。
 */

/** 抓取远端内容，失败返回 null */
function feed_get(string $url, int $timeout = 12): ?string
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; ZaixiaCMS/1.0; +https://www.zaixia.org/)',
        CURLOPT_HTTPHEADER     => [
            'Accept: application/rss+xml, application/atom+xml, application/xml, application/json, text/xml, */*',
            'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        ],
    ]);
    $raw  = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    if ($raw === false || $raw === '' || $code >= 400) {
        return null;
    }
    return (string)$raw;
}

/** 去标签、解实体、压空白、按字数截断 */
function feed_clean(string $s, int $max = 280): string
{
    if ($s === '') {
        return '';
    }
    $s = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $s) ?? $s;
    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // 清掉 emoji 与符号区：release notes 里这些符号会把摘要彻底淹掉
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]/u', '', $s) ?? $s;
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    $s = trim($s);
    if ($max > 0 && mb_strlen($s, 'UTF-8') > $max) {
        $s = mb_substr($s, 0, $max, 'UTF-8') . '…';
    }
    return $s;
}

/**
 * GitHub release notes 专用清洗
 *
 * 上游的 release 正文长这样：
 *   🪟 Windows EXE amd64 📥 arm64 📥 Portable amd64 📥 ...
 *   What's Changed
 *   * fix: xxx by @user in https://github.com/...
 * 整段搬过来就是垃圾。这里按行过滤：带下载图标的行、纯平台名行、
 * 分隔线全部丢掉，只留真正的说明文字，再交给 feed_clean 收口。
 */
function feed_github_body(string $body): string
{
    if (trim($body) === '') {
        return '';
    }
    $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
    $keep  = [];
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if ($ln === '') {
            continue;
        }
        if (mb_strpos($ln, '📥') !== false) {
            continue;
        }
        // 安装包清单行：emoji 被清掉后会剩成 "Windows: EXE: amd64; arm64; : Portable: amd64"
        if (preg_match('/^(?:windows|win|macos|mac|linux|android|ios|portable|universal|(?:exe|dmg|zip|msi|apk|appimage|setup|tar\.gz))\b/iu', $ln)
            && preg_match('/[:：;]/', $ln)) {
            continue;
        }
        // 冒号分号占比过高的行（纯清单残留），且没有中文，等同废行
        if (!preg_match('/[\x{4e00}-\x{9fa5}]/u', $ln) && preg_match_all('/[:：;]/u', $ln) >= 2) {
            continue;
        }
        if (preg_match('/^(amd64|arm64|universal|armv7|armeabi-v7a|arm64-v8a|x86_64|i386|386)\b/i', $ln)) {
            continue;
        }
        if (preg_match('/^[-=*_\s]{3,}$/', $ln)) {
            continue;
        }
        // 单独一行的栏目标题（Release Note / Changes / What's Changed）不是内容，丢掉
        if (preg_match('/^(release\s*note[s]?|changes?|changelog|what\'?s\s*changed|bug\s*fix(es)?|features?|improvements?|新功能|修复|变更|更新内容)[:：]?$/iu', $ln)) {
            continue;
        }
        $ln = preg_replace('/^#+\s*/u', '', $ln) ?? $ln;
        $ln = preg_replace('/^\s*(?:[\*\-+]|\d+\.)\s+/u', '', $ln) ?? $ln;
        $ln = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $ln) ?? $ln;
        $ln = preg_replace('/(?:Full Changelog|完整变更)[:：]?\s*\S+/iu', '', $ln) ?? $ln;
        $ln = trim($ln);
        if ($ln === '') {
            continue;
        }
        $keep[] = $ln;
    }
    $body = feed_clean(implode('；', $keep), 320);
    // 只剩分隔符与平台名的摘要，信息量为零，宁可留空也别塞进素材池
    $words = [];
    preg_match_all('/[\x{4e00}-\x{9fa5}]{2,}|[A-Za-z]{3,}/u', $body, $words);
    if (count($words[0]) < 3) {
        return '';
    }
    return $body;
}

function feed_date(string $d): string
{
    $d = trim($d);
    if ($d === '') {
        return date('Y-m-d');
    }
    $t = strtotime($d);
    return $t ? date('Y-m-d', $t) : date('Y-m-d');
}

/**
 * @param string $kind rss | github
 * @return array<int,array{title:string,link:string,summary:string,date:string}>
 */
function feed_items(string $raw, string $kind = 'rss'): array
{
    $out = [];
    $raw = trim($raw);
    if ($raw === '') {
        return $out;
    }

    if ($kind === 'github') {
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            return $out;
        }
        foreach ($j as $it) {
            if (!is_array($it)) {
                continue;
            }
            $title = (string)($it['name'] ?? '');
            if ($title === '') {
                $title = (string)($it['tag_name'] ?? '');
            }
            $link = (string)($it['html_url'] ?? '');
            $body = (string)($it['body'] ?? '');
            $date = (string)($it['published_at'] ?? ($it['created_at'] ?? ''));
            if ($title === '' || $link === '') {
                continue;
            }
            $out[] = [
                'title'   => feed_clean($title, 150),
                'link'    => $link,
                'summary' => feed_github_body($body),
                'date'    => feed_date($date),
            ];
        }
        return $out;
    }

    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($x === false) {
        return $out;
    }

    // RSS 2.0
    if (isset($x->channel->item)) {
        foreach ($x->channel->item as $it) {
            $title = feed_clean((string)$it->title, 150);
            $link  = trim((string)$it->link);
            $desc  = (string)$it->description;
            if (trim($desc) === '') {
                $c = $it->children('http://purl.org/rss/1.0/modules/content/');
                if (isset($c->encoded)) {
                    $desc = (string)$c->encoded;
                }
            }
            if ($title === '' || $link === '') {
                continue;
            }
            $out[] = [
                'title'   => $title,
                'link'    => $link,
                'summary' => feed_clean($desc, 300),
                'date'    => feed_date((string)($it->pubDate ?? '')),
            ];
        }
        return $out;
    }

    // Atom
    if (isset($x->entry)) {
        foreach ($x->entry as $it) {
            $title = feed_clean((string)$it->title, 150);
            $link  = '';
            foreach ($it->link as $l) {
                $rel  = (string)$l['rel'];
                $href = (string)$l['href'];
                if ($href === '') {
                    continue;
                }
                if ($rel === '' || $rel === 'alternate') {
                    $link = $href;
                    break;
                }
                if ($link === '') {
                    $link = $href;
                }
            }
            if ($link === '') {
                $link = trim((string)$it->id);
            }
            $desc = (string)$it->summary;
            if (trim($desc) === '') {
                $desc = (string)$it->content;
            }
            if ($title === '' || $link === '') {
                continue;
            }
            $out[] = [
                'title'   => $title,
                'link'    => $link,
                'summary' => feed_clean($desc, 300),
                'date'    => feed_date((string)($it->updated ?? ($it->published ?? ''))),
            ];
        }
        return $out;
    }

    // RSS 1.0 / RDF
    if (isset($x->item)) {
        foreach ($x->item as $it) {
            $title = feed_clean((string)$it->title, 150);
            $link  = trim((string)$it->link);
            if ($title === '' || $link === '') {
                continue;
            }
            $out[] = [
                'title'   => $title,
                'link'    => $link,
                'summary' => feed_clean((string)$it->description, 300),
                'date'    => feed_date((string)($it->date ?? '')),
            ];
        }
    }

    return $out;
}
