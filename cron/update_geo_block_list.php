<?php
/**
 * 国別遮断リスト（library/data/geo_block_list.php）を APNIC の公開割り当て一覧から作り直す
 *
 * 使い方:
 *   php cron/update_geo_block_list.php                 … APNIC から取得して更新
 *   php cron/update_geo_block_list.php delegated.txt   … 手元のファイルから生成
 *
 * 割り当ては時々変わるので、cron で週1回程度の実行を想定（例: 0 5 * * 1）。
 * 取得や解析に失敗したときは既存のリストを残す（空のリストで上書きしない）。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 遮断する国（ISO 3166-1 alpha-2）
const GEO_BLOCK_COUNTRIES = ['CN'];
const APNIC_URL = 'https://ftp.apnic.net/stats/apnic/delegated-apnic-latest';

$out = dirname(__DIR__) . '/library/data/geo_block_list.php';

if (isset($argv[1])) {
    $text = file_get_contents($argv[1]);
} else {
    $ch = curl_init(APNIC_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'ReadNest geo list updater',
    ]);
    $text = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($status !== 200) {
        $text = false;
    }
}
if ($text === false || $text === '') {
    fwrite(STDERR, "取得に失敗したため更新しません\n");
    exit(1);
}

$v4 = [];
$v6 = [];
foreach (explode("\n", $text) as $line) {
    $f = explode('|', trim($line));
    if (count($f) < 7 || !in_array($f[1], GEO_BLOCK_COUNTRIES, true)) {
        continue;
    }
    if (!in_array($f[6], ['allocated', 'assigned'], true)) {
        continue;
    }
    if ($f[2] === 'ipv4') {
        $start = ip2long($f[3]);
        if ($start === false) {
            continue;
        }
        $v4[] = [$start, $start + (int)$f[4] - 1]; // ipv4 は件数で書かれている
    } elseif ($f[2] === 'ipv6') {
        $bin = inet_pton($f[3]);
        $prefix = (int)$f[4]; // ipv6 はプレフィックス長
        if ($bin === false || $prefix < 1 || $prefix > 128) {
            continue;
        }
        $v6[] = [bin2hex(ipv6Mask($bin, $prefix, false)), bin2hex(ipv6Mask($bin, $prefix, true))];
    }
}

/**
 * プレフィックスより後ろのビットを 0（先頭）または 1（末尾）で埋める
 */
function ipv6Mask(string $bin, int $prefix, bool $fillOnes): string {
    $bytes = array_values(unpack('C*', $bin));
    for ($i = 0; $i < 16; $i++) {
        $bitsKept = max(0, min(8, $prefix - $i * 8));
        $hostMask = (0xFF >> $bitsKept) & 0xFF;
        $bytes[$i] = $fillOnes ? ($bytes[$i] | $hostMask) : ($bytes[$i] & ~$hostMask & 0xFF);
    }
    return pack('C*', ...$bytes);
}

/**
 * 開始位置で並べ、重なり・隣接する範囲をまとめる（検索を二分探索で行うため）
 * IPv6 は固定長の16進文字列。"24003e00..." のような値は指数表記の数値と解釈され、<=> 等だと数値比較になって誤るため $cmp に strcmp を渡す
 */
function mergeRanges(array $ranges, callable $cmp, callable $isAdjacent): array {
    usort($ranges, fn($a, $b) => $cmp($a[0], $b[0]));
    $merged = [];
    foreach ($ranges as $r) {
        $last = count($merged) - 1;
        if ($last >= 0 && ($cmp($r[0], $merged[$last][1]) <= 0 || $isAdjacent($merged[$last][1], $r[0]))) {
            if ($cmp($r[1], $merged[$last][1]) > 0) {
                $merged[$last][1] = $r[1];
            }
        } else {
            $merged[] = $r;
        }
    }
    return $merged;
}

$v4 = mergeRanges($v4, fn($a, $b) => $a <=> $b, fn($end, $start) => $start === $end + 1);
$v6 = mergeRanges($v6, 'strcmp', fn($end, $start) => false);

// 極端に少ないときは取得内容の異常とみなして上書きしない
if (count($v4) < 1000) {
    fwrite(STDERR, 'IPv4 範囲が ' . count($v4) . " 件しかないため更新しません\n");
    exit(1);
}

$php = "<?php\n"
    . "// cron/update_geo_block_list.php が生成（手で編集しない）\n"
    . '// 対象国: ' . implode(',', GEO_BLOCK_COUNTRIES) . ' / 生成: ' . date('Y-m-d H:i:s') . "\n"
    . 'return ' . var_export(['v4' => $v4, 'v6' => $v6], true) . ";\n";

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}
$tmp = $out . '.' . getmypid() . '.tmp';
file_put_contents($tmp, $php);
rename($tmp, $out);

echo 'IPv4 ' . count($v4) . ' 範囲 / IPv6 ' . count($v6) . " 範囲を書き出しました\n";
