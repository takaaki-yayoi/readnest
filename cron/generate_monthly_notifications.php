<?php
/**
 * 月間レポート通知生成cronジョブ
 *
 * 毎月1日に前月のレポート通知を全アクティブユーザーに送信
 * 1月は前年の年間レポート通知も送信し、対象ユーザーへのpushは年間レポートの1通だけにする
 *
 * crontab:
 * 0 9 1 * * cd /path/to/readnest && php cron/generate_monthly_notifications.php >> logs/monthly_notifications.log 2>&1
 *   ※ logs/ ディレクトリは書き込み可にしておくこと。/var/log/ は共用ホスティングでは使えない。
 */

// CLIでの実行を確認
if (php_sapi_name() !== 'cli') {
    die('This script can only be run from the command line.');
}

// 設定を読み込み
require_once(dirname(__DIR__) . '/config.php');
require_once(dirname(__DIR__) . '/library/database.php');
require_once(dirname(__DIR__) . '/library/notification_helpers.php');
require_once(dirname(__DIR__) . '/library/monthly_report_generator.php');
require_once(dirname(__DIR__) . '/library/push_helper.php');

// データベース接続
$g_db = DB_Connect();
if (!$g_db || DB::isError($g_db)) {
    error_log('[Monthly Notifications] Database connection failed');
    exit(1);
}

// 対象年月（前月）
$target_year = (int)date('Y', strtotime('last month'));
$target_month = (int)date('n', strtotime('last month'));

// 開始ログ
$start_time = microtime(true);
error_log("[Monthly Notifications] Starting generation for {$target_year}/{$target_month} at " . date('Y-m-d H:i:s'));

// 1月（前月が12月）は年間レポート通知も作成する
// 失敗しても月間レポート通知は続行する
$yearly_user_ids = [];
if ($target_month === 12) {
    try {
        if (!ensureNotificationTypes()) {
            throw new Exception('notification_type is not ready for yearly_report');
        }

        // 年間の読了冊数（getMonthlyAchievement() と同じ条件を1年分で集計）
        $yearly_sql = "SELECT u.user_id, COUNT(*) AS books_finished
                FROM b_user u
                INNER JOIN b_book_list bl ON u.user_id = bl.user_id
                WHERE u.status = 1
                AND bl.status IN (?, ?)
                AND (
                    (bl.finished_date IS NOT NULL AND bl.finished_date >= ? AND bl.finished_date < ?)
                    OR
                    (bl.finished_date IS NULL AND bl.update_date >= ? AND bl.update_date < ?)
                )
                GROUP BY u.user_id";
        $year_start = sprintf('%04d-01-01', $target_year);
        $year_end = sprintf('%04d-01-01', $target_year + 1);

        $yearly_users = $g_db->getAll($yearly_sql, [
            READING_FINISH, READ_BEFORE,
            $year_start, $year_end,
            $year_start, $year_end
        ], DB_FETCHMODE_ASSOC);

        if (DB::isError($yearly_users)) {
            throw new Exception('Failed to get yearly users: ' . $yearly_users->getMessage());
        }

        foreach ($yearly_users as $yearly_user) {
            $user_id = (int)$yearly_user['user_id'];
            $books_finished = (int)$yearly_user['books_finished'];

            if (!createYearlyReportNotification($user_id, $target_year, $books_finished)) {
                continue;
            }

            $yearly_user_ids[$user_id] = true;
            sendPushIfOptedIn($user_id, [
                'title' => "📊 {$target_year}年の読書レポート",
                'body' => "1年間で{$books_finished}冊読了しました。振り返りを見る",
                'url' => '/report/' . $target_year,
                'tag' => 'yearly-report-' . $target_year,
            ]);
        }

        error_log("[Yearly Notifications] Created " . count($yearly_user_ids) . " notifications for {$target_year}");
    } catch (Throwable $e) {
        error_log('[Yearly Notifications] Error: ' . $e->getMessage());
    }
}

