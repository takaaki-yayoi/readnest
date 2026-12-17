<?php
/**
 * 著者名の表示ヘルパー
 * 「A, B」のように1カラムに連結保存された複数著者を、個別の作家として扱う
 */

declare(strict_types=1);

// 著者欄の入力上限（著者を扱う他テーブルの VARCHAR(255) に合わせる）
if (!defined('AUTHOR_MAX_LENGTH')) {
    define('AUTHOR_MAX_LENGTH', 255);
}

/**
 * 連結された著者文字列を個別の著者名に分割する
 *
 * 区切りは「, 」（カンマ＋空白）と「、」「，」。
 * 空白の無いカンマは「村上,春樹,1949-」のようなNDL形式の姓名区切りで
 * 使われるため、区切りとみなさない。
 *
 * @return string[] 重複を除いた著者名（分割できなければ元の文字列1件）
 */
function splitAuthors(?string $author): array {
    $author = trim((string)$author);
    if ($author === '') {
        return [];
    }

    $parts = preg_split('/,[\s　]+|[\s　]*[、，][\s　]*/u', $author);
    if ($parts === false) {
        return [$author]; // 不正なUTF-8など
    }

    $names = [];
    foreach ($parts as $part) {
        $part = trim($part, " \t\r\n,");
        if ($part === '') {
            continue;
        }
        // 「村上, 春樹, 1949-」は1人の姓・名・生没年なので分割しない
        if (preg_match('/^[0-9]{4}-?[0-9]{0,4}$/', $part)) {
            return [$author];
        }
        // 「Martin Luther King, Jr.」の敬称は直前の著者の一部
        if ($names && preg_match('/^(Jr|Sr|Ph\.?D|M\.?D|II|III|IV)\.?$/i', $part)) {
            $names[count($names) - 1] .= ', ' . $part;
            continue;
        }
        $names[] = $part;
    }

    return $names ? array_values(array_unique($names)) : [$author];
}

/**
 * 著者ごとに作家ページへリンクしたHTMLを返す（エスケープ済み）
 */
function renderAuthorLinks(?string $author, string $class = '', string $title_suffix = 'の作家情報を見る'): string {
    $links = [];
    foreach (splitAuthors($author) as $name) {
        $links[] = '<a href="/author.php?name=' . urlencode($name) . '"'
            . ' class="' . html($class) . '"'
            . ' title="' . html($name . $title_suffix) . '">'
            . html($name) . '</a>';
    }
    return implode(', ', $links);
}

/**
 * 連結著者（「A, B」など）の中から、指定した作家が参加している本を集計する
 *
 * 単著が無く、完全一致では0件になる作家ページのための補完。
 * 部分一致は索引で絞り込めないため、呼び出しは完全一致が0件のときに限ること。
 * 結果は0件も含めて7日キャッシュする。
 *
 * @param bool $allow_query false ならキャッシュのみ参照し、DBは検索しない
 * @return array{total_books:int,total_readers:int,books:array}
 */
function findCoauthoredBooks(string $name, bool $allow_query = true): array {
    global $g_db;

    $empty = ['total_books' => 0, 'total_readers' => 0, 'books' => []];
    if (mb_strlen($name) < 2) {
        return $empty;
    }

    require_once(dirname(__FILE__) . '/cache.php');
    $cache = getCache();
    $cache_key = 'author_coauthored_' . md5($name);
    $cached = $cache->get($cache_key);
    if ($cached !== false) {
        return $cached;
    }
    if (!$allow_query) {
        return $empty;
    }

    $candidates = $g_db->getAll(
        'SELECT asin, author FROM b_book_repository WHERE author LIKE ? LIMIT 500',
        ['%' . addcslashes($name, '%_\\') . '%'],
        DB_FETCHMODE_ASSOC
    );
    if (DB::isError($candidates)) {
        return $empty; // DBエラー時の空の結果はキャッシュしない
    }

    // 「林真」で「林真理子」を拾わないよう、分割後の名前で一致を確認する
    $asins = [];
    foreach ($candidates ?: [] as $candidate) {
        if (!empty($candidate['asin'])
            && in_array($name, splitAuthors($candidate['author']), true)) {
            $asins[] = $candidate['asin'];
        }
    }

    $result = $empty;
    if ($asins) {
        $in = implode(',', array_fill(0, count($asins), '?'));
        $from = "FROM b_book_repository br
            INNER JOIN b_book_list bl ON br.asin = bl.amazon_id
            INNER JOIN b_user bu ON bl.user_id = bu.user_id
            WHERE br.asin IN ($in) AND bu.diary_policy = 1 AND bu.status = 1";

        $stats = $g_db->getRow(
            "SELECT COUNT(DISTINCT br.asin) AS total_books, COUNT(DISTINCT bl.user_id) AS total_readers $from",
            $asins,
            DB_FETCHMODE_ASSOC
        );
        $books = $g_db->getAll(
            "SELECT br.asin, br.title, br.image_url, COUNT(DISTINCT bl.user_id) AS reader_count
             $from AND br.title IS NOT NULL AND br.title != ''
             GROUP BY br.asin, br.title, br.image_url
             ORDER BY reader_count DESC
             LIMIT 5",
            $asins,
            DB_FETCHMODE_ASSOC
        );
        if (DB::isError($stats) || DB::isError($books)) {
            return $empty;
        }
        $result = [
            'total_books' => (int)($stats['total_books'] ?? 0),
            'total_readers' => (int)($stats['total_readers'] ?? 0),
            'books' => $books ?: [],
        ];
    }

    $cache->set($cache_key, $result, 86400 * 7);
    return $result;
}
