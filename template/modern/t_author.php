<?php
if(!defined('CONFIG')) {
    error_log('direct access detected...');
    die('reference for this file is not allowed.');
}

require_once(dirname(dirname(__DIR__)) . '/library/affiliate_helper.php');
require_once(dirname(dirname(__DIR__)) . '/library/add_book_link_helper.php');

// メインコンテンツを生成
ob_start();
?>

<!-- ヘッダーセクション -->
<section class="bg-gradient-to-r from-purple-600 to-pink-600 dark:from-gray-800 dark:to-gray-700 text-white py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="text-center">
            <h1 class="text-3xl sm:text-4xl md:text-5xl font-bold mb-4">
                <?php echo htmlspecialchars($author_name); ?>
            </h1>
            <p class="text-lg sm:text-xl text-white opacity-90">
                作家紹介
            </p>
            <?php if (count($individual_authors) > 1): ?>
            <p class="mt-4 text-sm">
                それぞれの作家ページ:
                <?php echo renderAuthorLinks($author_name, 'underline'); ?>
            </p>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- 作家情報セクション -->
<section class="py-8">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        
        <?php if ($author_info && !empty($author_info['description'])): ?>
        <!-- 作家詳細情報 -->
        <div class="bg-white rounded-lg shadow-lg p-6 mb-8">
            <div class="flex flex-col md:flex-row gap-6">
                <?php if (!empty($author_info['image_url'])): ?>
                <div class="flex-shrink-0">
                    <img src="<?php echo htmlspecialchars($author_info['image_url']); ?>" 
                         alt="<?php echo htmlspecialchars($author_name); ?>" 
                         class="w-40 h-40 md:w-48 md:h-48 rounded-lg object-cover shadow-md">
                </div>
                <?php endif; ?>
                
                <div class="flex-1">
                    <!-- 基本情報 -->
                    <div class="flex flex-wrap gap-4 text-sm text-gray-600 mb-4">
                        <?php if (!empty($author_info['birth_date'])): ?>
                        <span class="flex items-center gap-1">
                            <i class="fas fa-calendar-alt"></i>
                            <?php 
                            $birth_year = date('Y', strtotime($author_info['birth_date']));
                            $death_year = !empty($author_info['death_date']) ? date('Y', strtotime($author_info['death_date'])) : null;
                            echo $birth_year;
                            if ($death_year) echo ' - ' . $death_year;
                            ?>
                        </span>
                        <?php endif; ?>
                        
                        <?php if (!empty($author_info['nationality'])): ?>
                        <span class="flex items-center gap-1">
                            <i class="fas fa-globe"></i>
                            <?php echo htmlspecialchars($author_info['nationality']); ?>
                        </span>
                        <?php endif; ?>
                        
                        <?php if (!empty($author_info['genres'])): ?>
                        <span class="flex items-center gap-1">
                            <i class="fas fa-tags"></i>
                            <?php echo htmlspecialchars(implode('、', array_slice($author_info['genres'], 0, 3))); ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    
                    <!-- 説明文 -->
                    <div class="text-gray-700 mb-4">
                        <?php echo nl2br(htmlspecialchars($author_info['description'])); ?>
                    </div>
                    
                    <!-- 代表作 -->
                    <?php if (!empty($author_info['notable_works'])): ?>
                    <div class="mb-4">
                        <h3 class="text-sm font-semibold text-gray-600 mb-2">代表作</h3>
                        <div class="flex flex-wrap gap-2">
                            <?php foreach (array_slice($author_info['notable_works'], 0, 5) as $work): ?>
                            <span class="px-3 py-1 bg-purple-50 rounded-full text-sm text-purple-700">
                                『<?php echo htmlspecialchars($work); ?>』
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <!-- リンク -->
                    <div class="flex flex-wrap gap-3">
                        <?php if (!empty($author_info['wikipedia_url'])): ?>
                        <a href="<?php echo htmlspecialchars($author_info['wikipedia_url']); ?>" 
                           target="_blank" rel="noopener noreferrer" 
                           class="text-sm text-blue-600 hover:text-blue-800 flex items-center gap-1">
                            <i class="fab fa-wikipedia-w"></i> Wikipedia
                        </a>
                        <?php endif; ?>
                        
                        <?php if ($login_flag): ?>
                        <a href="/add_book.php?search_word=<?php echo urlencode($author_name); ?>&search_type=author" 
                           class="text-sm text-purple-600 hover:text-purple-800 flex items-center gap-1">
                            <i class="fas fa-search"></i> この作家の本を検索
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- ReadNestでの読まれ方
             Wikipediaに記事が無い作家ではここがページの中身になる。
             すべて自サイトの読書記録から集計した検証可能な事実で、
             LLMによる経歴生成（捏造を起こしていた）の置き換えにあたる。 -->
        <?php if (!empty($read_stats['tags']) || !empty($read_stats['related_authors']) || !empty($read_stats['rating_count'])): ?>
        <div class="bg-white rounded-lg shadow-lg p-6 mb-8">
            <h2 class="text-xl font-bold text-gray-900 mb-4">
                <i class="fas fa-chart-simple text-readnest-primary mr-2"></i>ReadNestでの読まれ方
            </h2>

            <p class="text-gray-700 mb-4">
                <?php
                $summary = [];
                $summary[] = htmlspecialchars($author_name) . 'の作品は ReadNest に'
                    . number_format((int)($stats['total_books'] ?? 0)) . '冊登録されており、'
                    . number_format((int)($stats['total_readers'] ?? 0)) . '人が読書記録を付けています';
                if (!empty($read_stats['rating_count'])) {
                    $summary[] = '読者による平均評価は5段階中' . number_format($read_stats['avg_rating'], 1)
                        . '（' . number_format($read_stats['rating_count']) . '件の評価）';
                }
                if (!empty($read_stats['review_count'])) {
                    $summary[] = number_format($read_stats['review_count']) . '件のレビューが投稿されています';
                }
                echo implode('。', $summary) . '。';
                ?>
            </p>

            <?php if (!empty($read_stats['tags'])): ?>
            <div class="mb-4">
                <h3 class="text-sm font-semibold text-gray-600 mb-2">読者が付けたタグ</h3>
                <div class="flex flex-wrap gap-2">
                    <?php foreach ($read_stats['tags'] as $tag): ?>
                    <a href="/tag/<?php echo rawurlencode((string)$tag['tag_name']); ?>"
                       class="px-3 py-1 bg-gray-100 hover:bg-readnest-primary hover:text-white rounded-full text-sm text-gray-700 transition-colors">
                        <?php echo htmlspecialchars((string)$tag['tag_name']); ?>
                        <span class="text-xs opacity-60"><?php echo (int)$tag['user_count']; ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($read_stats['related_authors'])): ?>
            <div>
                <h3 class="text-sm font-semibold text-gray-600 mb-2">
                    <?php echo htmlspecialchars($author_name); ?>を読む人が他に読んでいる作家
                </h3>
                <div class="flex flex-wrap gap-2">
                    <?php foreach ($read_stats['related_authors'] as $related): ?>
                    <a href="/author.php?name=<?php echo urlencode((string)$related['author']); ?>"
                       class="px-3 py-1 bg-purple-50 hover:bg-purple-600 hover:text-white rounded-full text-sm text-purple-700 transition-colors">
                        <?php echo htmlspecialchars((string)$related['author']); ?>
                        <span class="text-xs opacity-60"><?php echo (int)$related['reader_count']; ?>人</span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- 統計情報 -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
            <div class="bg-gradient-to-br from-blue-50 to-blue-100 rounded-lg p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-blue-600 text-sm mb-1">登録作品数</p>
                        <p class="text-3xl font-bold text-blue-900">
                            <?php echo number_format($stats['total_books'] ?? 0); ?>
                        </p>
                    </div>
                    <i class="fas fa-book text-blue-300 text-4xl"></i>
                </div>
            </div>
            
            <div class="bg-gradient-to-br from-green-50 to-green-100 rounded-lg p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-green-600 text-sm mb-1">読者数</p>
                        <p class="text-3xl font-bold text-green-900">
                            <?php echo number_format($stats['total_readers'] ?? 0); ?>
                        </p>
                    </div>
                    <i class="fas fa-users text-green-300 text-4xl"></i>
                </div>
            </div>
        </div>
        
        <!-- 人気の本 -->
        <?php if (!empty($popular_books)): ?>
        <div class="bg-white rounded-lg shadow-lg p-6">
            <h2 class="text-xl font-bold text-gray-900 mb-4">
                <i class="fas fa-fire text-orange-500 mr-2"></i>人気の本
            </h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4">
                <?php foreach ($popular_books as $book): ?>
                <div class="text-center group">
                    <!-- 書影とタイトルは常に書籍ページへリンクする。
                         以前はログイン時のみリンクしていたため、未ログインのクローラーからは
                         このページの本文リンクが Amazon だけになり、サイト内の書籍ページへ
                         辿れない行き止まりになっていた。 -->
                    <a href="/book_entity/<?php echo rawurlencode((string)$book['asin']); ?>"
                       class="block transition-transform hover:scale-105"
                       title="「<?php echo htmlspecialchars($book['title']); ?>」の詳細を見る">
                        <div class="bg-gray-50 rounded-lg p-2 mb-2 group-hover:bg-gray-100 transition-colors">
                            <?php if (!empty($book['image_url'])): ?>
                            <img src="<?php echo htmlspecialchars($book['image_url']); ?>"
                                 alt="<?php echo htmlspecialchars($book['title']); ?>"
                                 loading="lazy"
                                 class="w-full h-32 object-contain">
                            <?php else: ?>
                            <div class="w-full h-32 bg-gray-200 rounded flex items-center justify-center">
                                <i class="fas fa-book text-gray-400 text-3xl"></i>
                            </div>
                            <?php endif; ?>
                        </div>
                        <p class="text-sm font-medium text-gray-900 line-clamp-2 group-hover:text-readnest-primary transition-colors">
                            <?php echo htmlspecialchars($book['title']); ?>
                        </p>
                        <p class="text-xs text-gray-500 mt-1">
                            <?php echo number_format($book['reader_count']); ?>人が読書中
                        </p>
                    </a>
                    <div class="mt-2 flex items-center justify-center gap-2">
                        <?php if ($login_flag): ?>
                        <!-- ログインユーザー向けの本棚追加ショートカットは従来どおり残す -->
                        <a href="<?php echo html(getAddBookUrl($book)); ?>"
                           class="inline-flex items-center px-2 py-1 bg-readnest-primary text-white text-xs rounded hover:bg-opacity-90 transition-colors"
                           title="「<?php echo htmlspecialchars($book['title']); ?>」を検索して本棚に追加">
                            <i class="fas fa-plus mr-1"></i>追加
                        </a>
                        <?php endif; ?>
                        <a href="<?php echo htmlspecialchars(getAmazonProductUrl($book)); ?>"
                           target="_blank"
                           rel="noopener noreferrer sponsored"
                           class="inline-flex items-center justify-center px-2 py-1 bg-orange-500 text-white text-xs rounded hover:bg-orange-600 transition-colors">
                            <i class="fab fa-amazon mr-1"></i>Amazon
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <p class="text-xs text-gray-500 mt-4 text-center">
                <i class="fas fa-info-circle mr-1"></i>本をクリックすると詳細ページを開けます
            </p>
        </div>
        <?php endif; ?>
        
        <!-- まだ読んでいない著作 -->
        <?php if (!empty($undiscovered_books)): ?>
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow-lg p-6 mt-8">
            <h2 class="text-xl font-bold text-gray-900 dark:text-gray-100 mb-2">
                <i class="fas fa-lightbulb text-yellow-500 mr-2"></i>まだ読んでいない著作
            </h2>
            <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">
                あなたの本棚にない<?php echo htmlspecialchars($author_name); ?>の著作です
            </p>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
                <?php foreach ($undiscovered_books as $book): ?>
                <div class="group bg-gray-50 dark:bg-gray-700 rounded-lg p-4 hover:bg-gray-100 dark:hover:bg-gray-600 transition-all hover:shadow-md">
                    <a href="<?php echo html(getAddBookUrl($book)); ?>" class="block">
                        <div class="flex items-start space-x-3">
                            <?php if (!empty($book['imageLinks']['thumbnail'])): ?>
                            <img src="<?php echo htmlspecialchars($book['imageLinks']['thumbnail']); ?>"
                                 alt="<?php echo htmlspecialchars($book['title']); ?>"
                                 class="w-16 h-22 object-cover rounded shadow-sm flex-shrink-0"
                                 onerror="this.src='/img/no-image-book.png'">
                            <?php else: ?>
                            <div class="w-16 h-22 bg-gray-200 dark:bg-gray-600 rounded flex items-center justify-center flex-shrink-0">
                                <i class="fas fa-book text-gray-400 text-xl"></i>
                            </div>
                            <?php endif; ?>
                            <div class="flex-1 min-w-0">
                                <h4 class="text-sm font-medium text-gray-900 dark:text-gray-100 line-clamp-2 group-hover:text-readnest-primary transition-colors">
                                    <?php echo htmlspecialchars($book['title']); ?>
                                </h4>
                                <?php if (!empty($book['publishedDate'])): ?>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                                    <?php echo htmlspecialchars(substr($book['publishedDate'], 0, 4)); ?>年
                                </p>
                                <?php endif; ?>
                                <?php if (!empty($book['description'])): ?>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 line-clamp-2">
                                    <?php echo htmlspecialchars(mb_substr($book['description'], 0, 60)); ?>...
                                </p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                    <div class="mt-3 flex items-center gap-2">
                        <a href="<?php echo html(getAddBookUrl($book)); ?>"
                           class="inline-flex items-center text-xs text-readnest-primary hover:text-readnest-accent">
                            <i class="fas fa-plus mr-1"></i>本棚に追加
                        </a>
                        <a href="<?php echo htmlspecialchars(getAmazonProductUrl($book)); ?>"
                           target="_blank"
                           rel="noopener noreferrer sponsored"
                           class="ml-auto inline-flex items-center px-2 py-1 bg-orange-500 text-white text-xs rounded hover:bg-orange-600 transition-colors">
                            <i class="fab fa-amazon mr-1"></i>Amazonで見る
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- CTAセクション -->
        <?php if (!$login_flag): ?>
        <div class="mt-12 bg-gradient-to-r from-purple-600 to-pink-600 rounded-lg p-8 text-center text-white">
            <h2 class="text-2xl font-bold mb-4">ReadNestで読書を記録しよう</h2>
            <p class="mb-6">お気に入りの作家の本を探して、読書記録を始めませんか？</p>
            <div class="flex justify-center gap-4">
                <a href="/register.php" 
                   class="bg-white text-purple-600 px-6 py-3 rounded-lg font-semibold hover:bg-gray-100 transition">
                    無料で登録
                </a>
                <a href="/index.php"
                   class="bg-purple-700 text-white px-6 py-3 rounded-lg font-semibold hover:bg-purple-800 transition">
                    ログイン
                </a>
            </div>
        </div>
        <?php else: ?>
        <div class="mt-8 text-center">
            <a href="/add_book.php?search_word=<?php echo urlencode($author_name); ?>&search_type=author" 
               class="inline-block bg-gradient-to-r from-purple-600 to-pink-600 text-white px-8 py-3 rounded-lg font-semibold hover:from-purple-700 hover:to-pink-700 transition">
                <i class="fas fa-plus mr-2"></i>この作家の本を本棚に追加
            </a>
        </div>
        <?php endif; ?>
        
    </div>
</section>

<?php
$d_content = ob_get_clean();

// ベーステンプレートを使用
include(__DIR__ . '/t_base.php');
?>