<?php
/**
 * 订阅中转（ED2K 服务器表 / Kad 节点表 / BT Tracker 列表）
 *
 * 用途：客户端不再直连国外源。国内网络对 emule-security、jsDelivr、
 * raw.githubusercontent 的可达性差异极大，直连能不能成取决于用户在
 * 哪个运营商、哪个省。这里由本站统一取一次、缓存起来，客户端只认本站，
 * 于是「能不能拉到」不再取决于用户本地网络。
 *
 * 只放行下面的固定映射，不做开放代理。
 * 作者：Holin
 */

header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=3600');

$map = [
    // f=xx  =>  [主源, 备源, 最小字节数, Content-Type]
    'server_met' => [
        ['https://upd.emule-security.org/server.met', 'http://upd.emule-security.org/server.met'],
        ['https://edk.peerates.net/server.met'],
        200, 'application/octet-stream',
    ],
    'nodes_dat' => [
        ['https://upd.emule-security.org/nodes.dat', 'http://upd.emule-security.org/nodes.dat'],
        ['https://edk.peerates.net/nodes.dat'],
        1000, 'application/octet-stream',
    ],
    'tr_best_xiu2' => [
        ['https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/best.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/best.txt',
         'https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/best.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
    'tr_all_xiu2' => [
        ['https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/all.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/all.txt',
         'https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/all.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
    'tr_http_xiu2' => [
        ['https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/http.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/http.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
    'tr_best_ngosang' => [
        ['https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_best.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/ngosang/trackerslist/master/trackers_best.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
    'tr_all_udp_ngosang' => [
        ['https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_all_udp.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/ngosang/trackerslist/master/trackers_all_udp.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
    'tr_all_http_ngosang' => [
        ['https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_all_http.txt',
         'https://ghfast.top/https://raw.githubusercontent.com/ngosang/trackerslist/master/trackers_all_http.txt'],
        [],
        20, 'text/plain; charset=utf-8',
    ],
];

$f = isset($_GET['f']) ? preg_replace('/[^a-z0-9_]/', '', $_GET['f']) : '';
if ($f === '' || !isset($map[$f])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "unknown f\n";
    exit;
}

list($primaries, $secondaries, $minBytes, $ctype) = $map[$f];

$dir = __DIR__ . '/_relay';
if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
}
$cache = $dir . '/' . $f . '.bin';
$ttl = 43200; // 12 小时

// 缓存有效就直接吐，不发外网请求
if (is_file($cache) && filesize($cache) >= $minBytes && (time() - filemtime($cache)) < $ttl) {
    header('X-Relay: HIT');
    header('Content-Type: ' . $ctype);
    header('Content-Length: ' . filesize($cache));
    readfile($cache);
    exit;
}

function relay_fetch($url, $timeout = 12)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => 'Zaixia-Relay/1.0 (+https://www.zaixia.org)',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($body)) {
            return $body;
        }
        return false;
    }
    $ctx = stream_context_create([
        'http' => [
            'timeout' => $timeout,
            'user_agent' => 'Zaixia-Relay/1.0 (+https://www.zaixia.org)',
            'follow_location' => 1,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    return is_string($body) ? $body : false;
}

$errors = [];
$body = false;
foreach (array_merge($primaries, $secondaries) as $url) {
    $body = relay_fetch($url);
    if ($body !== false && strlen($body) >= $minBytes) {
        break;
    }
    $errors[] = $url . ' miss';
    $body = false;
}

if ($body === false) {
    // 外网全挂：有旧缓存就先用旧的，别让客户端空手
    if (is_file($cache) && filesize($cache) >= $minBytes) {
        header('X-Relay: STALE');
        header('Content-Type: ' . $ctype);
        header('Content-Length: ' . filesize($cache));
        readfile($cache);
        exit;
    }
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo "upstream unavailable\n" . implode("\n", $errors) . "\n";
    exit;
}

// 落盘（先写临时文件再改名，避免半截文件被读到）
$tmp = $cache . '.' . getmypid() . '.tmp';
if (@file_put_contents($tmp, $body) !== false) {
    @rename($tmp, $cache);
    @touch($cache);
} else {
    @unlink($tmp);
}

header('X-Relay: MISS');
header('Content-Type: ' . $ctype);
header('Content-Length: ' . strlen($body));
echo $body;