try {
    // アクティブユーザーを取得（前月に読書活動があったユーザー）
    $sql = "SELECT DISTINCT u.user_id, u.nickname
            FROM b_user u
            INNER JOIN b_book_list bl ON u.user_id = bl.user_id
            WHERE u.status = 1
            AND (
                -- 前月に読了した本がある
                (bl.finished_date >= ? AND bl.finished_date < ?)
                OR
                -- 前月にupdate_dateが更新された本がある（読書活動あり）
                (bl.update_date >= ? AND bl.update_date < ?)
            )
            ORDER BY u.user_id";

    $start_date = sprintf('%04d-%02d-01', $target_year, $target_month);
    $end_date = date('Y-m-01', strtotime($start_date . ' +1 month'));

    $users = $g_db->getAll($sql, [$start_date, $end_date, $start_date, $end_date]);

    if (DB::isError($users)) {
        throw new Exception('Failed to get active users: ' . $users->getMessage());
    }

    error_log("[Monthly Notifications] Found " . count($users) . " active users");

    $generator = new MonthlyReportGenerator();
    $success_count = 0;
    $skip_count = 0;
    $error_count = 0;

    foreach ($users as $user) {
        try {
            $user_id = (int)$user['user_id'];

            // レポートデータを取得
            $report_data = $generator->getReportData($user_id, $target_year, $target_month);

            // データがない場合はスキップ
            if (!$report_data['has_data'] || $report_data['statistics']['books_finished'] == 0) {
                $skip_count++;
                continue;
            }

            // 通知を作成
            $result = createMonthlyReportNotification($user_id, $target_year, $target_month, $report_data);

            if ($result) {
                $success_count++;

                // 年間レポートのpushを送ったユーザーには月間レポートのpushを重ねない
                if (isset($yearly_user_ids[$user_id])) {
                    continue;
                }

                $books_finished = (int)($report_data['statistics']['books_finished'] ?? 0);
                sendPushIfOptedIn((int)$user_id, [
                    'title' => "📊 {$target_year}年{$target_month}月の読書レポート",
                    'body' => "先月は{$books_finished}冊読了しました。振り返りを見る",
                    'url' => '/monthly_report.php?year=' . $target_year . '&month=' . $target_month,
                    'tag' => 'monthly-report-' . $target_year . $target_month,
                ]);
            } else {
                // 重複の場合もfalseが返るので、スキップとしてカウント
                $skip_count++;
            }

        } catch (Exception $e) {
            error_log("[Monthly Notifications] Error for user {$user['user_id']}: " . $e->getMessage());
            $error_count++;
        }
    }

    $execution_time = round(microtime(true) - $start_time, 2);
    error_log("[Monthly Notifications] Completed in {$execution_time}s - Success: {$success_count}, Skipped: {$skip_count}, Errors: {$error_count}");

    // 実行ログをデータベースに記録
    $log_sql = "INSERT INTO b_cron_log (
        cron_type,
        status,
        message,
        execution_time,
        created_at
    ) VALUES (?, ?, ?, ?, ?)";

    $g_db->query($log_sql, [
        'generate_monthly_notifications',
        'success',
        "Generated {$success_count} notifications for {$target_year}/{$target_month}",
        $execution_time * 1000,
        time()
    ]);

} catch (Exception $e) {
    error_log('[Monthly Notifications] Fatal error: ' . $e->getMessage());

    // エラーログを記録
    if (isset($g_db)) {
        $log_sql = "INSERT INTO b_cron_log (
            cron_type,
            status,
            message,
            execution_time,
            created_at
        ) VALUES (?, ?, ?, ?, ?)";

        $g_db->query($log_sql, [
            'generate_monthly_notifications',
            'error',
            $e->getMessage(),
            0,
            time()
        ]);
    }

    exit(1);
}

error_log("[Monthly Notifications] Job finished successfully");
