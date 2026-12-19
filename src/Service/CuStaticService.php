<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Service;

use Cake\Core\Configure;
use Cake\Event\EventDispatcherTrait;
use Cake\Http\Client;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use CuStatic\Utility\CuStaticUtil;
use RuntimeException;

/**
 * CuStaticService
 *
 * 静的HTML出力のメインロジック。
 * HTML取得は HttpClient による同一ドメインHTTPリクエストに変更（requestAction 廃止対応）。
 * 並列処理は PCNTL fork によるワーカープール方式を採用。
 */
class CuStaticService implements CuStaticServiceInterface
{

    /**
     * イベント発火用トレイト。
     *
     * CuStatic.beforeExport / CuStatic.afterExport を発火し、アドオンプラグインが
     * 出力ライフサイクルへ割り込めるようにする。ローカルEventManagerだが、
     * グローバル（EventManager::instance()）に登録されたリスナーも合わせて呼ばれる。
     *
     * beforeExport のイベントデータ jobs（ArrayObject）へ
     * ['url' => 取得URL, 'path' => 出力先絶対パス, 'publish' => bool] を追記すると、
     * 本体パイプライン（HTTP取得・リンク変換・filterHtml・進捗・並列）で書き出される。
     * URL 組み立て用に baseUrl も渡す。
     *
     * beforeExport / afterExport には本体の変更量も渡す:
     *   jobCount    本体が計画したジョブ件数（アドオン追加分を含まない）
     *   deleteCount 差分モードで実行した削除件数（全件モードは 0）
     * 差分モードで両方 0 なら「コンテンツに変更がない実行」であり、
     * アドオンは毎回の再生成をスキップする判断に使える。
     *
     * @use \Cake\Event\EventDispatcherTrait<\CuStatic\Service\CuStaticService>
     */
    use EventDispatcherTrait;

    /**
     * HTML取得時に追うリダイレクトの最大回数（同じホスト内のみ）
     */
    private const MAX_REDIRECTS = 3;

    /**
     * @var \CuStatic\Model\Table\CuStaticConfigsTable
     */
    protected $CuStaticConfigs;

    /**
     * @var \CuStatic\Model\Table\CuStaticContentsTable
     */
    protected $CuStaticContents;

    /**
     * @var \CuStatic\Model\Table\CuStaticRetriesTable
     */
    protected $CuStaticRetries;

    /**
     * @var \BaserCore\Model\Table\ContentsTable
     */
    protected $Contents;

    /**
     * @var \BaserCore\Model\Table\SitesTable
     */
    protected $Sites;

    /**
     * 実行中モードのログ用ラベル（全件 / 差分）。fork 前に設定し子プロセスへ引き継ぐ。
     *
     * @var string
     */
    protected string $modeLabel = 'all';

    /**
     * 出力内容から公開URLへ置き換える取得元URLの一覧。fork 前に設定し子プロセスへ引き継ぐ。
     *
     * @var array<int, string>
     */
    protected array $rewriteFromUrls = [];

    /**
     * 置き換え先の公開URL（空なら置き換えない）
     *
     * @var string
     */
    protected string $rewriteToUrl = '';

    /**
     * 出力内容のルート相対のパスで、公開URLのパスへ置き換える取得元のベースパス（サブフォルダ設置の /sub 等）
     *
     * @var array<int, string>
     */
    protected array $rewriteFromPaths = [];

    /**
     * 置き換え先の公開URLのパス（ルートなら空文字）
     *
     * @var string
     */
    protected string $rewriteToPath = '';

    /**
     * 書き出し後コマンドの実行クラス（テストで差し替え可能）
     *
     * @var CuStaticCommandRunner|null
     */
    protected ?CuStaticCommandRunner $commandRunner = null;

    /**
     * 通知クラス（テストで差し替え可能）
     *
     * @var CuStaticNotifier|null
     */
    protected ?CuStaticNotifier $notifier = null;

    /**
     * 直近の書き出しで取得・保存に失敗したページの出力先パス
     *
     * 並列出力では子プロセスが記録した分を親プロセスが集めてここへ入れる。
     *
     * @var array<int, string>
     */
    protected array $failedPaths = [];

