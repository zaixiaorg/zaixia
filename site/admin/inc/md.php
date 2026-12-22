<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 极简 Markdown → HTML
 * 只覆盖本站需要的语法：标题、段落、粗斜体、行内码、代码块、列表、引用、表格、分隔线、链接、图片。
 * 不引第三方库，避免 Composer 依赖。
 */

function md_inline(string $t): string
{
    // 行内代码先抽出，避免内部被再次解析
    $codes = [];
    $t = preg_replace_callback('/`([^`\n]+)`/u', function ($m) use (&$codes) {
        $codes[] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
        return "\x02" . (count($codes) - 1) . "\x03";
    }, $t) ?? $t;

    // 图片 ![alt](src)
    $t = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/u', function ($m) {
        $a = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $s = htmlspecialchars($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<img src="' . $s . '" alt="' . $a . '" loading="lazy" decoding="async">';
    }, $t) ?? $t;

    // 链接 [txt](url)
    $t = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', function ($m) {
        $a = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $s = htmlspecialchars($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ext = preg_match('#^https?://#i', $m[2]) ? ' rel="noopener"' : '';
        return '<a href="' . $s . '"' . $ext . '>' . $a . '</a>';
    }, $t) ?? $t;

    // 粗体 / 斜体 / 删除线
    $t = preg_replace('/\*\*([^\*\n]+)\*\*/u', '<strong>$1</strong>', $t) ?? $t;
    $t = preg_replace('/(?<![\*\w])\*([^\*\n]+)\*(?![\*\w])/u', '<em>$1</em>', $t) ?? $t;
    $t = preg_replace('/~~([^~\n]+)~~/u', '<del>$1</del>', $t) ?? $t;

    // 还原行内代码
    $t = preg_replace_callback('/\x02(\d+)\x03/', function ($m) use ($codes) {
        return $codes[(int)$m[1]] ?? '';
    }, $t) ?? $t;

    return $t;
}

function md_render(string $src): string
{
    $src = str_replace(["\r\n", "\r"], "\n", $src);

    // 1) 抽出围栏代码块
    $blocks = [];
    $src = preg_replace_callback('/^```([a-zA-Z0-9_\-\+]*)\n([\s\S]*?)^```\s*$/mu', function ($m) use (&$blocks) {
        $lang = $m[1] !== '' ? ' class="lang-' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '"' : '';
        $code = htmlspecialchars(rtrim($m[2], "\n"), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $blocks[] = '<pre><code' . $lang . '>' . $code . '</code></pre>';
        return "\x01" . (count($blocks) - 1) . "\x04";
    }, $src) ?? $src;

    $out = [];
    $lines = explode("\n", $src);
    $n = count($lines);
    $i = 0;

    while ($i < $n) {
        $ln = $lines[$i];

        // 代码块占位
        if (preg_match('/^\x01(\d+)\x04$/', trim($ln), $m)) {
            $out[] = $blocks[(int)$m[1]] ?? '';
            $i++;
            continue;
        }

        // 空行
        if (trim($ln) === '') {
            $i++;
            continue;
        }

        // 分隔线
        if (preg_match('/^\s*(\-{3,}|\*{3,}|_{3,})\s*$/', $ln)) {
            $out[] = '<hr>';
            $i++;
            continue;
        }

        // 标题
        if (preg_match('/^\s*(#{1,6})\s+(.*)$/u', $ln, $m)) {
            $lv = strlen($m[1]);
            $out[] = '<h' . $lv . '>' . md_inline(trim($m[2])) . '</h' . $lv . '>';
            $i++;
            continue;
        }

        // 引用
        if (preg_match('/^\s*>\s?(.*)$/u', $ln)) {
            $buf = [];
            while ($i < $n && preg_match('/^\s*>\s?(.*)$/u', $lines[$i], $m2)) {
                $buf[] = $m2[1];
                $i++;
            }
            $out[] = '<blockquote>' . md_inline(implode("\n", $buf)) . '</blockquote>';
            continue;
        }

        // 表格（第二行是 | --- | 分隔）
        if (strpos($ln, '|') !== false && $i + 1 < $n && preg_match('/^\s*\|?[\s:\-\|]+\|[\s:\-\|]*$/', $lines[$i + 1])) {
            $cells = fn(string $row): array => array_map(
                'trim',
                array_slice(explode('|', trim(trim($row), '|')), 0)
            );
            $head = $cells($ln);
            $i += 2;
            $body = [];
            while ($i < $n && trim($lines[$i]) !== '' && strpos($lines[$i], '|') !== false) {
                $body[] = $cells($lines[$i]);
                $i++;
            }
            $html = '<div class="md-table"><table><thead><tr>';
            foreach ($head as $c) {
                $html .= '<th>' . md_inline($c) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($body as $row) {
                $html .= '<tr>';
                foreach ($head as $k => $_) {
                    $html .= '<td>' . md_inline($row[$k] ?? '') . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div>';
            $out[] = $html;
            continue;
        }

        // 无序列表
        if (preg_match('/^\s*[\-\*\+]\s+/u', $ln)) {
            $items = [];
            while ($i < $n && preg_match('/^\s*[\-\*\+]\s+(.*)$/u', $lines[$i], $m2)) {
                $items[] = '<li>' . md_inline(trim($m2[1])) . '</li>';
                $i++;
            }
            $out[] = '<ul>' . implode('', $items) . '</ul>';
            continue;
        }

        // 有序列表
        if (preg_match('/^\s*\d+[\.\)]\s+/u', $ln)) {
            $items = [];
            while ($i < $n && preg_match('/^\s*\d+[\.\)]\s+(.*)$/u', $lines[$i], $m2)) {
                $items[] = '<li>' . md_inline(trim($m2[1])) . '</li>';
                $i++;
            }
            $out[] = '<ol>' . implode('', $items) . '</ol>';
            continue;
        }

        // 段落：连续非空行合并
        $buf = [];
        while ($i < $n && trim($lines[$i]) !== ''
            && !preg_match('/^\s*(#{1,6}\s|>|```|\-{3,}|\*{3,}|[\-\*\+]\s|\d+[\.\)]\s)/u', $lines[$i])) {
            $buf[] = trim($lines[$i]);
            $i++;
        }
        if ($buf) {
            $out[] = '<p>' . md_inline(implode("\n", $buf)) . '</p>';
        } else {
            $i++; // 兜底防死循环
        }
    }

    $html = implode("\n", $out);
    // 段落内软换行保留为 <br>，站内短行更紧凑
    return preg_replace('/<\/p>\s*<p>/', "</p>\n<p>", $html) ?? $html;
}
