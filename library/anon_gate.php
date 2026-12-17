<?php
/**
 * 未ログインリクエストの同時実行数制限（DB接続の直前に config.php から読み込む）
 *
 * 2026-12 障害: 海外からのヘッドレスブラウザによる巡回で、DBユーザーの同時接続上限
 * （max_user_connections = 100）が埋まり、ログインユーザーまで 1226 エラーや
 * 数十秒のストールに巻き込まれた。巡回先は /book/{id} を1件ずつ変えるため、
 * ページキャッシュでは防げない。
 *
 * そこで未ログインのリクエストが同時にDBへ接続できる数を ANON_DB_SLOTS に制限し、
 * 残りの接続をログインユーザー用に確保する。あふれた分はDBに触れる前に 503 を返す。
 *
 * 仕組み: cache/anon_gate/ のスロットファイルを flock で1つ確保し、リクエスト終了まで保持する。
 * ロックはプロセス（リクエスト）終了時にOSが解放するので、異常終了しても残らない。
 */

if (!defined('CONFIG')) {
    die('reference for this file is not allowed.');
}

if (!defined('ANON_DB_SLOTS')) {
    // DBユーザーの上限100のうち、未ログインが使える数（残りがログインユーザー・cron用）
    define('ANON_DB_SLOTS', 60);
}

/**
 * このリクエストを制限の対象にするか
 */
function anonGateApplies(): bool {
    if (PHP_SAPI === 'cli') {
        return false; // cron
    }

    // ログイン中、または自動ログインCookieでこのリクエスト中にログインするユーザー
    if (!empty($_SESSION['AUTH_USER']) || !empty($_COOKIE['AUTOLOGIN'])) {
        return false;
    }

    // ログイン・新規登録・お問い合わせなどの送信は、混雑時でも人の操作を落とさない
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }

    // Bearerトークン認証のAPI（MCP・OAuth）はセッションを持たないが、ログインユーザーの操作
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return false;
    }
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    foreach (['/oauth/', '/mcp/'] as $prefix) {
        if (strpos($path, $prefix) === 0) {
            return false;
        }
    }

    return true;
}

/**
 * 遮断対象国（library/data/geo_block_list.php、cron/update_geo_block_list.php で生成）のIPか
 *
 * 2026-12、中国の多数の都市から参照元なしのヘッドレスブラウザ巡回が続き、DB接続を食い潰した。
 * 日本語の読書サービスに正規の利用はまず無いので、未ログインのアクセスは遮断する。
 * リストが無い・読めない場合は遮断しない（サイトを止めないことを優先）。
 */
function anonGateIsBlockedCountry(string $ip): bool {
    $file = __DIR__ . '/data/geo_block_list.php';
    if ($ip === '' || !is_file($file)) {
        return false;
    }
    $list = include $file;
    if (!is_array($list)) {
        return false;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $needle = ip2long($ip);
        $ranges = $list['v4'] ?? [];
        $cmp = fn($a, $b) => $a <=> $b;
    } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $needle = bin2hex(inet_pton($ip));
        $ranges = $list['v6'] ?? [];
        // 固定長(32桁)の16進文字列。"24003e00..." のような値は指数表記の数値と解釈され、<= だと数値比較になって誤るため strcmp を使う
        $cmp = 'strcmp';
    } else {
        return false;
    }

    // 範囲は開始位置で並び、重なりが無いので二分探索で「開始 <= IP」となる最後の範囲を探す
    $lo = 0;
    $hi = count($ranges) - 1;
    while ($lo <= $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($cmp($ranges[$mid][0], $needle) <= 0) {
            if ($cmp($needle, $ranges[$mid][1]) <= 0) {
                return true;
            }
            $lo = $mid + 1;
        } else {
            $hi = $mid - 1;
        }
    }
    return false;
}

/**
 * 遮断対象国からの未ログインアクセスを 403 で終了する
 * スロット制限と違い、ログイン・登録等のPOSTも対象にする（ボットによる登録・ログイン試行も防ぐ）
 */
function anonGateBlockCountry(): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (!empty($_SESSION['AUTH_USER']) || !empty($_COOKIE['AUTOLOGIN'])) {
        return;
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return;
    }

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!anonGateIsBlockedCountry($ip)) {
        return;
    }

    $dir = BASEDIR . '/cache/anon_gate';
    if (is_dir($dir) || @mkdir($dir, 0755, true)) {
        anonGateLogOncePerMinute($dir . '/last_geo_log', 'GEO_BLOCK', 'blocked');
    }

    http_response_code(403);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden\n";
    exit;
}

/**
 * スロットを1つ確保する。確保できなければ 503 を返して終了する
 */
function anonGateAcquire(): void {
    if (!anonGateApplies()) {
        return;
    }

    $dir = BASEDIR . '/cache/anon_gate';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return; // 置き場が作れない環境では制限しない（サイトを止めないことを優先）
    }

    // 毎回同じ番号から探すと先頭に集中するので、開始位置をずらす
    $start = random_int(0, ANON_DB_SLOTS - 1);
    for ($i = 0; $i < ANON_DB_SLOTS; $i++) {
        $n = ($start + $i) % ANON_DB_SLOTS;
        $fp = @fopen($dir . '/slot_' . $n . '.lock', 'c');
        if ($fp === false) {
            continue;
        }
        if (flock($fp, LOCK_EX | LOCK_NB)) {
            // リクエスト終了まで保持する（ハンドルが解放されるとロックも外れる）
            $GLOBALS['g_anon_gate_slot'] = $fp;
            return;
        }
        fclose($fp);
    }

    anonGateLogOncePerMinute($dir . '/last_log', 'ANON_GATE', 'slots full (' . ANON_DB_SLOTS . ') rejected');

    http_response_code(503);
    header('Retry-After: 30');
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>混み合っています - ReadNest</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:4em 1em;color:#333">'
        . '<p>ただいまアクセスが集中しています。</p>'
        . '<p>しばらく待ってから再読み込みしてください。</p>'
        . '</body></html>';
    exit;
}

/**
 * 拒否の発生を記録する。攻撃中にログが肥大しないよう種類ごとに1分に1行まで
 * 巡回元の特定に使うため、その時点のIPとUser-Agentを残す
 */
function anonGateLogOncePerMinute(string $marker, string $tag, string $message): void {
    $last = @filemtime($marker);
    if ($last !== false && $last > time() - 60) {
        return;
    }
    @touch($marker);

    $line = sprintf(
        "[%s] [%s] %s ip=%s uri=%s ua=%s\n",
        date('Y-m-d H:i:s'),
        $tag,
        $message,
        $_SERVER['REMOTE_ADDR'] ?? '',
        substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 200),
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)
    );
    if (strpos(__DIR__, '/Users/') === 0) {
        error_log(rtrim($line));
    } else {
        @error_log($line, 3, '/home/icotfeels/readnest.jp/log/dokusho_error_log.txt');
    }
}

anonGateBlockCountry();
anonGateAcquire();