    /**
     * アセットのコピーに失敗したか
     *
     * 作業用のフォルダに作る全件出力では、欠けたまま出力先へ同期すると公開中のファイルを消してしまうため、
     * 失敗したら同期せずに中断する。
     *
     * @var bool
     */
    protected bool $copyFailed = false;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->CuStaticConfigs = TableRegistry::getTableLocator()->get('CuStatic.CuStaticConfigs');
        $this->CuStaticContents = TableRegistry::getTableLocator()->get('CuStatic.CuStaticContents');
        $this->CuStaticRetries = TableRegistry::getTableLocator()->get('CuStatic.CuStaticRetries');
        $this->Contents = TableRegistry::getTableLocator()->get('BaserCore.Contents');
        $this->Sites = TableRegistry::getTableLocator()->get('BaserCore.Sites');
    }

    /**
     * 全件または差分のHTML出力を実行する
     *
     * @param array $options
     * @return bool
     */
    public function export(array $options = []): bool
    {
        $options = array_merge([
            'all' => true,
            'siteIds' => null,
            'workers' => Configure::read('CuStatic.defaultWorkers') ?? 4,
        ], $options);

        $config = $this->CuStaticConfigs->getConfig();
        if (!$config) {
            throw new RuntimeException('CuStatic設定が存在しません。管理画面から設定を保存してください。');
        }

        // 二重起動防止。実行中でも、始めたプロセスがもう無いか、lockTimeout を超えて進んでいなければ
        // 異常終了で取り残された stale ロックとみなして奪取する。それ以外は安全にスキップする。
        // 判定は管理画面の実行ボタンと共通（CuStaticConfigsTable::isRunning()）。
        if ($this->CuStaticConfigs->isRunning($config)) {
            $this->writeLog('[export] 既に実行中のためスキップします。');
            return false;
        }
        // ログ用モードラベル（全件 / 差分）。exportHtml など子プロセスのログにも付与する。
        $this->modeLabel = $options['all'] ? 'all' : 'diff';
        // 通知に渡す情報（書き出し元・出力先は設定の値をそのまま使う）
        $notifyContext = [
            'mode' => $this->modeLabel,
            'exportPath' => (string) $config->export_path,
            'baseUrl' => (string) $config->base_url,
            'publicUrl' => rtrim((string) ($config->public_url ?? ''), '/'),
        ];
        $isStale = $this->CuStaticConfigs->isStale($config);
        if ($isStale) {
            $this->writeLog('[export] 前回ロックが古い（stale）ため奪取して再開します。');
        }

        // 最後の全件出力が途中で終わったまま（強制終了・エラー）なら、差分出力の代わりに全件出力をやり直す。
        // 差分を流すだけでは、全件出力の途中で消えたページが戻らないため
        $resumeFull = false;
        if (!$options['all']) {
            $resume = $this->decideResumeFull($config);
            $resumeMax = (int) (Configure::read('CuStatic.resumeFullMaxRuns') ?? 3);
            if ($resume === 'resume') {
                $resumeFull = true;
                $options['all'] = true;
                $this->modeLabel = 'all';
                $notifyContext['mode'] = 'all';
                $this->writeLog(sprintf(
                    '[export] 前回の全件出力が終わっていないため（%s）、差分出力の代わりに全件出力をやり直します。',
                    $config->full_result === 'running' ? '途中で止まった' : 'エラーで中断した'
                ));
            } elseif ($resume === 'gaveup') {
                // 上限に達した回だけ知らせ、以降は黙って差分出力を続ける
                $this->CuStaticConfigs->updateFullAttempts($config->id, $resumeMax + 1);
                $message = sprintf('全件出力を自動で %d 回やり直しても終わらなかったため、やり直しをやめます。原因を確かめて、全件出力を実行してください。', $resumeMax);
                $this->writeLog('[export] ' . $message);
                $this->getNotifier()->notifyProblem('error', $message, $notifyContext);
            }
        }

        if ($isStale) {
            $staleMessage = sprintf(
                '前回の書き出し（%s 開始）が途中で止まったままでした。この回の%s出力が引き継ぎます。',
                $config->started ? $config->started->format('Y-m-d H:i') : '開始日時不明',
                $options['all'] ? '全件' : '差分'
            );
            if (!$options['all'] && !(Configure::read('CuStatic.resumeInterruptedFull') ?? true)) {
                $staleMessage .= '止まった回が全件出力だった場合は、全件出力をやり直してください。';
            }
            $this->getNotifier()->notifyProblem('stale', $staleMessage, $notifyContext);
        }

        $this->CuStaticConfigs->updateStatus($config->id, true);
        if ($options['all']) {
            // 最後まで終わらずに落ちたときは running のまま残り、次の差分出力がやり直しに使う
            $this->CuStaticConfigs->updateFullResult($config->id, 'running');
        }
        $progress = new CuStaticProgressReporter($this->CuStaticConfigs, $config->id);
        $progress->setTotal(0);

        try {
            $exportPath = rtrim($config->export_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $baseUrl = $this->getBaseUrl($config->base_url);
            $targetConfig = json_decode($config->target_config ?? '{}', true) ?? [];
            $workers = (int) $options['workers'];
            $this->configureUrlRewrite($baseUrl, (string) ($config->public_url ?? ''));

            $notifyContext['baseUrl'] = $baseUrl;
            $deleteCount = 0;
            $this->failedPaths = [];
            $this->copyFailed = false;

            $this->writeLog(sprintf('[export][%s] 開始 exportPath=%s baseUrl=%s', $this->modeLabel, $exportPath, $baseUrl));

            // 対象サイトを確定
            $siteIds = $options['siteIds'] ?? $this->getActiveSiteIds();
            $diffClearIds = [];
            $diffExpireIds = [];
            $diffItemPaths = [];
            $carriedJobs = [];
            // ページ・アセットを書く場所。全件出力で作業用のフォルダ（CuStatic.stagingPath）を使うときは、
            // そこに作ってから最後に出力先へ同期する（書いている間も、公開中の中身を前のまま残すため）
            $buildPath = $exportPath;

            if ($options['all']) {
                // 全件モード: 出力先を初期化し、アセットをコピー
                // 書き出し元のサイトに届くかを、出力先を空にする前に確かめる
                // （Web サーバの停止・メンテナンス中に、静的サイトを空にしてしまわないため）
                $this->assertSourceReachable($baseUrl);
                // 自動でやり直した回数は、書き出し元に届いて出力先を空にする前に数える
                // （メンテナンス中に届かず中断した回は数えない。明けたあとにやり直せるように）
                if ($resumeFull) {
                    $this->CuStaticConfigs->updateFullAttempts($config->id, (int) ($config->full_attempts ?? 0) + 1);
                }
                $stagingPath = $this->getStagingPath($exportPath);
                if ($stagingPath !== '') {
                    $buildPath = $stagingPath;
                    $this->writeLog(sprintf('[export][%s] 作業用のフォルダに作り、終わったら出力先へ同期します: %s', $this->modeLabel, $buildPath));
                }
                if (is_dir($buildPath)) {
                    // 破壊的削除の前に、アプリ本体・webroot 等の重要ディレクトリを指していないか検証する
                    $this->assertSafeExportPath($buildPath);
                    // 件数の多いサイトでは時間がかかるため、始める前にログを出す（管理画面のログ表示で進み具合が分かるように）
                    $this->writeLog(sprintf('[export][%s] %sを空にしています…', $this->modeLabel, $buildPath === $exportPath ? '出力先' : '作業用のフォルダ'));
                    // 出力先そのものは消さずに中身だけを消す。
                    // 消して作り直すと、サーバで付けた持ち主・グループ・既定の ACL・SELinux のラベルが外れる
                    $this->deleteDirectory($buildPath, true);
                }
                if (!is_dir($buildPath)) {
                    mkdir($buildPath, 0777, true);
                }
                if ($buildPath !== $exportPath) {
                    // 書き込めないまま作って同期すると、公開中のファイルを消してしまうため、先に確かめる
                    // （cron と管理画面で実行するユーザーが違い、前の回が作ったフォルダに書けないなど）
                    $this->assertWritable($buildPath);
                }
                // 静的アセットをコピー（対象サイトのテーマ + テーマ梱包プラグイン + 設定プラグイン）
                $themes = $this->getTargetThemes($siteIds);
                $this->copyAssets($buildPath, $themes, [$exportPath]);
                $this->writeRedirects($buildPath);

                $jobs = $this->buildJobs($siteIds, $targetConfig, $buildPath, $baseUrl);
            } else {
                // 差分モード: キューから再生成ジョブと削除対象を計画。
                // テーマ・プラグインの webroot（CSS/JS 等）はデプロイ時にしか変わらないため
                // 再コピーしないが、アップロードファイル（アイキャッチ等の webroot/files 配下）は
                // 運用中に増えるため増分同期する（しないと新規画像が静的サイトへ反映されない）。
                if (!is_dir($exportPath)) {
                    mkdir($exportPath, 0777, true);
                }
                if (Configure::read('CuStatic.diffSyncFiles') ?? true) {
                    $this->syncUploadFiles($exportPath);
                }
                $plan = $this->buildDiffPlan($siteIds, $targetConfig, $exportPath, $baseUrl);
                // 前回までの書き出しで取得できなかったページ（全件出力の失敗など）も、この回で取得し直す
                $carriedJobs = $this->loadCarriedOverJobs($exportPath);
                if ($carriedJobs) {
                    $planJobs = array_column($plan['jobs'], null, 'path');
                    $plan['jobs'] = array_values($planJobs + $carriedJobs);
                    $this->writeLog(sprintf('[export][%s] 前回までに取得できなかったページ %d 件を取得し直します', $this->modeLabel, count($carriedJobs)));
                }
                // 処理するものがあるときだけ、ファイルを消したりキューを処理したりする前に
                // 書き出し元のサイトに届くかを確かめる（毎分の cron で毎回トップを取得しないため）。
                // 届かなければ例外で中断し、差分キューはそのまま次回に残る。
                if ($plan['jobs'] || $plan['deletePaths']) {
                    $this->assertSourceReachable($baseUrl);
                }
                $planDeleteCount = count($plan['deletePaths']);
                if ($planDeleteCount) {
                    $this->writeLog(sprintf('[export][%s] 削除対象=%d 件', $this->modeLabel, $planDeleteCount));
                }
                foreach ($plan['deletePaths'] as $delPath) {
                    if ($this->deleteStaticPath($delPath, $exportPath)) {
                        $deleteCount++;
                    }
                }
                $jobs = $plan['jobs'];
                $diffClearIds = $plan['clearIds'];
                $diffExpireIds = $plan['expireIds'];
                $diffItemPaths = $plan['itemPaths'];
            }

            $progressMax = count($jobs);
            $progress->setTotal($progressMax);
            $this->writeLog(sprintf('[export][%s] 出力対象件数=%d', $this->modeLabel, $progressMax));

            // 本体が計画したジョブ件数（アドオン追加分を含まない）。
            // 差分モードで「変更があったかどうか」をアドオンが判定できるよう、
            // 削除実行件数とともに beforeExport / afterExport へ渡す。
            $coreJobCount = $progressMax;

            // 出力直前フック。アドオンは前処理や進捗の事前予約（$progress->reserve()）のほか、
            // jobs（ArrayObject）への追記で書き出しジョブを追加できる。
            // ジョブの形: ['url' => 取得URL, 'path' => 出力先絶対パス, 'publish' => bool]
            $jobsObject = new \ArrayObject($jobs);
            // 作業用のフォルダを使う全件出力では、作業用のフォルダのパスを渡す（アドオンが足すページもそこに書く）
            $this->dispatchEvent('CuStatic.beforeExport', [
                'exportPath' => $buildPath,
                'mode' => $this->modeLabel,
                'siteIds' => $siteIds,
                'config' => $config,
                'progress' => $progress,
                'jobs' => $jobsObject,
                'baseUrl' => $baseUrl,
                'jobCount' => $coreJobCount,
                'deleteCount' => $deleteCount,
            ]);
            $jobs = array_values($jobsObject->getArrayCopy());
            if (count($jobs) > $progressMax) {
                // アドオン追加分は setTotal の上書きではなく reserve（加算）で分母へ反映する
                // （リスナーが beforeExport 中に自前で reserve した分を消さないため）
                $this->writeLog(sprintf('[export][%s] アドオン追加ジョブ=%d 件', $this->modeLabel, count($jobs) - $progressMax));
                $progress->reserve(count($jobs) - $progressMax);
                $progressMax = count($jobs);
            }

            // PCNTL 対応チェック
            if ($workers > 1 && function_exists('pcntl_fork')) {
                $this->exportParallel($jobs, $workers, function (int $done) use ($progress) {
                    $progress->set($done);
                });
            } else {
                $this->runJobs($jobs, function (int $index) use ($progress) {
                    $progress->set($index + 1);
                });
            }

            // 取得に失敗したページだけを、少し待ってから取得し直す（一時的な不調で欠けたページを、この回のうちに埋める）
            $this->failedPaths = array_values(array_unique($this->failedPaths));
            $this->retryFailedJobs($jobs, $baseUrl, $workers);

            $failedCount = count($this->failedPaths);
            if ($failedCount) {
                $this->writeLog(sprintf('[export][%s] 取得に失敗したページ=%d 件', $this->modeLabel, $failedCount));
            }

            // 作業用のフォルダに作った全件出力を出力先へ同期し、以降はパスを出力先のものとして扱う
            if ($buildPath !== $exportPath) {
                if ($this->copyFailed) {
                    throw new RuntimeException('アセットを作業用のフォルダへコピーできなかったため、出力先へ同期せずに中断しました（公開中の中身はそのままです）。');
                }
                $this->publishStaging($buildPath, $exportPath, $this->failedPaths);
                $jobs = array_map(fn($job) => ['path' => $this->rebasePath((string) $job['path'], $buildPath, $exportPath)] + $job, $jobs);
                $this->failedPaths = array_map(fn($path) => $this->rebasePath((string) $path, $buildPath, $exportPath), $this->failedPaths);
            }

            // 取得できなかったページを、次の差分出力へ持ち越す。
            // 全件出力はすべてのページ、差分出力は持ち越して取得し直したページの結果を記録する
            // （差分キューから書き出したページは、失敗するとキューが残るため記録しない）
            $this->recordCarryOver($options['all'] ? $jobs : array_values($carriedJobs), (bool) $options['all']);

            // 差分モードは処理済みキューのみ削除（未来公開の保留行はキューに残す）
            if (!$options['all']) {
                // 取得に失敗したページを含むキューは消さずに残し、次回の差分出力で再実行する
                if ($failedCount) {
                    $keepIds = $this->findQueueIdsWithFailedPaths($diffItemPaths, $this->failedPaths);
                    if ($keepIds) {
                        $diffClearIds = array_values(array_diff($diffClearIds, $keepIds));
                        $diffExpireIds = array_values(array_diff($diffExpireIds, $keepIds));
                        $this->writeLog(sprintf('[export][%s] 取得に失敗したページの差分キュー %d 件を残します（次回の差分出力で再実行します）', $this->modeLabel, count($keepIds)));
                    }
                }
                if (!empty($diffClearIds)) {
                    $this->CuStaticContents->deleteAll(['id IN' => $diffClearIds]);
                }
                // 生成済みで公開終了待ちの行は expire へ遷移させ、終了到来まで保持
                if (!empty($diffExpireIds)) {
                    $this->CuStaticContents->updateAll(['action' => 'expire'], ['id IN' => $diffExpireIds]);
                }
            }

            $this->writeLog(sprintf('[export][%s] 完了（出力 %d 件 / 失敗 %d 件 / 削除 %d 件）', $this->modeLabel, $progressMax - $failedCount, $failedCount, $deleteCount));

            // 出力完了フック。アドオンは追加ファイルの書き出し等の後処理に利用できる。
            // $progress->reserve()/advance() で追加処理も進捗バーへ反映できる。
            // updateStatus(false)（完了フラグ）より前に発火するため、実行中表示が維持される。
            $this->dispatchEvent('CuStatic.afterExport', [
                'exportPath' => $exportPath,
                'mode' => $this->modeLabel,
                'siteIds' => $siteIds,
                'config' => $config,
                'progress' => $progress,
                'jobCount' => $coreJobCount,
                'deleteCount' => $deleteCount,
                // 取得に失敗したページの件数。デプロイ等を行うアドオンは、0 でなければ見送る判断に使える
                'failedCount' => $failedCount,
            ]);

            // 書き出し後コマンド（CDN キャッシュ削除・デプロイ等）。アドオンの afterExport 処理
            // （git デプロイ等）の完了後に実行する。失敗しても書き出し自体は成功扱いとする。
            // jobCount はアドオン追加分を含めた件数にする。本体に変更が無くても、アドオンが
            // 書き出したページ（独自ルートのページ等）があればデプロイを飛ばさないため。
            // 取得に失敗したページがある回は、欠けたサイトを公開しないよう実行しない（設定で変更可）。
            if ($failedCount && (Configure::read('CuStatic.skipCommandsOnFailure') ?? true)) {
                if (CuStaticCommandRunner::getCommands()) {
                    $this->writeLog(sprintf('[export][%s] 取得に失敗したページがあるため、書き出し後コマンドを実行しません。', $this->modeLabel));
                }
            } else {
                $this->runAfterExportCommands([
                    'exportPath' => $exportPath,
                    'mode' => $this->modeLabel,
                    'jobCount' => count($jobs),
                    'deleteCount' => $deleteCount,
                    'publicUrl' => rtrim((string) ($config->public_url ?? ''), '/'),
                    'baseUrl' => $baseUrl,
                ], $progress);
            }

            // うまくいかなかったこと・復旧したことを知らせる（設定 notifyCommands / notifyEmails）。
            // 差分で何もしなかった回は、書き出し元に届くかを確かめていないため、復旧とはみなさない
            if ($failedCount) {
                $this->getNotifier()->notifyProblem('failed', sprintf('取得できなかったページが %d 件あります。', $failedCount), $notifyContext + ['failedPaths' => $this->failedPaths]);
            } elseif ($options['all'] || $progressMax || $deleteCount) {
                $this->getNotifier()->notifySuccess($notifyContext);
            }
        } catch (\Throwable $e) {
            $this->writeLog(sprintf('[export][%s] エラー: %s', $this->modeLabel, $e->getMessage()));
            // DB が止まっていると下の updateStatus も失敗するため、先に知らせる
            try {
                $this->getNotifier()->notifyProblem('error', $e->getMessage(), $notifyContext);
            } catch (\Throwable $notifyError) {
                $this->writeLog(sprintf('[notify] 通知できませんでした: %s', $notifyError->getMessage()));
            }
            try {
                $this->finishStatus((int) $config->id, $options['all'] ? 'error' : null);
            } catch (\Throwable $statusError) {
                // 戻せなくても、止まった書き出しとして次の回が引き継ぐ。ここでは元のエラーを返す
                $this->writeLog(sprintf('[export] 実行中の状態を戻せませんでした: %s', $statusError->getMessage()));
            }
            throw $e;
        }

        // 取得できなかったページが残っても、そのページは次の差分出力へ持ち越すため、全件出力は終わったとみなす
        $this->finishStatus((int) $config->id, $options['all'] ? 'success' : null);
        return true;
    }

    /**
     * 書き出しを終えたときに、実行中の状態を戻す（全件出力ならその結果も記録する）
     *
     * DB が一時的に止まっていると書き込みが失敗するため、つなぎ直して
     * CuStatic.statusRetryAttempts 回まで試す。それでも失敗したら例外を投げる。
     *
     * @param int $id cu_static_configs のID
     * @param string|null $fullResult 全件出力の結果（success / error）。差分出力は null
     * @return void
     */
    public function finishStatus(int $id, ?string $fullResult = null): void
    {
        $maxAttempts = max(1, (int) (Configure::read('CuStatic.statusRetryAttempts') ?? 3));
        $wait = max(0, (int) (Configure::read('CuStatic.statusRetryWait') ?? 5));
        for ($attempt = 1; ; $attempt++) {
            try {
                if ($fullResult !== null) {
                    $this->CuStaticConfigs->updateFullResult($id, $fullResult, $fullResult === 'success' ? 0 : null);
                }
                $this->CuStaticConfigs->updateStatus($id, false);
                if ($attempt > 1) {
                    $this->writeLog(sprintf('[export] %d 回目で実行中の状態を戻しました。', $attempt));
                }
                return;
            } catch (\Throwable $e) {
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }
                $this->writeLog(sprintf('[export] 実行中の状態を戻せませんでした（%d 回目）。%d 秒後に DB へつなぎ直して試します: %s', $attempt, $wait, $e->getMessage()));
                if ($wait) {
                    sleep($wait);
                }
                try {
                    // 切れた接続を捨て、次の書き込みでつなぎ直させる
                    $this->CuStaticConfigs->getConnection()->getDriver()->disconnect();
                } catch (\Throwable $disconnectError) {
                }
            }
        }
    }

    /**
     * 差分出力の代わりに、全件出力をやり直すかどうか
     *
     * @param object $config cu_static_configs のエンティティ
     * @return string resume（やり直す）/ gaveup（上限に達した。この回で知らせる）/ stopped（上限に達して知らせ済み）/ none（やり直さない）
     */
    public function decideResumeFull(object $config): string
    {
        if (!(Configure::read('CuStatic.resumeInterruptedFull') ?? true)) {
            return 'none';
        }
        if (!in_array($config->full_result ?? null, ['running', 'error'], true)) {
            return 'none';
        }
        $max = (int) (Configure::read('CuStatic.resumeFullMaxRuns') ?? 3);
        $attempts = (int) ($config->full_attempts ?? 0);
        if ($max > 0 && $attempts >= $max) {
            return $attempts === $max ? 'gaveup' : 'stopped';
        }
        return 'resume';
    }

    /**
     * 通知クラスを返す
     *
     * @return CuStaticNotifier
     */
    protected function getNotifier(): CuStaticNotifier
    {
        return $this->notifier ??= new CuStaticNotifier();
    }

    /**
     * 通知クラスを設定する（テストで差し替え可能）
     *
     * @param CuStaticNotifier $notifier
     * @return void
     */
    public function setNotifier(CuStaticNotifier $notifier): void
    {
        $this->notifier = $notifier;
    }

    /**
     * 直近の書き出しで取得・保存に失敗したページの出力先パスを返す
     *
     * @return array<int, string>
     */
    public function getFailedPaths(): array
    {
        return $this->failedPaths;
    }

    /**
     * 書き出し元のサイトに届くかを確かめる
     *
     * トップページを取得し、接続できない・5xx が続く場合は例外を投げて書き出しを中断する。
     * 4xx・3xx はサーバが応答しているため通す（トップが非公開・リダイレクトのサイトもあるため）。
     * 設定 `CuStatic.preflightCheck` が false の場合は確かめない。
     *
     * @param string $baseUrl
     * @return void
     * @throws RuntimeException 届かない場合
     */
    protected function assertSourceReachable(string $baseUrl): void
    {
        $error = $this->checkSourceReachable($baseUrl);
        if ($error !== null) {
            throw new RuntimeException(sprintf('書き出し元のサイトに接続できないため中断しました（出力先・差分キューは変更していません）: %s（%s）', rtrim($baseUrl, '/') . '/', $error));
        }
    }

    /**
     * 書き出し元のサイト（トップページ）に届くかを確かめ、届かない理由を返す
     *
     * 設定 `CuStatic.preflightCheck` が false の場合は確かめずに届くものとする。
     *
     * @param string $baseUrl
     * @return string|null 届く場合は null、届かない場合は理由
     */
    protected function checkSourceReachable(string $baseUrl): ?string
    {
        if (!(Configure::read('CuStatic.preflightCheck') ?? true)) {
            return null;
        }
        $url = rtrim($baseUrl, '/') . '/';
        $maxAttempts = max(1, (int) (Configure::read('CuStatic.httpMaxAttempts') ?? 3));
        $client = new Client(['ssl_verify_peer' => false, 'ssl_verify_peer_name' => false, 'ssl_verify_host' => false]);
        $lastError = '';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $status = $client->get($url)->getStatusCode();
                if ($status < 500) {
                    return null;
                }
                $lastError = 'HTTP ' . $status;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
            if ($attempt < $maxAttempts) {
                usleep(300000);
            }
        }
        return $lastError;
    }

    /**
     * 取得に失敗したページだけを、少し待ってから取得し直す
     *
     * 設定 `CuStatic.retryFailedPages` の回数だけ、`CuStatic.retryWait` 秒待ってから取得し直す。
     * 取得し直す前に書き出し元のサイトに届くかを確かめ、届かなければ取得し直さない
     * （止まっているサーバに問い合わせ続けないため）。取得できたページは $this->failedPaths から外れる。
     *
     * @param array $jobs この回のすべてのジョブ
     * @param string $baseUrl
     * @param int $workers 並列ワーカー数（1 以下なら順に取得する）
     * @return void
     */
    protected function retryFailedJobs(array $jobs, string $baseUrl, int $workers = 1): void
    {
        $passes = max(0, (int) (Configure::read('CuStatic.retryFailedPages') ?? 1));
        $wait = max(0, (int) (Configure::read('CuStatic.retryWait') ?? 30));
        $jobsByPath = array_column($jobs, null, 'path');

        for ($pass = 1; $pass <= $passes && $this->failedPaths; $pass++) {
            $failed = array_values(array_unique($this->failedPaths));
            $retryJobs = array_values(array_intersect_key($jobsByPath, array_flip($failed)));
            if (!$retryJobs) {
                return;
            }
            $this->writeLog(sprintf('[export][%s] 取得に失敗したページ %d 件を、%d 秒後に取得し直します（%d 回目）', $this->modeLabel, count($retryJobs), $wait, $pass));
            $this->sleepSeconds($wait);
            $error = $this->checkSourceReachable($baseUrl);
            if ($error !== null) {
                $this->writeLog(sprintf('[export][%s] 書き出し元のサイトに接続できないため、取得し直しません（%s）', $this->modeLabel, $error));
                return;
            }

            // ジョブの無い失敗（取得し直せないもの）は失敗のまま残し、取得し直す分だけ数え直す
            $this->failedPaths = array_values(array_diff($failed, array_column($retryJobs, 'path')));
            $before = count($this->failedPaths);
            if ($workers > 1 && function_exists('pcntl_fork')) {
                $this->exportParallel($retryJobs, $workers);
            } else {
                $this->runJobs($retryJobs);
            }
            $this->failedPaths = array_values(array_unique($this->failedPaths));
            $stillFailed = count($this->failedPaths) - $before;
            $this->writeLog(sprintf('[export][%s] 取得し直した結果（成功 %d 件 / 失敗 %d 件）', $this->modeLabel, count($retryJobs) - $stillFailed, $stillFailed));
        }
    }

    /**
     * 指定の秒数だけ待つ（テストで差し替えられるよう分けている）
     *
     * @param int $seconds
     * @return void
     */
    protected function sleepSeconds(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    /**
     * 前回までの書き出しで取得できなかったページを、ジョブの形で返す
     *
     * 設定 `CuStatic.retryMaxRuns` が 0 の場合や、表が無い場合（プラグインの更新前）は返さない。
     *
     * @param string $exportPath
     * @return array<string, array{url: string, path: string, publish: bool}> 出力先パス => ジョブ
     */
    protected function loadCarriedOverJobs(string $exportPath): array
    {
        if ((int) (Configure::read('CuStatic.retryMaxRuns') ?? 5) <= 0) {
            return [];
        }
        try {
            return $this->CuStaticRetries->findJobs($exportPath);
        } catch (\Throwable $e) {
            $this->writeLog(sprintf('[export][%s] 取得し直すページを読めませんでした（プラグインの更新が済んでいない可能性があります）: %s', $this->modeLabel, $e->getMessage()));
            return [];
        }
    }

    /**
     * 取得できなかったページを、次の差分出力へ持ち越すために記録する
     *
     * 失敗が設定 `CuStatic.retryMaxRuns` の回数に達したページは、取り直しをやめてログに残す。
     * 記録に失敗しても書き出し自体は止めない。
     *
     * @param array $jobs 記録の対象とするジョブ
     * @param bool $full 全件出力かどうか
     * @return void
     */
    protected function recordCarryOver(array $jobs, bool $full): void
    {
        $maxRuns = (int) (Configure::read('CuStatic.retryMaxRuns') ?? 5);
        if ($maxRuns <= 0 || (!$full && !$jobs)) {
            return;
        }
        try {
            $givenUp = $this->CuStaticRetries->record($jobs, $this->failedPaths, $maxRuns, $full);
        } catch (\Throwable $e) {
            $this->writeLog(sprintf('[export][%s] 取得できなかったページを記録できませんでした（プラグインの更新が済んでいない可能性があります）: %s', $this->modeLabel, $e->getMessage()));
            return;
        }
        foreach ($givenUp as $path) {
            $this->writeLog(sprintf('[export][%s] %d 回続けて取得できなかったため、取り直しをやめます: %s', $this->modeLabel, $maxRuns, $path));
        }
        $failedTracked = array_intersect($this->failedPaths, array_column($jobs, 'path'));
        $carried = count(array_unique($failedTracked)) - count($givenUp);
        if ($carried > 0) {
            $this->writeLog(sprintf('[export][%s] 取得できなかったページ %d 件を、次の差分出力で取得し直します', $this->modeLabel, $carried));
        }
    }

    /**
     * ジョブを順に書き出す
     *
     * 失敗したページは $this->failedPaths に記録する。失敗が `CuStatic.abortAfterConsecutiveFailures`
     * 件続いたら、Web サーバ等が止まっているとみなして残りを処理せず、すべて失敗として記録する
     * （止まっているサーバに全ページを何度も問い合わせ続けないため）。
     *
     * @param array $jobs [['url' => string, 'path' => string, 'publish' => bool], ...]
     * @param callable|null $onDone 1件処理するごとに、ジョブの添字(int)を受け取る
     * @param callable|null $onFailed 失敗したページの出力先パス(string)を受け取る
     * @return void
     */
    protected function runJobs(array $jobs, ?callable $onDone = null, ?callable $onFailed = null): void
    {
        $limit = max(0, (int) (Configure::read('CuStatic.abortAfterConsecutiveFailures') ?? 20));
        $consecutive = 0;
        $jobs = array_values($jobs);
        foreach ($jobs as $index => $job) {
            $before = count($this->failedPaths);
            $this->exportHtml($job['url'], $job['path'], $job['publish']);
            if (count($this->failedPaths) > $before) {
                $consecutive++;
                if ($onFailed) {
                    $onFailed($job['path']);
                }
            } else {
                $consecutive = 0;
            }
            if ($onDone) {
                $onDone($index);
            }
            if ($limit && $consecutive >= $limit) {
                $rest = array_slice($jobs, $index + 1);
                $this->writeLog(sprintf('[export][%s] 取得の失敗が %d 件続いたため、残り %d 件の書き出しを中断します。', $this->modeLabel, $consecutive, count($rest)));
                foreach ($rest as $restJob) {
                    $this->failedPaths[] = $restJob['path'];
                    if ($onFailed) {
                        $onFailed($restJob['path']);
                    }
                }
                return;
            }
        }
    }

    /**
     * 取得に失敗したページを含む差分キューの ID を返す
     *
     * @param array<int, array<int, string>> $itemPaths キューID => そのキューで書き出すページの出力先パス
     * @param array<int, string> $failedPaths 失敗したページの出力先パス
     * @return array<int, int>
     */
    protected function findQueueIdsWithFailedPaths(array $itemPaths, array $failedPaths): array
    {
        $failed = array_flip($failedPaths);
        $ids = [];
        foreach ($itemPaths as $id => $paths) {
            foreach ($paths as $path) {
                if (isset($failed[$path])) {
                    $ids[] = $id;
                    break;
                }
            }
        }
        return $ids;
    }

    /**
     * 書き出し後コマンドの実行クラスを設定する
     *
     * @param CuStaticCommandRunner $runner
     * @return void
     */
    public function setCommandRunner(CuStaticCommandRunner $runner): void
    {
        $this->commandRunner = $runner;
    }

    /**
     * 設定 `CuStatic.afterExportCommands` のコマンドを実行する
     *
     * コマンドの失敗・例外はログに記録するのみで、書き出し処理へは伝播させない。
     *
     * @param array $context exportPath / mode / jobCount / deleteCount / publicUrl / baseUrl
     * @param CuStaticProgressReporter|null $progress
     * @return void
     */
    protected function runAfterExportCommands(array $context, ?CuStaticProgressReporter $progress = null): void
    {
        try {
            $this->commandRunner ??= new CuStaticCommandRunner();
            $this->commandRunner->runAll($context, $progress);
        } catch (\Throwable $e) {
            $this->writeLog(sprintf('[afterExportCommand] エラー: %s', $e->getMessage()));
        }
    }

    /**
     * 指定URLのHTMLを取得してファイルに保存する
     *
     * @param string $url
     * @param string $path
     * @param bool $publish
     * @return void
     */
    public function exportHtml(string $url, string $path, bool $publish = true): void
    {
        $dir = dirname($path);
        // 並列実行時は複数ワーカーが同一ディレクトリを同時に作成しようとするため、
        // 競合（mkdir 失敗＝他ワーカーが先に作成）を許容する。作成後も存在しなければ失敗として扱う。
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->writeLog(sprintf('[exportHtml][%s] ディレクトリ作成失敗: %s', $this->modeLabel, $dir));
            $this->failedPaths[] = $path;
            return;
        }

        if (!$publish) {
            // 非公開コンテンツは空ファイルを設置
            file_put_contents($path, '');
            $this->writeLog(sprintf('[exportHtml][%s] 非公開（空ファイル）: %s', $this->modeLabel, $path));
            return;
        }

        $maxAttempts = max(1, (int) (Configure::read('CuStatic.httpMaxAttempts') ?? 3));
        $client = new Client(['ssl_verify_peer' => false, 'ssl_verify_peer_name' => false, 'ssl_verify_host' => false]);
        $lastError = '';

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $this->fetchFollowingRedirects($client, $url);
                // isOk() は 3xx も真になるため、2xx だけを保存する
                if ($response->isSuccess()) {
                    $content = $this->convertContent($response->getBody()->getContents(), $url, $path);
                    file_put_contents($path, $content);
                    $this->writeLog(sprintf('[exportHtml][%s] 出力完了: %s', $this->modeLabel, $path));
                    return;
                }

                $status = $response->getStatusCode();
                // 追い切れなかったリダイレクト（別ホスト・回数超過）と 4xx は、リトライしても結果が変わらないため即時打ち切り
                if ($status < 500) {
                    $this->writeLog(sprintf('[exportHtml][%s] HTTPエラー %d（スキップ）: %s', $this->modeLabel, $status, $url));
                    return;
                }
                $lastError = 'HTTP ' . $status;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }

            if ($attempt < $maxAttempts) {
                usleep(300000); // 0.3秒待って再試行
            }
        }

        // リトライ上限。一時障害で誤った白紙ページを残さないよう空ファイルは作成せず、失敗としてログに残す。
        // 失敗したページは記録し、差分キューを残す・書き出し後コマンドを止める等の判断に使う。
        $this->writeLog(sprintf('[exportHtml][%s] 取得失敗（%d回試行, %s）: %s', $this->modeLabel, $maxAttempts, $lastError, $url));
        $this->failedPaths[] = $path;
    }

    /**
     * 同じホスト内のリダイレクトを追って取得する
     *
     * フォルダ・ブログ一覧は /about/index・/news/index?page=2 の形で取得するため、
     * サイト側で index を / へ 301 している場合（SEO でよくある設定）に、
     * リダイレクトの応答本文を保存してしまわないよう、行き先を取得する。
     *
     * @param Client $client
     * @param string $url
     * @return \Cake\Http\Client\Response 最後に受け取った応答（追えなかった場合は 3xx のまま）
     */
    private function fetchFollowingRedirects(Client $client, string $url): \Cake\Http\Client\Response
    {
        $response = $client->get($url);
        for ($i = 0; $i < self::MAX_REDIRECTS && $response->isRedirect(); $i++) {
            $next = CuStaticUtil::resolveRedirectUrl($url, $response->getHeaderLine('Location'));
            if ($next === null) {
                break;
            }
            $url = $next;
            $response = $client->get($url);
        }
        return $response;
    }

    /**
     * 取得したHTML/RSS等を静的出力向けに変換する
     *
     * 処理順:
     *  1. 揮発値の正規化（html / rss / xml）
     *  2. 内部URLの静的URL化（html: <a href>・canonical・og:url / rss・xml: <link>・<guid>）
     *  3. 取得元URL → 公開URL の置き換え（html / rss / xml。public_url 設定時のみ）
     *     取得元と公開URLでパスが違う（サブフォルダ設置の取得元をルートで公開する等）ときは、
     *     ルート相対のパス（/sub/… → /…）も置き換える
     *  4. CuStatic.filterHtml イベント（html のみ）
     * 2 は取得元ホストで内部リンクを判定するため、3 より前に行う必要がある。
     *
     * @param string $content 取得した内容
     * @param string $url 取得元URL
     * @param string $path 出力先パス（拡張子で処理を切り替える）
     * @return string
     */
    public function convertContent(string $content, string $url, string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if (!in_array($extension, ['html', 'rss', 'xml'], true)) {
            return $content;
        }

        // RSS にもアップロードファイルURLの乱数クエリ（enclosure 等）が含まれるため正規化する
        $content = $this->normalizeHtml($content);

        if ($extension === 'html') {
            $content = CuStaticUtil::convertHtmlLinks($content, $url);
            $content = CuStaticUtil::convertHeadUrls($content, $url);
        } else {
            $content = CuStaticUtil::convertFeedLinks($content, $url);
        }

        if ($this->rewriteToUrl !== '') {
            $content = CuStaticUtil::replaceOrigins($content, $this->rewriteFromUrls, $this->rewriteToUrl);
            if ($this->rewriteFromPaths) {
                $content = CuStaticUtil::replaceBasePaths($content, $this->rewriteFromPaths, $this->rewriteToPath);
            }
        }

        if ($extension === 'html') {
            // 生成HTMLのフィルタフック。アドオンは <script>/<link> の注入や
            // 追加のリンク書き換え等に利用できる。リスナーが $event->setResult() に文字列を入れると置き換わる（値を返すのは CakePHP 5.2 から非推奨）。
            // 並列（fork子）でも発火する（グローバル登録リスナーは fork 前に登録済み）。
            $filtered = $this->dispatchEvent('CuStatic.filterHtml', [
                'html' => $content,
                'url' => $url,
                'path' => $path,
            ])->getResult();
            if (is_string($filtered)) {
                $content = $filtered;
            }
        }

        return $content;
    }

    /**
     * 取得元URL → 公開URL の置き換え設定を行う
     *
     * 公開URLが空、または設定 `CuStatic.rewritePublicUrl` が false の場合は置き換えない（従来動作）。
     *
     * @param string $baseUrl 書き出しに使う取得元ベースURL
     * @param string $publicUrl 公開URL（オプション設定 public_url）
     * @return void
     */
    public function configureUrlRewrite(string $baseUrl, string $publicUrl): void
    {
        $publicUrl = rtrim(trim($publicUrl), '/');
        if ($publicUrl === '' || !(Configure::read('CuStatic.rewritePublicUrl') ?? true)) {
            $this->rewriteFromUrls = [];
            $this->rewriteToUrl = '';
            $this->rewriteFromPaths = [];
            $this->rewriteToPath = '';
            return;
        }
        $this->rewriteFromUrls = $this->getRewriteFromUrls($baseUrl);
        $this->rewriteToUrl = $publicUrl;

        // 取得元のベースパス（サブフォルダ設置の /sub 等）が公開URLのパスと違うときは、
        // ルート相対のリンク・画像等のパスも置き換える（出力ファイルはベースパスを含まない位置に置くため）
        $this->rewriteToPath = rtrim((string) (parse_url($publicUrl, PHP_URL_PATH) ?? ''), '/');
        $this->rewriteFromPaths = [];
        foreach ($this->rewriteFromUrls as $url) {
            $path = rtrim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
            if ($path !== '' && $path !== $this->rewriteToPath && !in_array($path, $this->rewriteFromPaths, true)) {
                $this->rewriteFromPaths[] = $path;
            }
        }
    }

    /**
     * 公開URLへ置き換える取得元URLの一覧を返す
     *
     * 取得元ベースURLに加え、ヘルパーがフルURL生成に使うサイトURL（BcEnv.siteUrl / sslUrl）も対象とする。
     *
     * @param string $baseUrl
     * @return array<int, string>
     */
    public function getRewriteFromUrls(string $baseUrl): array
    {
        $urls = [
            $baseUrl,
            (string) (Configure::read('BcEnv.siteUrl') ?? ''),
            (string) (Configure::read('BcEnv.sslUrl') ?? ''),
        ];
        $result = [];
        foreach ($urls as $url) {
            $url = rtrim(trim($url), '/');
            if ($url !== '' && !in_array($url, $result, true)) {
                $result[] = $url;
            }
        }
        return $result;
    }

    /**
     * 静的出力向けにHTMLを正規化する
     *
     * 動的レンダリング由来の揮発値（毎回変わる乱数・セッショントークン）を取り除き、
     * 内容が同じなら常に同じバイト列になる（決定論的な）出力にする。
     * 除去しないと再書き出しのたびに全HTMLが変わり、git/rsync での差分検出が機能しない。
     *
     * - アップロードファイルURLの乱数クエリ除去
     *   （BcUploadHelper::uploadImage がレンダリングごとに '?' . rand() を付与するため）
     * - ブログコメント投稿フォームの除去
     *   （CSRF・captcha はセッション前提のため静的サイトでは送信不能。コメント一覧は残る）
     *
     * @param string $html
     * @return string
     */
    public function normalizeHtml(string $html): string
    {
        if (Configure::read('CuStatic.normalizeUploadQuery') ?? true) {
            // /files/ 配下のアップロードファイルURLに付いた「数字のみ」のクエリだけを除去する
            //（意味のあるクエリパラメータ付きURLには影響しない）
            $html = (string) preg_replace(
                '#([^"\'\s]*/files/[^"\'?\s]+\.(?:jpe?g|png|gif|webp|svg|bmp|pdf))\?\d+#i',
                '$1',
                $html
            );
        }
        if (Configure::read('CuStatic.removeBlogCommentForm') ?? true) {
            $html = (string) preg_replace(
                '#<form[^>]*\bid="BlogCommentAddForm".*?</form>#is',
                '',
                $html
            );
            $html = (string) preg_replace(
                '#<script[^>]*\bid="BlogCommentsScripts"[^>]*></script>#i',
                '',
                $html
            );
        }
        return $html;
    }

    /**
     * PCNTL fork によるURL群の並列出力
     *
     * fork 前にDBコネクションを閉じ、各子プロセスで再接続する。
     * 進捗は一時ファイル（完了ジョブ1件につき1ファイル）で親プロセスに集計し、
     * $onProgress コールバック経由で呼び出し元へ完了件数を通知する。
     *
     * 子プロセスで取得に失敗したページは一時ファイルで親プロセスへ伝え、$this->failedPaths に集める。
     * 子プロセスが異常終了した場合は、完了の印が無いジョブを失敗として扱う。
     *
     * @param array $jobs
     * @param int $workers
     * @param callable|null $onProgress 完了件数(int)を受け取る進捗コールバック
     * @return void
     */
    public function exportParallel(array $jobs, int $workers, ?callable $onProgress = null): void
    {
        $total = count($jobs);
        if ($total === 0) {
            return;
        }

        $chunks = array_chunk($jobs, (int) ceil($total / $workers));

        // 子プロセスとの受け渡し用の一時ディレクトリ
        //  - progress: 完了ジョブ1件につき1ファイル（進捗の集計と、異常終了した子の未処理ジョブの検出に使う）
        //  - failed: 子プロセスごとに、取得に失敗したページの出力先パスを1行ずつ追記する
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cu_static_progress_' . getmypid();
        $progressDir = $workDir . DIRECTORY_SEPARATOR . 'progress';
        $failedDir = $workDir . DIRECTORY_SEPARATOR . 'failed';
        foreach ([$progressDir, $failedDir] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
        }

        // fork 前にDBコネクションを解放（親・子それぞれで再接続し、コネクション共有を避ける）
        \Cake\Datasource\ConnectionManager::get('default')->getDriver()->disconnect();

        $pids = [];
        foreach ($chunks as $chunkIndex => $chunk) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('pcntl_fork() に失敗しました。');
            }

            if ($pid === 0) {
                // 子プロセス: DB再接続して担当チャンクを処理
                \Cake\Datasource\ConnectionManager::get('default')->getDriver()->connect();
                $failedFile = $failedDir . DIRECTORY_SEPARATOR . $chunkIndex;
                $this->runJobs(
                    $chunk,
                    function (int $jobIndex) use ($progressDir, $chunkIndex) {
                        touch($progressDir . DIRECTORY_SEPARATOR . $chunkIndex . '_' . $jobIndex);
                    },
                    function (string $path) use ($failedFile) {
                        // 途中で異常終了しても、それまでの失敗が親に伝わるよう1件ずつ追記する
                        file_put_contents($failedFile, $path . "\n", FILE_APPEND | LOCK_EX);
                    }
                );
                exit(0);
            }

            $pids[] = $pid;
        }

        // 親プロセス: 自身のDB接続を張り直す（子とは別コネクション）
        \Cake\Datasource\ConnectionManager::get('default')->getDriver()->connect();

        $this->waitWithProgress($pids, $progressDir, $total, $onProgress ?? function (int $done) {
        });
        $this->collectParallelFailures($chunks, $progressDir, $failedDir);
        $this->deleteDirectory($workDir);
    }

    /**
     * 並列出力の子プロセスが失敗したページを集めて $this->failedPaths に加える
     *
     * 子プロセスが記録した失敗に加え、完了の印が無いジョブ（子プロセスが異常終了した等）も失敗とする。
     *
     * @param array $chunks 子プロセスごとのジョブ
     * @param string $progressDir 完了の印のディレクトリ
     * @param string $failedDir 失敗の記録のディレクトリ
     * @return void
     */
    private function collectParallelFailures(array $chunks, string $progressDir, string $failedDir): void
    {
        foreach ($chunks as $chunkIndex => $chunk) {
            $failedFile = $failedDir . DIRECTORY_SEPARATOR . $chunkIndex;
            $recorded = is_file($failedFile) ? (file($failedFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            foreach ($recorded as $path) {
                $this->failedPaths[] = $path;
            }
            $recorded = array_flip($recorded);
            $missing = 0;
            foreach (array_values($chunk) as $jobIndex => $job) {
                if (!isset($recorded[$job['path']]) && !is_file($progressDir . DIRECTORY_SEPARATOR . $chunkIndex . '_' . $jobIndex)) {
                    $this->failedPaths[] = $job['path'];
                    $missing++;
                }
            }
            if ($missing) {
                $this->writeLog(sprintf('[export][%s] 処理されなかったジョブ %d 件を失敗として扱います（ワーカー %d）', $this->modeLabel, $missing, $chunkIndex));
            }
        }
    }

    /**
     * 子プロセスの完了を待機しながら、一時ファイル数から進捗を集計する
     *
     * @param int[] $pids 監視対象の子プロセスID
     * @param string $progressDir 進捗マーカーファイルのディレクトリ
     * @param int $total 全ジョブ件数
     * @param callable $onProgress 完了件数(int)を受け取る進捗コールバック
     * @return void
     */
    private function waitWithProgress(array $pids, string $progressDir, int $total, callable $onProgress): void
    {
        $running = array_fill_keys($pids, true);
        while (in_array(true, $running, true)) {
            foreach ($pids as $pid) {
                if (!$running[$pid]) {
                    continue;
                }
                $result = pcntl_waitpid($pid, $status, WNOHANG);
                if ($result === $pid || $result === -1) {
                    $running[$pid] = false;
                }
            }
            $onProgress(min($this->countProgressMarkers($progressDir), $total));
            if (in_array(true, $running, true)) {
                usleep(200000); // 0.2秒待機してから再ポーリング
            }
        }
        // 最終集計
        $onProgress(min($this->countProgressMarkers($progressDir), $total));
    }

    /**
     * 進捗マーカーファイル数を数える
     *
     * @param string $progressDir
     * @return int
     */
    private function countProgressMarkers(string $progressDir): int
    {
        return count(glob($progressDir . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    /**
     * PID 付きでログを書き出す
     *
     * 並列（PCNTL）実行時に、どのプロセス（親/各ワーカー）の出力かを判別できるよう
     * すべてのメッセージ先頭にプロセスIDを付与する。
     *
     * @param string $message
     * @return void
     */
    private function writeLog(string $message): void
    {
        Log::write('info', sprintf('[pid:%d] %s', getmypid(), $message), ['scope' => [LOG_CU_STATIC]]);
    }

    /**
     * 静的アセットをコピーする
     *
     * baserCMS5 ではテーマもプラグインで、資産は plugins/{Theme}/webroot を
     * URL /{underscore(Theme)}/ で配信する。よってテーマ・テーマ梱包プラグイン・
     * 設定プラグインの webroot を、いずれも同一方式でコピーする。
     *
     * @param string $exportPath 出力先フォルダパス
     * @param array $themes 対象テーマ名の配列
     * @param array $skipPaths webroot 直下のコピーで、ほかに除くフォルダ（作業用のフォルダに作るときの出力先）
     * @return void
     */
    public function copyAssets(string $exportPath, array $themes = [], array $skipPaths = []): void
    {
        $baseDir = rtrim(Configure::read('App.www_root') ?? WWW_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $rsyncCommand = Configure::read('CuStatic.rsyncCommand') ?? '';

        // webroot 直下の共通静的ファイル（アップロードファイル等）
        foreach (['css', 'js', 'img', 'files'] as $dir) {
            $src = $baseDir . $dir . DIRECTORY_SEPARATOR;
            if (!is_dir($src)) {
                continue;
            }
            // files など大きいフォルダは数分かかるため、始める前にもログを出す（管理画面のログ表示で進み具合が分かるように）
            $this->writeLog('[copyAssets] コピーしています… ' . $src);
            $started = microtime(true);
            $this->copyDirectory($src, $exportPath . $dir . DIRECTORY_SEPARATOR, $rsyncCommand);
            $this->writeLog(sprintf('[copyAssets] %s（%d 秒）', $src, (int) round(microtime(true) - $started)));
        }

        // テーマ本体 + テーマ梱包プラグイン + 設定プラグインの webroot をコピー
        $webrootPlugins = $themes;
        foreach ($themes as $theme) {
            $webrootPlugins = array_merge($webrootPlugins, \BaserCore\Utility\BcUtil::getThemesPlugins($theme));
        }
        $webrootPlugins = array_merge($webrootPlugins, Configure::read('CuStatic.plugins') ?? []);
        $webrootPlugins = array_values(array_unique(array_filter($webrootPlugins)));

        foreach ($webrootPlugins as $pluginName) {
            $pluginPath = \BaserCore\Utility\BcUtil::getPluginPath($pluginName);
            if (!$pluginPath || !is_dir($pluginPath . 'webroot')) {
                $this->writeLog('[copyAssets] webroot なしスキップ: ' . $pluginName);
                continue;
            }
            $src = $pluginPath . 'webroot' . DIRECTORY_SEPARATOR;
            $dst = $exportPath . \Cake\Utility\Inflector::underscore($pluginName) . DIRECTORY_SEPARATOR;
            $this->copyDirectory($src, $dst, $rsyncCommand);
            $this->writeLog('[copyAssets] plugin ' . $pluginName . ' -> ' . $dst);
        }

        // webroot 直下のファイル・フォルダ（favicon・robots.txt 等）
        if (Configure::read('CuStatic.copyRootFiles') ?? true) {
            $copied = $this->copyRootFiles($baseDir, $exportPath, $skipPaths);
            if ($copied) {
                $this->writeLog('[copyAssets] webroot 直下: ' . implode(', ', $copied));
            }
        }
    }

    /**
     * webroot 直下のファイル・フォルダを出力先へコピーする
     *
     * favicon・apple-touch-icon・robots.txt・ads.txt・PDF など、テーマやプラグインに属さず
     * webroot 直下に置いたものを静的サイトにも載せる。次のものはコピーしない。
     * - css・js・img・files（copyAssets() がコピーする）
     * - プラグインのアセット（シンボリックリンク、有効なプラグイン名のフォルダ）
     * - PHP のファイル、. で始まるもの（.htaccess 等）、web.config
     * - 出力先そのもの（webroot の中に出力先を作った場合）
     * - 設定 `CuStatic.rootExclude` に挙げた名前
     *
     * @param string $wwwRoot webroot のパス（末尾の区切り文字つき）
     * @param string $exportPath 出力先フォルダパス（末尾の区切り文字つき）
     * @param array $skipPaths ほかに除くフォルダ（作業用のフォルダに作るときの出力先）
     * @return array<int, string> コピーした名前
     */
    public function copyRootFiles(string $wwwRoot, string $exportPath, array $skipPaths = []): array
    {
        $exclude = array_merge(
            ['css', 'js', 'img', 'files', 'web.config'],
            array_map(fn($name) => \Cake\Utility\Inflector::underscore($name), \Cake\Core\Plugin::loaded()),
            (array) (Configure::read('CuStatic.rootExclude') ?? [])
        );
        $skipReals = [];
        foreach (array_merge([$exportPath], $skipPaths) as $skipPath) {
            $skipReals[] = realpath((string) $skipPath) ?: rtrim((string) $skipPath, DIRECTORY_SEPARATOR);
        }
        $rsyncCommand = Configure::read('CuStatic.rsyncCommand') ?? '';

        $copied = [];
        foreach (scandir($wwwRoot) ?: [] as $name) {
            $src = $wwwRoot . $name;
            if (
                $name === '' || $name[0] === '.'
                || in_array($name, $exclude, true)
                || is_link($src)
                || (is_file($src) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'php')
            ) {
                continue;
            }
            if (is_dir($src)) {
                $srcReal = realpath($src) ?: $src;
                // 出力先が webroot の中にあるとき、出力先そのもの・出力先を含むフォルダはコピーしない
                foreach ($skipReals as $skipReal) {
                    if (str_starts_with($skipReal . DIRECTORY_SEPARATOR, $srcReal . DIRECTORY_SEPARATOR)) {
                        continue 2;
                    }
                }
                $this->copyDirectory($src . DIRECTORY_SEPARATOR, $exportPath . $name . DIRECTORY_SEPARATOR, $rsyncCommand);
            } elseif (is_file($src)) {
                if (!copy($src, $exportPath . $name)) {
                    $this->copyFailed = true;
                    $this->writeLog('[copyRootFiles] コピーできませんでした: ' . $exportPath . $name);
                }
            } else {
                continue;
            }
            $copied[] = $name;
        }
        return $copied;
    }

    /**
     * 設定 `CuStatic.redirects` を、出力先のリダイレクトの一覧のファイル（既定 `_redirects`）に書き出す
     *
     * 1行に「元のURL 先のURL 301」。Cloudflare Workers Static Assets・Pages、Netlify が読む形式。
     * 一覧が空なら書き出さない。
     *
     * @param string $exportPath 出力先フォルダパス（末尾の区切り文字つき）
     * @return int 書き出した行数
     */
    public function writeRedirects(string $exportPath): int
    {
        $redirects = (array) (Configure::read('CuStatic.redirects') ?? []);
        $file = (string) (Configure::read('CuStatic.redirectsFile') ?? '_redirects');
        if (!$redirects || $file === '') {
            return 0;
        }
        $lines = [];
        foreach ($redirects as $from => $to) {
            $from = trim((string) $from);
            $to = trim((string) $to);
            if ($from === '' || $to === '' || preg_match('/\s/', $from . $to)) {
                $this->writeLog(sprintf('[writeRedirects] 空・空白を含むため飛ばしました: %s => %s', $from, $to));
                continue;
            }
            $lines[] = $from . ' ' . $to . ' 301';
        }
        if (!$lines) {
            return 0;
        }
        file_put_contents($exportPath . basename($file), implode("\n", $lines) . "\n");
        $this->writeLog(sprintf('[writeRedirects] %s を書き出しました（%d 件）', basename($file), count($lines)));
        return count($lines);
    }

    /**
     * ベースURLを取得する
     *
     * @param string $configBaseUrl
     * @return string
     */
    public function getBaseUrl(string $configBaseUrl = ''): string
    {
        if ($configBaseUrl !== '') {
            return rtrim($configBaseUrl, '/');
        }
        $sslUrl = Configure::read('BcEnv.sslUrl') ?? '';
        $siteUrl = Configure::read('BcEnv.siteUrl') ?? '';
        return rtrim($sslUrl ?: $siteUrl, '/');
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * 有効なサイトIDの一覧を返す
     *
     * @return array
     */
    private function getActiveSiteIds(): array
    {
        $ids = $this->Sites->find()
            ->where(['status' => true])
            ->all()
            ->map(fn($s) => $s->id)
            ->toArray();
        $ids[] = 0; // メインサイト
        return $ids;
    }

    /**
     * 対象サイトに適用されているテーマ一覧を取得する（コアフロントテーマを含む）
     *
     * @param array $siteIds
     * @return array
     */
    private function getTargetThemes(array $siteIds): array
    {
        $realSiteIds = array_filter($siteIds, fn($id) => (int) $id > 0);
        $themes = [];
        if ($realSiteIds) {
            $themes = $this->Sites->find()
                ->where(['id IN' => $realSiteIds])
                ->all()
                ->map(fn($s) => $s->theme)
                ->toList();
        }

        $coreFrontTheme = Configure::read('BcApp.coreFrontTheme');
        if ($coreFrontTheme) {
            $themes[] = $coreFrontTheme;
        }

        return array_values(array_unique(array_filter($themes)));
    }

    /**
     * 全件モードの出力ジョブリストを構築する
     *
     * @param array $siteIds 対象サイトIDリスト
     * @param array $targetConfig 出力対象設定
     * @param string $exportPath 出力先パス
     * @param string $baseUrl 出力時に使うベースURL（設定 base_url を反映済み）
     * @return array [['url' => string, 'path' => string, 'publish' => bool], ...]
     */
    private function buildJobs(array $siteIds, array $targetConfig, string $exportPath, string $baseUrl): array
    {
        $jobs = [];
        $enableTypes = Configure::read('CuStatic.types') ?? [];
        $modePrefix = 'main_';

        $contents = $this->Contents->find()
            ->where([
                'site_id IN' => $siteIds,
                'type IN' => $enableTypes,
                'status' => true,
            ])
            ->orderBy(['site_id' => 'ASC', 'lft' => 'ASC'])
            ->all();

        foreach ($contents as $content) {
            $siteId = $content->site_id;
            $pageUrl = ltrim($content->url, '/');
            $pagePath = str_replace('/', DIRECTORY_SEPARATOR, $pageUrl);
            $prefix = '_' . $siteId;

            switch ($content->type) {
                case 'ContentFolder':
                    // ルートフォルダ(/)と /index ページは同一の index.html に解決されるため、
                    // addJob() でパスをキーに重複排除する。
                    if ($targetConfig[$modePrefix . 'folder' . $prefix] ?? true) {
                        $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . $pagePath . 'index.html');
                    }
                    break;
                case 'Page':
                case 'ContentLink':
                    // コンテンツリンクは、動的サイトがリンク先へ移動するページを返すので、固定ページと同じ名前で書き出す
                    if ($targetConfig[$modePrefix . 'page' . $prefix] ?? true) {
                        $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . CuStaticUtil::pageFilePath($pagePath));
                    }
                    break;
                case 'BlogContent':
                    $blogJobs = $this->buildBlogJobs($content, $siteId, $targetConfig, $exportPath, $baseUrl, $pageUrl, $pagePath, $modePrefix);
                    $jobs = array_merge($jobs, $blogJobs);
                    break;
                case 'CustomContent':
                    $customJobs = $this->buildCustomContentJobs($content, $siteId, $targetConfig, $exportPath, $baseUrl, $pageUrl, $pagePath, $modePrefix);
                    $jobs = array_merge($jobs, $customJobs);
                    break;
            }
        }

        return array_values($jobs);
    }

    /**
     * カスタムコンテンツ用ジョブリストを構築する（MVP：一覧＋詳細）
     *
     * ブログと同型（Contents に plugin=BcCustomContent/type=CustomContent で登録）だが、
     * 詳細URLは `{url}view/{name|id}`、エントリーは動的テーブル（setup 必須）、RSS・アーカイブ無し。
     *
     * @param object $content Content エンティティ（entity_id = custom_contents.id）
     * @param int $siteId
     * @param array $targetConfig
     * @param string $exportPath
     * @param string $baseUrl
     * @param string $pageUrl
     * @param string $pagePath
     * @param string $modePrefix main_ / diff_
     * @param array $opts forceSingle: bool（差分では false=詳細は個別キューが担当）
     * @return array
     */
    private function buildCustomContentJobs(object $content, int $siteId, array $targetConfig, string $exportPath, string $baseUrl, string $pageUrl, string $pagePath, string $modePrefix = 'main_', array $opts = []): array
    {
        $jobs = [];
        $customContentId = (int) $content->entity_id;

        $info = $this->resolveCustomContent($customContentId);
        if (!$info) {
            $this->writeLog('[buildCustomContentJobs] custom_table_id を解決できません: content_id=' . ($content->id ?? '?'));
            return $jobs;
        }
        $tableId = $info['tableId'];
        $listCount = max((int) $info['listCount'], 1);

        $prefix = $modePrefix . $siteId . '_' . $customContentId;
        $needIndex = (bool) ($targetConfig['custom_index_' . $prefix] ?? true);
        $needSingle = (bool) ($targetConfig['custom_single_' . $prefix] ?? true);
        if (array_key_exists('forceSingle', $opts)) {
            $needSingle = (bool) $opts['forceSingle'];
        }

        $EntriesService = $this->getCustomEntriesService();
        $EntriesService->setup($tableId);

        // 一覧（＋ページネーション）。フロント一覧は index アクション（ブログと同じく /{url}index を取得）。
        if ($needIndex) {
            $indexUrl = $baseUrl . '/' . $pageUrl . 'index';
            $indexPath = $exportPath . $pagePath . 'index';
            $this->addJob($jobs, $indexUrl, $indexPath . '.html');
            $total = (int) $EntriesService->getIndex(['status' => 'publish'])->count();
            $this->addPagingJobs($jobs, $indexUrl, $indexPath, $total, $listCount);
        }

        // 詳細（view/{name|id}）。動的テーブルを最小列でチャンク走査（大量エントリーのメモリ抑制）。
        if ($needSingle) {
            $chunkSize = max(1, (int) (Configure::read('CuStatic.chunkSize') ?? 1000));
            $page = 1;
            do {
                $rows = $EntriesService->getIndex(['status' => 'publish'])
                    ->select(['CustomEntries.id', 'CustomEntries.name'], true)
                    ->limit($chunkSize)
                    ->page($page)
                    ->disableHydration()
                    ->all();

                $rowCount = 0;
                foreach ($rows as $row) {
                    $rowCount++;
                    $slug = !empty($row['name']) ? (string) $row['name'] : (string) $row['id'];
                    $targetUrl = $baseUrl . '/' . $pageUrl . 'view/' . $slug;
                    $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'view/' . $slug);
                    $this->addJob($jobs, $targetUrl, $targetPath . '.html');
                }
                $page++;
            } while ($rowCount === $chunkSize);
        }

        return array_values($jobs);
    }

    /**
     * Content(customContentId) から custom_table_id と list_count を解決する
     *
     * @param int $customContentId custom_contents.id（＝ Content.entity_id）
     * @return array{tableId:int, listCount:int}|null
     */
    private function resolveCustomContent(int $customContentId): ?array
    {
        $CustomContents = TableRegistry::getTableLocator()->get('BcCustomContent.CustomContents');
        $customContent = $CustomContents->find()->where(['CustomContents.id' => $customContentId])->first();
        if (!$customContent || empty($customContent->custom_table_id)) {
            return null;
        }
        return [
            'tableId' => (int) $customContent->custom_table_id,
            'listCount' => (int) ($customContent->list_count ?? 10),
        ];
    }

    /**
     * CustomEntriesService を取得する
     *
     * @return \BcCustomContent\Service\CustomEntriesServiceInterface
     */
    private function getCustomEntriesService()
    {
        return \BaserCore\Utility\BcContainer::get()
            ->get(\BcCustomContent\Service\CustomEntriesServiceInterface::class);
    }

    /**
     * 差分モードの計画（再生成ジョブ・削除対象パス・消し込み対象ID）を構築する
     *
     * キューの各行を action と実公開状態で振り分ける：
     *  - action=delete                           → 静的ファイル削除、行は消し込み
     *  - action=update かつ 公開中               → 再生成ジョブを積み、行は消し込み
     *  - action=update かつ 未来公開             → 生成せず行を保持（次回CRONで再判定＝簡易時限公開）
     *  - action=update かつ 非公開/期限切れ/消失 → 静的ファイル削除、行は消し込み
     *
     * @param array $siteIds
     * @param array $targetConfig
     * @param string $exportPath
     * @param string $baseUrl
     * @return array{jobs:array, deletePaths:array<int,string>, clearIds:array<int,int>, expireIds:array<int,int>, itemPaths:array<int,array<int,string>>} itemPaths はキューID => そのキューで書き出すページの出力先パス
     */
    private function buildDiffPlan(array $siteIds, array $targetConfig, string $exportPath, string $baseUrl): array
    {
        $jobs = [];
        $deletePaths = [];
        $clearIds = [];
        $expireIds = [];
        $itemPaths = [];

        $queued = $this->CuStaticContents->find()
            ->where(['site_id IN' => $siteIds])
            ->all();

        foreach ($queued as $item) {
            $url = (string) $item->url;
            // 出力対象外に設定された種別は生成しない（行は消し込む）
            if (!$this->isQueuedItemTargetEnabled($item, $targetConfig, 'diff_')) {
                $clearIds[] = $item->id;
                continue;
            }

            $action = $item->action ?: 'update';

            if ($action === 'delete') {
                foreach ($this->staticPathsForItem($item, $exportPath) as $p) {
                    $deletePaths[] = $p;
                }
                $clearIds[] = $item->id;
                continue;
            }

            // action = expire: 生成済みで公開終了待ち。終了到来でファイル削除、未到来なら保持（再生成しない）
            if ($action === 'expire') {
                if ($url === '' || $this->resolvePublish($item)['state'] === 'gone') {
                    foreach ($this->staticPathsForItem($item, $exportPath) as $p) {
                        $deletePaths[] = $p;
                    }
                    $clearIds[] = $item->id;
                }
                continue;
            }

            // action = update: 実公開状態で分岐
            if ($url === '') {
                // URL 不明で再生成不能 → 消し込みのみ
                $clearIds[] = $item->id;
                continue;
            }
            $publish = $this->resolvePublish($item);
            if ($publish['state'] === 'future') {
                // 未来公開（開始前）→ 保留（キューに残し次回再判定）
                continue;
            }
            if ($publish['state'] === 'gone') {
                foreach ($this->staticPathsForItem($item, $exportPath) as $p) {
                    $deletePaths[] = $p;
                }
                $clearIds[] = $item->id;
                continue;
            }

            // live → 再生成ジョブ。キューごとに書き出すページを覚えておき、
            // 取得に失敗したページがあればそのキューを消さずに残す（次回の差分出力で再実行）
            $itemJobs = [];
            $this->addDiffJobsForItem($item, $targetConfig, $exportPath, $baseUrl, $itemJobs);
            $jobs = array_merge($jobs, $itemJobs);
            $itemPaths[$item->id] = array_keys($itemJobs);
            if ($publish['futureEnd']) {
                // 公開終了が未来 → 生成後は expire に遷移させ、終了到来まで保持（次回以降は再生成せず削除だけ判定）
                $expireIds[] = $item->id;
            } else {
                $clearIds[] = $item->id;
            }
        }

        // 変更があるときは、テーマで記事一覧等を埋め込んでいるページ（トップ等）も再生成する
        if ($jobs || $deletePaths) {
            foreach ((array) Configure::read('CuStatic.diffExtraUrls') as $extraUrl) {
                $this->addJob($jobs, $baseUrl . '/' . ltrim((string) $extraUrl, '/'), $exportPath . CuStaticUtil::urlToExportPath((string) $extraUrl));
            }
        }

        return [
            'jobs' => array_values($jobs),
            'deletePaths' => array_values(array_unique($deletePaths)),
            'clearIds' => $clearIds,
            'expireIds' => $expireIds,
            'itemPaths' => $itemPaths,
        ];
    }

    /**
     * 差分：キュー1件分の再生成ジョブを積む
     *
     * BlogContent は従属ページ（一覧/カテゴリ/タグ/日付/著者/ページング）を再生成する。
     * 記事詳細は個別 BlogPost キューが担当するため、ここでは生成しない（forceSingle=false）。
     *
     * @param object $item キュー行
     * @param array $targetConfig
     * @param string $exportPath
     * @param string $baseUrl
     * @param array $jobs 追加先（参照渡し・パスキーで重複排除）
     * @return void
     */
    private function addDiffJobsForItem(object $item, array $targetConfig, string $exportPath, string $baseUrl, array &$jobs): void
    {
        $pageUrl = ltrim((string) $item->url, '/');
        $pagePath = str_replace('/', DIRECTORY_SEPARATOR, $pageUrl);

        switch ($item->type) {
            case 'ContentFolder':
                $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . $pagePath . 'index.html');
                break;
            case 'Page':
            case 'ContentLink':
                $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . CuStaticUtil::pageFilePath($pagePath));
                break;
            case 'BlogContent':
                $indexOne = (bool) ($targetConfig['blog_index_one_diff_' . $item->site_id . '_' . $item->entity_id] ?? false);
                $blogJobs = $this->buildBlogJobs(
                    (object) ['entity_id' => $item->entity_id],
                    (int) $item->site_id,
                    $targetConfig,
                    $exportPath,
                    $baseUrl,
                    $pageUrl,
                    $pagePath,
                    'diff_',
                    ['forceSingle' => false, 'indexOnePage' => $indexOne]
                );
                foreach ($blogJobs as $bj) {
                    $this->addJob($jobs, $bj['url'], $bj['path'], $bj['publish']);
                }
                break;
            case 'BlogPost':
                $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . CuStaticUtil::pageFilePath($pagePath));
                break;
            case 'CustomContent':
                // 一覧・ページングを再生成（詳細は個別 CustomEntry キューが担当）
                $customJobs = $this->buildCustomContentJobs(
                    (object) ['entity_id' => $item->entity_id],
                    (int) $item->site_id,
                    $targetConfig,
                    $exportPath,
                    $baseUrl,
                    $pageUrl,
                    $pagePath,
                    'diff_',
                    ['forceSingle' => false]
                );
                foreach ($customJobs as $cj) {
                    $this->addJob($jobs, $cj['url'], $cj['path'], $cj['publish']);
                }
                break;
            case 'CustomEntry':
                $this->addJob($jobs, $baseUrl . '/' . $pageUrl, $exportPath . CuStaticUtil::pageFilePath($pagePath));
                break;
        }
    }

    /**
     * キュー行の実公開状態と「未来の公開終了」有無を評価する
     *
     * @param object $item キュー行
     * @return array{state:string, futureEnd:bool}
     *   state: 'live' 公開中 / 'future' 公開開始前（保留） / 'gone' 非公開・期限切れ・消失
     *   futureEnd: 公開終了日時が未来にある（＝いずれ失効する）
     */
    private function resolvePublish(object $item): array
    {
        if ($item->type === 'BlogPost') {
            $BlogPosts = TableRegistry::getTableLocator()->get('BcBlog.BlogPosts');
            $post = $BlogPosts->find()->where(['BlogPosts.id' => $item->entity_id])->first();
            if (!$post) {
                return ['state' => 'gone', 'futureEnd' => false];
            }
            return $this->publishInfoOf((bool) $post->status, $post->publish_begin, $post->publish_end);
        }

        if ($item->type === 'CustomEntry') {
            // content_id は親 customContentId（BlogPost の content_id=blog_content_id に倣う）
            $info = $this->resolveCustomContent((int) $item->content_id);
            if (!$info) {
                return ['state' => 'gone', 'futureEnd' => false];
            }
            try {
                $EntriesService = $this->getCustomEntriesService();
                $EntriesService->setup($info['tableId']);
                $entry = $EntriesService->getIndex([])
                    ->where(['CustomEntries.id' => $item->entity_id])
                    ->first();
            } catch (\Throwable $e) {
                return ['state' => 'gone', 'futureEnd' => false];
            }
            if (!$entry) {
                return ['state' => 'gone', 'futureEnd' => false];
            }
            return $this->publishInfoOf((bool) $entry->status, $entry->publish_begin, $entry->publish_end);
        }

        // Page / ContentFolder / BlogContent / CustomContent は Contents で判定
        $content = $this->Contents->find()->where(['Contents.id' => $item->content_id])->first();
        if (!$content) {
            return ['state' => 'gone', 'futureEnd' => false];
        }
        return $this->publishInfoOf((bool) $content->status, $content->publish_begin, $content->publish_end);
    }

    /**
     * status / publish_begin / publish_end から公開状態と未来失効有無を判定する
     *
     * @param bool $status 有効な公開フラグ（親フォルダ等を反映した effective 値）
     * @param mixed $begin 公開開始日時（null 可）
     * @param mixed $end 公開終了日時（null 可）
     * @return array{state:string, futureEnd:bool}
     */
    private function publishInfoOf(bool $status, $begin, $end): array
    {
        $now = time();
        $beginTs = $begin ? strtotime((string) $begin) : null;
        $endTs = $end ? strtotime((string) $end) : null;
        $futureEnd = ($endTs !== null && $endTs > $now);

        if ($beginTs !== null && $beginTs > $now) {
            return ['state' => 'future', 'futureEnd' => $futureEnd];
        }
        if ($endTs !== null && $endTs < $now) {
            return ['state' => 'gone', 'futureEnd' => false];
        }
        return ['state' => $status ? 'live' : 'gone', 'futureEnd' => $futureEnd];
    }

    /**
     * キュー行に対応する静的ファイル/ディレクトリのパスを返す（削除用）
     *
     * @param object $item キュー行
     * @param string $exportPath
     * @return array<int,string>
     */
    private function staticPathsForItem(object $item, string $exportPath): array
    {
        $pageUrl = ltrim((string) $item->url, '/');
        $pagePath = str_replace('/', DIRECTORY_SEPARATOR, $pageUrl);

        switch ($item->type) {
            case 'ContentFolder':
                return [$exportPath . $pagePath . 'index.html'];
            case 'BlogContent':
            case 'CustomContent':
                // ブログ/カスタムコンテンツ全体の削除 → 配下ディレクトリごと削除
                return [rtrim($exportPath . $pagePath, DIRECTORY_SEPARATOR)];
            default:
                // Page / ContentLink / BlogPost / CustomEntry
                return [$exportPath . CuStaticUtil::pageFilePath($pagePath)];
        }
    }

    /**
     * 出力先配下の静的ファイル/ディレクトリを安全に削除する
     *
     * exportPath 配下でないパスは（設定ミス等の事故防止のため）削除しない。
     *
     * @param string $path 削除対象
     * @param string $exportPath 出力先ルート
     * @return bool 実際に削除した場合 true（対象なし・配下外は false）
     */
    private function deleteStaticPath(string $path, string $exportPath): bool
    {
        $base = rtrim($exportPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $normalized = rtrim($path, DIRECTORY_SEPARATOR);
        // exportPath 配下限定（配下でない・ルート同一は拒否）
        if ($normalized === '' || strpos($normalized . DIRECTORY_SEPARATOR, $base) !== 0) {
            $this->writeLog(sprintf('[deleteStaticPath][%s] 出力先外のため削除しません: %s', $this->modeLabel, $path));
            return false;
        }

        if (is_dir($normalized)) {
            $this->deleteDirectory($normalized);
            $this->writeLog(sprintf('[deleteStaticPath][%s] ディレクトリ削除: %s', $this->modeLabel, $normalized));
            return true;
        }
        if (is_file($normalized)) {
            @unlink($normalized);
            $this->writeLog(sprintf('[deleteStaticPath][%s] ファイル削除: %s', $this->modeLabel, $normalized));
            return true;
        }

        // 対象が存在しない（既に削除済み等）。件数と実態がずれないよう明示的にログを残す。
        $this->writeLog(sprintf('[deleteStaticPath][%s] 対象なし（スキップ）: %s', $this->modeLabel, $normalized));
        return false;
    }

    /**
     * ブログ用ジョブリストを構築する
     *
     * @param object $content コンテンツエンティティ
     * @param int $siteId
     * @param array $targetConfig
     * @param string $exportPath
     * @param string $baseUrl
     * @param string $pageUrl
     * @param string $pagePath
     * @param string $modePrefix main_ / diff_
     * @param array $opts
     *   - forceSingle: bool 記事詳細生成を強制的に上書き（差分では false=詳細は別キューが担当）
     *   - indexOnePage: bool 記事一覧を1ページ目のみにする（#3 blog_index_one。ページング生成を抑制）
     * @return array
     */
    private function buildBlogJobs(object $content, int $siteId, array $targetConfig, string $exportPath, string $baseUrl, string $pageUrl, string $pagePath, string $modePrefix = 'main_', array $opts = []): array
    {
        $jobs = [];
        $blogContentId = $content->entity_id;
        $prefix = $modePrefix . $siteId . '_' . $blogContentId;
        $BlogContents = TableRegistry::getTableLocator()->get('BcBlog.BlogContents');

        $blogContent = $BlogContents->get($blogContentId);
        $listCount = max((int) ($blogContent->list_count ?? 10), 1);

        // どの集計が必要かを事前判定し、不要な集計・ジョブ蓄積を避ける
        $needIndex = (bool) ($targetConfig['blog_index_' . $prefix] ?? true);
        $needCategory = (bool) ($targetConfig['blog_category_' . $prefix] ?? true);
        $needTag = ($targetConfig['blog_tag_' . $prefix] ?? true) && !empty($blogContent->tag_use);
        $needAuthor = (bool) ($targetConfig['blog_author_' . $prefix] ?? true);
        $needSingle = (bool) ($targetConfig['blog_single_' . $prefix] ?? true);
        // 差分では記事詳細をブログ全体で再生成せず、個別 BlogPost キューが担当するため上書き可能にする
        if (array_key_exists('forceSingle', $opts)) {
            $needSingle = (bool) $opts['forceSingle'];
        }
        $indexOnePage = !empty($opts['indexOnePage']);

        $dateFormats = [];
        if ($targetConfig['blog_date_year_' . $prefix] ?? true) {
            $dateFormats[] = 'Y';
        }
        if ($targetConfig['blog_date_month_' . $prefix] ?? true) {
            $dateFormats[] = 'Y/m';
        }
        if ($targetConfig['blog_date_day_' . $prefix] ?? true) {
            // baserCMS の日付アーカイブはゼロ埋め（date('m') 準拠）のみ生成する
            $dateFormats[] = 'Y/m/d';
        }

        // 基底カラムのみをチャンク・ストリーミングで1パス集計する（アソシエーションをハイドレートしない）。
        // 記事詳細ジョブはこのパス内で直接 $jobs へ追加する。
        $agg = $this->aggregatePostsStreaming($blogContentId, [
            'dateFormats' => $dateFormats,
            'author' => $needAuthor,
            'category' => $needCategory,
            'single' => $needSingle,
        ], $jobs, $exportPath, $baseUrl, $pageUrl, $pagePath);

        $postCount = $agg['total'];

        // 記事一覧
        if ($needIndex) {
            $indexUrl = $baseUrl . '/' . $pageUrl . 'index';
            $indexPath = $exportPath . $pagePath . 'index';
            $this->addJob($jobs, $indexUrl, $indexPath . '.html');
            $this->addJob($jobs, $indexUrl . '.rss', $indexPath . '.rss');
            // #3 blog_index_one: 1ページ目のみのときは page-N.html を生成しない
            if (!$indexOnePage) {
                $this->addPagingJobs($jobs, $indexUrl, $indexPath, $postCount, $listCount);
            }
        }

        // カテゴリ別（子孫カテゴリの投稿も含めてロールアップ。フロント表示と件数・ページ数を一致させる）
        if ($needCategory) {
            $categoryCounts = $this->rollupCategoryCounts(
                $blogContentId,
                $agg['categoryDirect'],
                $this->exportsEmptyArchive('category')
            );
            foreach ($categoryCounts as $categoryName => $count) {
                $targetUrl = $baseUrl . '/' . $pageUrl . 'archives/category/' . $categoryName;
                $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'archives/category/' . $categoryName);
                $this->addJob($jobs, $targetUrl, $targetPath . '.html');
                $this->addPagingJobs($jobs, $targetUrl, $targetPath, $count, $listCount);
            }
        }

        // タグ別（多対多のため junction 経由の GROUP BY で件数のみ取得）
        if ($needTag) {
            $tagCounts = $this->aggregateTagCounts($blogContentId);
            if ($this->exportsEmptyArchive('tag')) {
                $tagCounts += $this->emptyTagCounts($tagCounts);
            }
            foreach ($tagCounts as $tagName => $count) {
                $targetUrl = $baseUrl . '/' . $pageUrl . 'archives/tag/' . $tagName;
                $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'archives/tag/' . $tagName);
                $this->addJob($jobs, $targetUrl, $targetPath . '.html');
                $this->addPagingJobs($jobs, $targetUrl, $targetPath, $count, $listCount);
            }
        }

        // 日付別（Y / Y/m / Y/m/d）
        foreach ($agg['dateCounts'] as $dateKey => $count) {
            $targetUrl = $baseUrl . '/' . $pageUrl . 'archives/date/' . $dateKey;
            $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'archives/date/' . $dateKey);
            $this->addJob($jobs, $targetUrl, $targetPath . '.html');
            $this->addPagingJobs($jobs, $targetUrl, $targetPath, $count, $listCount);
        }

        // 著者別（URL は user の id を使う。/archives/author/{id}）
        if ($needAuthor) {
            $authorCounts = $agg['authorCounts'];
            if ($this->exportsEmptyArchive('author')) {
                $authorCounts += $this->emptyAuthorCounts($authorCounts);
            }
            foreach ($authorCounts as $authorId => $count) {
                $targetUrl = $baseUrl . '/' . $pageUrl . 'archives/author/' . $authorId;
                $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'archives/author/' . $authorId);
                $this->addJob($jobs, $targetUrl, $targetPath . '.html');
                $this->addPagingJobs($jobs, $targetUrl, $targetPath, $count, $listCount);
            }
        }

        return array_values($jobs);
    }

    /**
     * ブログ投稿を基底カラムのみでチャンク・ストリーミング集計する
     *
     * `contain` を使わず `blog_posts` のスカラーカラムだけを `limit/page` で逐次取得し、
     * 総件数・日付別件数・著者別件数・カテゴリ直下件数を集計しつつ、記事詳細ジョブを $jobs に直接追加する。
     * ハイドレート済み全件をメモリに載せないため、大量投稿でもピークメモリが増えない。
     *
     * @param int $blogContentId
     * @param array $flags dateFormats(array)/author(bool)/category(bool)/single(bool)
     * @param array $jobs 記事詳細ジョブの追加先（参照渡し）
     * @param string $exportPath
     * @param string $baseUrl
     * @param string $pageUrl
     * @param string $pagePath
     * @return array{total:int, dateCounts:array<string,int>, authorCounts:array<int,int>, categoryDirect:array<int,int>}
     */
    private function aggregatePostsStreaming(int $blogContentId, array $flags, array &$jobs, string $exportPath, string $baseUrl, string $pageUrl, string $pagePath): array
    {
        $BlogPosts = TableRegistry::getTableLocator()->get('BcBlog.BlogPosts');
        $chunkSize = max(1, (int) (Configure::read('CuStatic.chunkSize') ?? 1000));

        $dateFormats = $flags['dateFormats'] ?? [];
        $needAuthor = !empty($flags['author']);
        $needCategory = !empty($flags['category']);
        $needSingle = !empty($flags['single']);

        $total = 0;
        $dateCounts = [];
        $authorCounts = [];
        $categoryDirect = [];

        $page = 1;
        do {
            $rows = $BlogPosts->find()
                ->select([
                    'BlogPosts.id',
                    'BlogPosts.no',
                    'BlogPosts.name',
                    'BlogPosts.posted',
                    'BlogPosts.user_id',
                    'BlogPosts.blog_category_id',
                ])
                ->where($this->getBlogBaseConditions($blogContentId))
                ->orderBy(['BlogPosts.id' => 'ASC'])
                ->limit($chunkSize)
                ->page($page)
                ->disableHydration()
                ->all();

            $rowCount = 0;
            foreach ($rows as $row) {
                $rowCount++;
                $total++;

                if ($dateFormats && !empty($row['posted'])) {
                    $posted = $row['posted'];
                    foreach ($dateFormats as $fmt) {
                        // disableHydration でも型変換で DateTime になる場合があるため両対応
                        $key = $posted instanceof \DateTimeInterface
                            ? $posted->format($fmt)
                            : date($fmt, strtotime((string) $posted));
                        $dateCounts[$key] = ($dateCounts[$key] ?? 0) + 1;
                    }
                }

                if ($needAuthor && !empty($row['user_id'])) {
                    $authorId = (int) $row['user_id'];
                    $authorCounts[$authorId] = ($authorCounts[$authorId] ?? 0) + 1;
                }

                if ($needCategory && !empty($row['blog_category_id'])) {
                    $categoryId = (int) $row['blog_category_id'];
                    $categoryDirect[$categoryId] = ($categoryDirect[$categoryId] ?? 0) + 1;
                }

                if ($needSingle) {
                    // baserCMS5 の記事詳細URLはスラッグ（name カラム）優先、無ければ no（なければ id）。
                    // 参考: BcBlog\Service\BlogPostsService::getUrl()。id/no で書き出すと slug へ 302 され空ファイルになる。
                    $postSlug = !empty($row['name']) ? (string) $row['name'] : (string) ($row['no'] ?: $row['id']);
                    $targetUrl = $baseUrl . '/' . $pageUrl . 'archives/' . $postSlug;
                    $targetPath = $exportPath . $pagePath . str_replace('/', DIRECTORY_SEPARATOR, 'archives/' . $postSlug);
                    $this->addJob($jobs, $targetUrl, $targetPath . '.html');
                }
            }

            $page++;
        } while ($rowCount === $chunkSize);

        // 削除済みのユーザーの著者別アーカイブは動的サイトでも 404 になるため、実在するユーザーだけにする
        if ($authorCounts) {
            $existingUserIds = TableRegistry::getTableLocator()->get('BaserCore.Users')->find()
                ->select(['Users.id'])
                ->where(['Users.id IN' => array_keys($authorCounts)])
                ->disableHydration()
                ->all()
                ->extract('id')
                ->toList();
            $authorCounts = array_intersect_key($authorCounts, array_flip(array_map('intval', $existingUserIds)));
        }

        return [
            'total' => $total,
            'dateCounts' => $dateCounts,
            'authorCounts' => $authorCounts,
            'categoryDirect' => $categoryDirect,
        ];
    }

    /**
     * カテゴリ直下件数を子孫カテゴリ分も加算してロールアップする
     *
     * baserCMS のカテゴリアーカイブは子孫カテゴリの投稿も含んで表示される
     * （BcBlog\Service\BlogPostsService::createCategoryCondition() が子孫を IN 条件に加える）。
     * よって lft/rght による入れ子判定で子孫件数を親へ加算し、フロントの件数・ページ数と一致させる。
     * ロジックは BcBlog\Model\Table\BlogCategoriesTable::getCategoryPostCounts() に準拠。
     *
     * @param int $blogContentId
     * @param array<int,int> $directCounts カテゴリID => 直下件数
     * @param bool $includeEmpty 件数 0 のカテゴリも含める（設定 exportEmptyArchives に category）
     * @return array<string,int> カテゴリ名 => ロールアップ後件数（$includeEmpty が false なら件数 0 は除外）
     */
    private function rollupCategoryCounts(int $blogContentId, array $directCounts, bool $includeEmpty = false): array
    {
        $BlogCategories = TableRegistry::getTableLocator()->get('BcBlog.BlogCategories');
        $categories = $BlogCategories->find()
            ->select(['id', 'name', 'lft', 'rght'])
            ->where(['BlogCategories.blog_content_id' => $blogContentId])
            ->disableHydration()
            ->all()
            ->toList();
        if (!$categories) {
            return [];
        }

        $result = [];
        foreach ($categories as $category) {
            $categoryId = (int) $category['id'];
            $count = $directCounts[$categoryId] ?? 0;

            // 子カテゴリ（lft/rght が内側にあるもの）の件数を親へ加算
            foreach ($categories as $target) {
                if ((int) $target['id'] === $categoryId) {
                    continue;
                }
                if ($target['lft'] <= $category['lft'] || $target['rght'] >= $category['rght']) {
                    continue;
                }
                $count += $directCounts[(int) $target['id']] ?? 0;
            }

            if ($count > 0 || $includeEmpty) {
                $result[(string) $category['name']] = $count;
            }
        }

        return $result;
    }

    /**
     * 記事が 0 件のアーカイブ（一覧）も書き出すか（設定 exportEmptyArchives）
     *
     * @param string $type category / tag / author
     * @return bool
     */
    private function exportsEmptyArchive(string $type): bool
    {
        return in_array($type, (array) Configure::read('CuStatic.exportEmptyArchives'), true);
    }

    /**
     * 記事が 0 件のタグ（タグ名 => 0）。タグはブログをまたいで共通なので、全タグのうち件数の無いもの
     *
     * @param array<string,int> $tagCounts 記事のあるタグ（タグ名 => 件数）
     * @return array<string,int>
     */
    private function emptyTagCounts(array $tagCounts): array
    {
        // id も選ぶ。BlogTags の検索にほかのプラグインが contain を足すと、id が無い検索は止まる
        // （例: BlogTagGroup がタググループを一緒に取る）
        $names = TableRegistry::getTableLocator()->get('BcBlog.BlogTags')->find()
            ->select(['BlogTags.id', 'BlogTags.name'])
            ->disableHydration()
            ->all()
            ->extract('name')
            ->toList();
        $result = [];
        foreach ($names as $name) {
            if (!isset($tagCounts[(string) $name])) {
                $result[(string) $name] = 0;
            }
        }
        return $result;
    }

    /**
     * 記事が 0 件の著者（ユーザーID => 0）
     *
     * フロントの著者別一覧と同じく、利用できるユーザー（有効で、どれかのユーザーグループに属する）だけ。
     * UsersTable::findAvailable() はリクエストを前提にしており、コマンドからの書き出しでは使えないため、
     * フロント（プレフィックスなし）のときと同じ条件をここで書く。
     *
     * @param array<int,int> $authorCounts 記事のある著者（ユーザーID => 件数）
     * @return array<int,int>
     */
    private function emptyAuthorCounts(array $authorCounts): array
    {
        $ids = TableRegistry::getTableLocator()->get('BaserCore.Users')->find()
            ->select(['Users.id'])
            ->where(['Users.status' => true])
            ->innerJoinWith('UserGroups')
            ->distinct(['Users.id'])
            ->disableHydration()
            ->all()
            ->extract('id')
            ->toList();
        $result = [];
        foreach ($ids as $id) {
            if (!isset($authorCounts[(int) $id])) {
                $result[(int) $id] = 0;
            }
        }
        return $result;
    }

    /**
     * タグ別件数を junction 経由の GROUP BY で集計する（多対多）
     *
     * @param int $blogContentId
     * @return array<string,int> タグ名 => 件数
     */
    private function aggregateTagCounts(int $blogContentId): array
    {
        $BlogPosts = TableRegistry::getTableLocator()->get('BcBlog.BlogPosts');
        $query = $BlogPosts->find();
        $query
            ->select([
                'tag_name' => 'BlogTags.name',
                'cnt' => $query->func()->count('BlogPosts.id'),
            ])
            ->innerJoinWith('BlogTags')
            ->where($this->getBlogBaseConditions($blogContentId))
            ->groupBy(['BlogTags.name'])
            ->disableHydration();

        $result = [];
        foreach ($query->all() as $row) {
            $result[(string) $row['tag_name']] = (int) $row['cnt'];
        }

        return $result;
    }

    /**
     * ブログ投稿集計の共通WHERE条件（対象ブログ＋公開条件）を返す
     *
     * @param int $blogContentId
     * @return array
     */
    private function getBlogBaseConditions(int $blogContentId): array
    {
        $BlogPosts = TableRegistry::getTableLocator()->get('BcBlog.BlogPosts');
        return array_merge(
            ['BlogPosts.blog_content_id' => $blogContentId],
            $BlogPosts->getConditionAllowPublish()
        );
    }

    private function isQueuedItemTargetEnabled(object $item, array $targetConfig, string $modePrefix = 'diff_'): bool
    {
        // target_config の値は文字列（"1"/"0"）で保存されるため bool へ正規化する
        if ($item->type === 'ContentFolder') {
            return (bool) ($targetConfig[$modePrefix . 'folder_' . $item->site_id] ?? true);
        }
        if ($item->type === 'Page') {
            return (bool) ($targetConfig[$modePrefix . 'page_' . $item->site_id] ?? true);
        }
        if ($item->type === 'BlogContent') {
            return (bool) ($targetConfig[$modePrefix . 'blog_index_' . $item->site_id . '_' . $item->entity_id] ?? true);
        }
        if ($item->type === 'BlogPost') {
            return (bool) ($targetConfig[$modePrefix . 'blog_single_' . $item->site_id . '_' . $item->content_id] ?? true);
        }
        if ($item->type === 'CustomContent') {
            return (bool) ($targetConfig[$modePrefix . 'custom_index_' . $item->site_id . '_' . $item->entity_id] ?? true);
        }
        if ($item->type === 'CustomEntry') {
            return (bool) ($targetConfig[$modePrefix . 'custom_single_' . $item->site_id . '_' . $item->content_id] ?? true);
        }
        return true;
    }

    private function addPagingJobs(array &$jobs, string $baseUrl, string $basePath, int $itemCount, int $listCount): void
    {
        if ($itemCount <= $listCount || $listCount < 1) {
            return;
        }

        $pageMax = (int) ceil($itemCount / $listCount);
        $baseUrl = rtrim($baseUrl, '/');
        // ページ1は一覧本体（index.html 等）が該当するため2ページ目以降を生成する。
        // baserCMS5 のページャは ?page=N 形式（sort/direction/limit は既定値）のため取得URLもクエリで指定する。
        for ($page = 2; $page <= $pageMax; $page++) {
            $this->addJob(
                $jobs,
                $baseUrl . '?page=' . $page,
                $basePath . DIRECTORY_SEPARATOR . 'page-' . $page . '.html'
            );
        }
    }

    private function addJob(array &$jobs, string $url, string $path, bool $publish = true): void
    {
        $jobs[$path] = [
            'url' => $url,
            'path' => $path,
            'publish' => $publish,
        ];
    }

    /**
     * ディレクトリを再帰的にコピーする（rsync または PHP）
     *
     * PHP コピーは増分方式（コピー先が同一サイズかつ更新日時が新しい場合はスキップ）。
     * 全件モードは出力先を初期化してから呼ばれるため全ファイルがコピーされ、挙動は変わらない。
     * 差分モードのアップロードファイル同期（syncUploadFiles）では、この増分判定により
     * 変更のあったファイルのみがコピーされる。
     *
     * @param string $src
     * @param string $dst
     * @param string $rsyncCommand rsyncコマンド文字列（空の場合はPHPコピー）
     * @return int コピーしたファイル数（rsync 使用時は把握できないため -1）
     */
    private function copyDirectory(string $src, string $dst, string $rsyncCommand = ''): int
    {
        // 権限は 0777 を渡して umask・既定の ACL に任せる（ページの出力先 mkdir と同じ）。
        // 0755 にすると、既定の ACL がある出力先ではグループの書き込みが落ち、
        // 別ユーザー（管理画面の Web サーバとコマンドの実行ユーザー）の次回の書き出しで削除できない
        if (!is_dir($dst)) {
            mkdir($dst, 0777, true);
        }

        if ($rsyncCommand !== '') {
            $cmd = sprintf('%s %s %s 2>&1', escapeshellcmd($rsyncCommand), escapeshellarg($src), escapeshellarg($dst));
            exec($cmd, $output, $resultCode);
            if ($resultCode !== 0) {
                // 24 はコピー中にコピー元のファイルが消えただけ（アップロードの差し替えなど）なので、失敗に数えない
                if ($resultCode !== 24) {
                    $this->copyFailed = true;
                }
                $this->writeLog(sprintf('[copyDirectory] rsyncエラー（exit=%d）: %s', $resultCode, implode("\n", $output)));
            }
            return -1;
        }

        $copied = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relativePath = substr($item->getPathname(), strlen($src));
            $target = $dst . ltrim($relativePath, DIRECTORY_SEPARATOR);
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0777, true);
                }
            } else {
                // 増分判定: 同一サイズかつコピー先が新しい（または同時刻）ならスキップ。
                // copy() はコピー先の mtime を現在時刻にするため、コピー元が後から
                // 更新（再アップロード）されれば mtime 比較で再コピーされる。
                if (
                    is_file($target)
                    && filesize($target) === $item->getSize()
                    && filemtime($target) >= $item->getMTime()
                ) {
                    continue;
                }
                if (copy($item->getPathname(), $target)) {
                    $copied++;
                } else {
                    $this->copyFailed = true;
                    $this->writeLog('[copyDirectory] コピーできませんでした: ' . $target);
                }
            }
        }

        return $copied;
    }

    /**
     * アップロードファイル（webroot/files 配下）を出力先へ同期する
     *
     * 差分モード用。テーマ・プラグインの webroot（CSS/JS 等）はデプロイ時にしか
     * 変わらないため全件モードでのみコピーするが、アップロードファイル
     * （ブログのアイキャッチ・エディタからのファイル挿入等）は運用中に増えるため、
     * 差分出力でも同期しないと新規画像が静的サイトに反映されない。
     *
     * 削除は行わない（アップロード元から消えたファイルは出力先に残る。
     * 完全に一致させたい場合は全件出力を実行する）。
     *
     * @param string $exportPath 出力先フォルダパス
     * @return void
     */
    private function syncUploadFiles(string $exportPath): void
    {
        $baseDir = rtrim(Configure::read('App.www_root') ?? WWW_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $src = $baseDir . 'files' . DIRECTORY_SEPARATOR;
        if (!is_dir($src)) {
            return;
        }
        $rsyncCommand = Configure::read('CuStatic.rsyncCommand') ?? '';
        $this->writeLog('[syncUploadFiles] files を同期しています…');
        $copied = $this->copyDirectory($src, $exportPath . 'files' . DIRECTORY_SEPARATOR, $rsyncCommand);
        if ($copied < 0) {
            $this->writeLog('[syncUploadFiles] files を同期しました（rsync）');
        } elseif ($copied > 0) {
            $this->writeLog(sprintf('[syncUploadFiles] files を同期しました（コピー %d 件）', $copied));
        }
    }

    /**
     * フォルダに書き込めるかを確かめる（書けなければ例外）
     *
     * @param string $path 末尾の区切り文字つき
     * @return void
     */
    private function assertWritable(string $path): void
    {
        $probe = $path . '.cu_static_write_test';
        if (!is_dir($path) || @file_put_contents($probe, '') === false) {
            throw new RuntimeException('作業用のフォルダ（CuStatic.stagingPath）に書き込めないため、中断しました（出力先には触れていません）。持ち主・権限を確かめてください: ' . $path);
        }
        @unlink($probe);
    }

    /**
     * 全件出力を作る作業用のフォルダを返す（使わないときは空文字）
     *
     * 出力先と同じ・出力先の中・出力先を含むフォルダは、同期で中身を消し合うため使えない。
     *
     * @param string $exportPath 出力先（末尾の区切り文字つき）
     * @return string 末尾の区切り文字つき
     */
    public function getStagingPath(string $exportPath): string
    {
        $stagingPath = trim((string) (Configure::read('CuStatic.stagingPath') ?? ''));
        if ($stagingPath === '') {
            return '';
        }
        $stagingPath = rtrim($stagingPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $staging = $this->normalizePath($stagingPath);
        $export = $this->normalizePath($exportPath);
        if (str_starts_with($staging, $export) || str_starts_with($export, $staging)) {
            throw new RuntimeException('作業用のフォルダ（CuStatic.stagingPath）に、出力先と同じ・出力先の中・出力先を含むフォルダは指定できません: ' . $stagingPath);
        }
        return $stagingPath;
    }

    /**
     * パスを比べられる形にする（実在すれば実パス。末尾の区切り文字つき）
     *
     * @param string $path
     * @return string
     */
    private function normalizePath(string $path): string
    {
        $real = realpath($path);
        return rtrim($real !== false ? $real : $path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /**
     * 作業用のフォルダのパスを、出力先のパスに置き換える
     *
     * @param string $path
     * @param string $from 作業用のフォルダ（末尾の区切り文字つき）
     * @param string $to 出力先（末尾の区切り文字つき）
     * @return string
     */
    private function rebasePath(string $path, string $from, string $to): string
    {
        return str_starts_with($path, $from) ? $to . substr($path, strlen($from)) : $path;
    }

    /**
     * 作業用のフォルダに作った全件出力を、出力先へ同期する
     *
     * 出力先のフォルダ自体は作り直さない（持ち主・グループ・既定の ACL・SELinux のラベルを保つ）。
     * 中身が変わったファイルを写し（いったん別名で書いてから名前を変える）、作業用のフォルダに無いものを消す。
     * 取得できなかったページは、公開中のものを残す。終わったら作業用のフォルダを空にする。
     *
     * @param string $stagingPath 作業用のフォルダ（末尾の区切り文字つき）
     * @param string $exportPath 出力先（末尾の区切り文字つき）
     * @param array $failedPaths 取得できなかったページ（作業用のフォルダのパス）
     * @return void
     */
    public function publishStaging(string $stagingPath, string $exportPath, array $failedPaths = []): void
    {
        $this->writeLog(sprintf('[export][%s] 出力先へ同期しています…', $this->modeLabel));
        $started = microtime(true);

        // 取得できなかったページは、公開中のものを作業用のフォルダへ写して残す（同期で消さないため）
        $kept = 0;
        foreach ($failedPaths as $failedPath) {
            $failedPath = (string) $failedPath;
            $current = $this->rebasePath($failedPath, $stagingPath, $exportPath);
            if ($current === $failedPath || is_file($failedPath) || !is_file($current)) {
                continue;
            }
            if (!is_dir(dirname($failedPath))) {
                mkdir(dirname($failedPath), 0777, true);
            }
            if (!@copy($current, $failedPath)) {
                // 残せないまま同期すると、そのページを公開中から消してしまう
                throw new RuntimeException('取得できなかったページの公開中のものを、作業用のフォルダへ写せませんでした（出力先へ同期せずに中断しました）: ' . $failedPath);
            }
            touch($failedPath, (int) filemtime($current));
            $kept++;
        }
        if ($kept) {
            $this->writeLog(sprintf('[export][%s] 取得できなかったページ %d 件は、公開中のものを残します', $this->modeLabel, $kept));
        }

        if (!is_dir($exportPath)) {
            mkdir($exportPath, 0777, true);
        }
        $this->assertSafeExportPath($exportPath);

        // 写す（中身が変わったものだけ）
        $copied = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($stagingPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($stagingPath));
            $target = $exportPath . $relative;
            if ($item->isDir() && !$item->isLink()) {
                if (is_file($target) || is_link($target)) {
                    unlink($target);
                }
                if (!is_dir($target)) {
                    mkdir($target, 0777, true);
                }
                continue;
            }
            if (is_dir($target) && !is_link($target)) {
                $this->deleteDirectory($target);
            }
            // 中身が同じなら写さない（作業用のフォルダは毎回作り直すため、更新日時では比べられない。
            // 変わらないファイルの更新日時を保つと、rsync・git・CDN へのデプロイで余計に送らずに済む）
            if (
                is_file($target)
                && filesize($target) === $item->getSize()
                && hash_file('md5', $target) === hash_file('md5', $item->getPathname())
            ) {
                continue;
            }
            // 書きかけのファイルを公開しないよう、同じフォルダに別名で書いてから名前を変える
            $temp = dirname($target) . DIRECTORY_SEPARATOR . '.cu_static_sync_' . basename($target);
            if (!@copy($item->getPathname(), $temp)) {
                throw new RuntimeException('出力先へ写せませんでした: ' . $target);
            }
            touch($temp, $item->getMTime());
            if (!rename($temp, $target)) {
                @unlink($temp);
                throw new RuntimeException('出力先へ写せませんでした: ' . $target);
            }
            $copied++;
        }

        // 作業用のフォルダに無いものを消す
        $deleted = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($exportPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($exportPath));
            $source = $stagingPath . $relative;
            if (file_exists($source) || is_link($source)) {
                continue;
            }
            ($item->isDir() && !$item->isLink()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
            $deleted++;
        }

        $this->deleteDirectory($stagingPath, true);
        $this->writeLog(sprintf('[export][%s] 出力先へ同期しました（写した %d 件 / 消した %d 件、%d 秒）', $this->modeLabel, $copied, $deleted, (int) round(microtime(true) - $started)));
    }

    /**
     * 出力先が破壊的削除しても安全なパスかを検証する
     *
     * 全件モードは出力先を `deleteDirectory()` で丸ごと消すため、設定ミスで
     * アプリ本体（ROOT）・webroot・config・plugins・vendor 等やその祖先、
     * ファイルシステム直下の浅いパスを指していると重大事故になる。該当時は例外を投げて中断する。
     *
     * @param string $exportPath 出力先フォルダパス
     * @return void
     * @throws \RuntimeException 危険なパスの場合
     */
    private function assertSafeExportPath(string $exportPath): void
    {
        $reason = \CuStatic\Utility\CuStaticUtil::unsafeReason($exportPath);
        if ($reason !== null) {
            throw new RuntimeException('出力先が安全でないため削除を中断しました: ' . $reason . ' (' . $exportPath . ')');
        }
    }

    /**
     * ディレクトリを再帰的に削除する
     *
     * @param string $path
     * @param bool $keepRoot true のときは中身だけを消し、$path 自体は残す
     * @return void
     */
    private function deleteDirectory(string $path, bool $keepRoot = false): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        if (!$keepRoot) {
            rmdir($path);
        }
    }

}
