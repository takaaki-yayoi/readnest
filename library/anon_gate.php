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

    anonGateLogRejection($dir);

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
 * 拒否の発生を記録する。攻撃中にログが肥大しないよう1分に1行まで
 * 巡回元の特定に使うため、その時点のIPとUser-Agentを残す
 */
function anonGateLogRejection(string $dir): void {
    $marker = $dir . '/last_log';
    $last = @filemtime($marker);
    if ($last !== false && $last > time() - 60) {
        return;
    }
    @touch($marker);

    $line = sprintf(
        "[%s] [ANON_GATE] slots full (%d) rejected ip=%s uri=%s ua=%s\n",
        date('Y-m-d H:i:s'),
        ANON_DB_SLOTS,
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

anonGateAcquire();
