<?php
/**
 * 未ログイン向けトップページのHTMLキャッシュ
 *
 * 2026-12 障害（DB同時接続上限の枯渇）の対策。未ログインのトップページは誰が見ても同じなので、
 * 描画結果をファイルに保存し、次からは config.php を読む前（＝DB接続・セッション処理の前）に返す。
 *
 * - index.php の先頭で anonPageCacheServe() を呼ぶ。新しいキャッシュがあれば返して終了する
 * - 無い・古い場合は通常どおり描画し、checkLogin() の後で anonPageCacheStartCapture() を呼んで保存する
 * - 期限切れ直後に同時アクセスが来ても、作り直すのは1リクエストだけ。他は少し古いキャッシュを返す
 *
 * 保存するのは CSRF トークン差し込み（csrf_guard.php の出力バッファ）より内側の出力なので、
 * キャッシュに他人のトークンは入らない。未ログインのPOSTはCSRF確認の対象外なので、トークン無しで問題ない。
 */

const ANON_PAGE_CACHE_TTL = 300;        // この秒数以内なら新しいとみなす
const ANON_PAGE_CACHE_MAX_STALE = 3600; // 作り直し中に古いキャッシュを返してよい上限

function anonPageCacheDir(): string {
    return dirname(__DIR__) . '/cache/page';
}

function anonPageCacheFile(): string {
    return anonPageCacheDir() . '/top.html';
}

/**
 * キャッシュを使ってよいリクエストか（セッション開始前でも判定できる条件）
 */
function anonPageCacheRequestEligible(): bool {
    if (PHP_SAPI === 'cli') {
        return false;
    }
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    // クエリ付き（?full 等）は対象外。トップページ "/" のみ
    if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
        return false;
    }
    if ((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/') {
        return false;
    }
    // 自動ログインCookieがあると、このリクエスト中にログイン状態になる
    if (!empty($_COOKIE['AUTOLOGIN'])) {
        return false;
    }
    return true;
}

/**
 * セッションの中身が「未ログインで、表示すべき一時メッセージも無い」か
 */
function anonPageCacheSessionIsAnonymous(): bool {
    return empty($_SESSION['AUTH_USER']) && !isset($_SESSION['logout_success']);
}

/**
 * index.php の先頭（config読込前）で呼ぶ。返せるキャッシュがあれば出力して終了する
 */
function anonPageCacheServe(): void {
    if (!anonPageCacheRequestEligible()) {
        return;
    }

    // セッションCookieがあれば、DBを使わずにセッションファイルだけ読んでログイン状態を確かめる
    if (isset($_COOKIE['DOKUSHO'])) {
        if (session_status() === PHP_SESSION_NONE) {
            session_name('DOKUSHO');
            if (!@session_start(['read_and_close' => true])) {
                return;
            }
        }
        if (!anonPageCacheSessionIsAnonymous()) {
            return;
        }
    }

    $file = anonPageCacheFile();
    $mtime = @filemtime($file);
    if ($mtime === false) {
        return; // まだ無い。通常描画で作る
    }
    $age = time() - $mtime;

    if ($age > ANON_PAGE_CACHE_TTL) {
        if ($age > ANON_PAGE_CACHE_MAX_STALE) {
            return; // 古すぎるものは返さない
        }
        // 作り直し役を1リクエストだけにする。ロックが取れたらこのリクエストが描画して保存する
        $lock = @fopen(anonPageCacheDir() . '/top.lock', 'c');
        if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB)) {
            $GLOBALS['g_anon_page_cache_lock'] = $lock; // リクエスト終了まで保持
            return;
        }
        // 他のリクエストが作り直し中なので、古いキャッシュを返す
    }

    $html = @file_get_contents($file);
    if ($html === false || $html === '') {
        return;
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Vary: Accept-Encoding, Cookie');
    header('X-ReadNest-Cache: ' . ($age > ANON_PAGE_CACHE_TTL ? 'STALE' : 'HIT'));
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $html;
    }
    exit;
}

/**
 * index.php で checkLogin() の後、未ログインのときに呼ぶ。描画結果を保存する
 */
function anonPageCacheStartCapture(): void {
    if (!anonPageCacheRequestEligible() || !anonPageCacheSessionIsAnonymous()) {
        return;
    }
    $buffer = '';
    ob_start(function (string $chunk, int $phase) use (&$buffer): string {
        $buffer .= $chunk;
        if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
            anonPageCacheSave($buffer);
        }
        return $chunk;
    });
}

function anonPageCacheSave(string $html): void {
    // エラー画面（library/error.php が描画したもの）やリダイレクトは保存しない
    if (!empty($GLOBALS['g_error_page_rendered'])) {
        return;
    }
    if (http_response_code() !== 200) {
        return;
    }
    foreach (headers_list() as $header) {
        if (stripos($header, 'Location:') === 0) {
            return;
        }
    }
    // 途中で切れたHTMLを配り続けないよう、閉じタグまであるものだけ保存する
    if (strlen($html) < 1000 || stripos($html, '</html>') === false) {
        return;
    }

    $dir = anonPageCacheDir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return;
    }
    // 読み出し側が書きかけを読まないよう、一時ファイルに書いてから置き換える
    $tmp = $dir . '/top.html.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $html) === false) {
        @unlink($tmp);
        return;
    }
    if (!@rename($tmp, anonPageCacheFile())) {
        @unlink($tmp);
    }
}
