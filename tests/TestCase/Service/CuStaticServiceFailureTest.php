<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Test\TestCase\Service;

use BaserCore\TestSuite\BcTestCase;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use CuStatic\Model\Table\CuStaticConfigsTable;
use CuStatic\Service\CuStaticService;
use RuntimeException;

/**
 * 取得に失敗したページの扱い（記録・中断・並列出力での集約・書き出し前の疎通確認）
 */
class CuStaticServiceFailureTest extends BcTestCase
{

    /**
     * 応答の無い書き出し元（接続がすぐに拒否されるポート）
     */
    private const UNREACHABLE = 'http://127.0.0.1:9';

    /**
     * @var string
     */
    protected string $tmp;

    /**
     * @var array
     */
    protected array $configBackup = [];

    public function setUp(): void
    {
        parent::setUp();
        if (!defined('LOG_CU_STATIC')) {
            define('LOG_CU_STATIC', 'cu_static');
        }
        $this->tmp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'custatic_failure_' . getmypid() . DIRECTORY_SEPARATOR;
        foreach (['httpMaxAttempts', 'abortAfterConsecutiveFailures', 'preflightCheck', 'retryFailedPages', 'retryWait', 'resumeInterruptedFull', 'resumeFullMaxRuns', 'statusRetryAttempts', 'statusRetryWait'] as $key) {
            $this->configBackup[$key] = Configure::read('CuStatic.' . $key);
        }
        Configure::write('CuStatic.httpMaxAttempts', 1);
    }

    public function tearDown(): void
    {
        foreach ($this->configBackup as $key => $value) {
            Configure::write('CuStatic.' . $key, $value);
        }
        if (is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
        parent::tearDown();
    }

    /**
     * 取得に失敗したページは記録され、ファイルは作られない
     */
    public function testExportHtmlRecordsFailure(): void
    {
        $service = new CuStaticService();
        $path = $this->tmp . 'about.html';
        $service->exportHtml(self::UNREACHABLE . '/about', $path);
        $this->assertSame([$path], $service->getFailedPaths());
        $this->assertFileDoesNotExist($path);
    }

    /**
     * 非公開ページ（空ファイル）は失敗として記録しない
     */
    public function testExportHtmlUnpublishedIsNotFailure(): void
    {
        $service = new CuStaticService();
        $path = $this->tmp . 'secret.html';
        $service->exportHtml(self::UNREACHABLE . '/secret', $path, false);
        $this->assertSame([], $service->getFailedPaths());
        $this->assertFileExists($path);
    }

    /**
     * 失敗が設定の件数続いたら、残りは取得せずに失敗として記録する
     */
    public function testRunJobsAbortsAfterConsecutiveFailures(): void
    {
        Configure::write('CuStatic.abortAfterConsecutiveFailures', 2);
        $service = new CuStaticService();
        $jobs = $this->makeJobs(5);
        $done = [];
        $failed = [];
        $this->execPrivateMethod($service, 'runJobs', [
            $jobs,
            function (int $index) use (&$done) {
                $done[] = $index;
            },
            function (string $path) use (&$failed) {
                $failed[] = $path;
            },
        ]);
        // 取得したのは 2 件だけ（完了の通知も 2 件）
        $this->assertSame([0, 1], $done);
        // 5 件すべてが失敗として記録される
        $paths = array_column($jobs, 'path');
        $this->assertSame($paths, $service->getFailedPaths());
        $this->assertSame($paths, $failed);
    }

    /**
     * 0 を設定すると中断しない
     */
    public function testRunJobsDoesNotAbortWhenDisabled(): void
    {
        Configure::write('CuStatic.abortAfterConsecutiveFailures', 0);
        $service = new CuStaticService();
        $done = [];
        $this->execPrivateMethod($service, 'runJobs', [
            $this->makeJobs(3),
            function (int $index) use (&$done) {
                $done[] = $index;
            },
        ]);
        $this->assertSame([0, 1, 2], $done);
        $this->assertCount(3, $service->getFailedPaths());
    }

    /**
     * 並列出力では、子プロセスで失敗したページと、異常終了した子プロセスの未処理分を親に集める
     */
    public function testExportParallelCollectsFailures(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl が使えない環境です。');
        }
        Configure::write('CuStatic.abortAfterConsecutiveFailures', 0);
        // ok_* は成功、ng_* は失敗、crash_* では子プロセスが異常終了する
        $service = new class extends CuStaticService {
            public function exportHtml(string $url, string $path, bool $publish = true): void
            {
                $name = basename($path);
                if (str_starts_with($name, 'crash_')) {
                    // 異常終了（メモリ不足・強制終了など）の代わり。後始末をさせずにすぐ終わる
                    posix_kill(getmypid(), SIGKILL);
                }
                if (str_starts_with($name, 'ng_')) {
                    $this->failedPaths[] = $path;
                    return;
                }
                // 2 つのワーカーが同時に作ることがあるので、作れなかったときは既にあればよい
                if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
                    throw new \RuntimeException('出力先を作れません: ' . dirname($path));
                }
                file_put_contents($path, 'ok');
            }
        };
        $names = [
            // ワーカー 0
            'ok_1.html', 'ng_1.html', 'ok_2.html',
            // ワーカー 1（2 件目で異常終了するので、2・3 件目は処理されない）
            'ok_3.html', 'crash_1.html', 'ok_4.html',
        ];
        $jobs = [];
        foreach ($names as $name) {
            $jobs[] = ['url' => self::UNREACHABLE . '/' . $name, 'path' => $this->tmp . $name, 'publish' => true];
        }
        $service->exportParallel($jobs, 2);

        $failed = $service->getFailedPaths();
        sort($failed);
        $expected = [$this->tmp . 'crash_1.html', $this->tmp . 'ng_1.html', $this->tmp . 'ok_4.html'];
        sort($expected);
        $this->assertSame($expected, $failed);
        $this->assertFileExists($this->tmp . 'ok_3.html');
    }

    /**
     * 失敗したページを含む差分キューだけを返す
     */
    public function testFindQueueIdsWithFailedPaths(): void
    {
        $service = new CuStaticService();
        $itemPaths = [
            10 => ['/export/about.html'],
            11 => ['/export/news/index.html', '/export/news/page/2.html'],
            12 => ['/export/service.html'],
        ];
        $ids = $this->execPrivateMethod($service, 'findQueueIdsWithFailedPaths', [$itemPaths, ['/export/news/page/2.html', '/export/other.html']]);
        $this->assertSame([11], $ids);
    }

    /**
     * 書き出し元に届かなければ、例外で中断する
     */
    public function testAssertSourceReachableThrows(): void
    {
        Configure::write('CuStatic.preflightCheck', true);
        $service = new CuStaticService();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('書き出し元のサイトに接続できないため中断しました');
        $this->execPrivateMethod($service, 'assertSourceReachable', [self::UNREACHABLE]);
    }

    /**
     * preflightCheck を false にすると確かめない
     */
    public function testAssertSourceReachableCanBeDisabled(): void
    {
        Configure::write('CuStatic.preflightCheck', false);
        $service = new CuStaticService();
        $this->execPrivateMethod($service, 'assertSourceReachable', [self::UNREACHABLE]);
        $this->assertTrue(true);
    }

    /**
     * 失敗したページだけを、待ってから取得し直す。取得できたページは失敗から外れる
     */
    public function testRetryFailedJobs(): void
    {
        Configure::write('CuStatic.retryFailedPages', 1);
        Configure::write('CuStatic.retryWait', 30);
        $service = $this->makeRetryService(true);
        $jobs = $this->makeNamedJobs(['ok.html', 'flaky.html', 'ng.html']);
        $this->execPrivateMethod($service, 'runJobs', [$jobs]);
        $this->assertCount(2, $service->getFailedPaths());

        $this->execPrivateMethod($service, 'retryFailedJobs', [$jobs, self::UNREACHABLE]);

        // 取得し直したのは失敗した 2 件だけ。flaky は 2 回目で取得できる
        $this->assertSame(['ok.html' => 1, 'flaky.html' => 2, 'ng.html' => 2], $service->calls);
        $this->assertSame([30], $service->sleeps);
        $this->assertSame([$this->tmp . 'ng.html'], $service->getFailedPaths());
        $this->assertFileExists($this->tmp . 'flaky.html');
    }

    /**
     * 書き出し元に届かないときは、取得し直さない
     */
    public function testRetryFailedJobsSkipsWhenUnreachable(): void
    {
        Configure::write('CuStatic.retryFailedPages', 1);
        $service = $this->makeRetryService(false);
        $jobs = $this->makeNamedJobs(['flaky.html']);
        $this->execPrivateMethod($service, 'runJobs', [$jobs]);

        $this->execPrivateMethod($service, 'retryFailedJobs', [$jobs, self::UNREACHABLE]);

        $this->assertSame(['flaky.html' => 1], $service->calls);
        $this->assertSame([$this->tmp . 'flaky.html'], $service->getFailedPaths());
    }

    /**
     * retryFailedPages を 0 にすると取得し直さない
     */
    public function testRetryFailedJobsCanBeDisabled(): void
    {
        Configure::write('CuStatic.retryFailedPages', 0);
        $service = $this->makeRetryService(true);
        $jobs = $this->makeNamedJobs(['flaky.html']);
        $this->execPrivateMethod($service, 'runJobs', [$jobs]);

        $this->execPrivateMethod($service, 'retryFailedJobs', [$jobs, self::UNREACHABLE]);

        $this->assertSame(['flaky.html' => 1], $service->calls);
        $this->assertSame([], $service->sleeps);
    }

    /**
     * 取得し直しのテスト用のサービス
     *
     * flaky_* は 1 回目だけ失敗、ng_* はいつも失敗、ほかは成功する。待ち時間と疎通確認は差し替える。
     *
     * @param bool $reachable 書き出し元に届くものとするか
     * @return CuStaticService
     */
    private function makeRetryService(bool $reachable): CuStaticService
    {
        return new class ($reachable) extends CuStaticService {
            public array $calls = [];
            public array $sleeps = [];

            public function __construct(private bool $reachable)
            {
                parent::__construct();
            }

            public function exportHtml(string $url, string $path, bool $publish = true): void
            {
                $name = basename($path);
                $this->calls[$name] = ($this->calls[$name] ?? 0) + 1;
                if (str_starts_with($name, 'ng') || (str_starts_with($name, 'flaky') && $this->calls[$name] === 1)) {
                    $this->failedPaths[] = $path;
                    return;
                }
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0777, true);
                }
                file_put_contents($path, 'ok');
            }

            protected function sleepSeconds(int $seconds): void
            {
                $this->sleeps[] = $seconds;
            }

            protected function checkSourceReachable(string $baseUrl): ?string
            {
                return $this->reachable ? null : '接続できません';
            }
        };
    }

    /**
     * 名前を指定してジョブを作る
     *
     * @param array<int, string> $names
     * @return array
     */
    private function makeNamedJobs(array $names): array
    {
        return array_map(fn(string $name) => ['url' => self::UNREACHABLE . '/' . $name, 'path' => $this->tmp . $name, 'publish' => true], $names);
    }

    /**
     * 応答の無い書き出し元のジョブを作る
     *
     * @param int $count
     * @return array
     */
    private function makeJobs(int $count): array
    {
        $jobs = [];
        for ($i = 1; $i <= $count; $i++) {
            $jobs[] = ['url' => self::UNREACHABLE . '/page' . $i, 'path' => $this->tmp . 'page' . $i . '.html', 'publish' => true];
        }
        return $jobs;
    }

    /**
     * 最後の全件出力が途中で止まった・エラーで中断したままなら、差分出力の代わりにやり直す
     */
    public function testDecideResumeFull(): void
    {
        Configure::write('CuStatic.resumeInterruptedFull', true);
        Configure::write('CuStatic.resumeFullMaxRuns', 3);
        $service = new CuStaticService();
        $this->assertSame('resume', $service->decideResumeFull((object) ['full_result' => 'running', 'full_attempts' => 0]));
        $this->assertSame('resume', $service->decideResumeFull((object) ['full_result' => 'error', 'full_attempts' => 2]));
        // 最後まで終わった・まだ記録が無い（列を足す前）ときはやり直さない
        $this->assertSame('none', $service->decideResumeFull((object) ['full_result' => 'success', 'full_attempts' => 0]));
        $this->assertSame('none', $service->decideResumeFull((object) ['full_result' => null]));
        $this->assertSame('none', $service->decideResumeFull((object) []));
    }

    /**
     * 上限に達した回だけ知らせ（gaveup）、そのあとはやり直さない（stopped）
     */
    public function testDecideResumeFullStopsAtMaxRuns(): void
    {
        Configure::write('CuStatic.resumeInterruptedFull', true);
        Configure::write('CuStatic.resumeFullMaxRuns', 3);
        $service = new CuStaticService();
        $this->assertSame('gaveup', $service->decideResumeFull((object) ['full_result' => 'running', 'full_attempts' => 3]));
        $this->assertSame('stopped', $service->decideResumeFull((object) ['full_result' => 'running', 'full_attempts' => 4]));
        // 0 は上限なし
        Configure::write('CuStatic.resumeFullMaxRuns', 0);
        $this->assertSame('resume', $service->decideResumeFull((object) ['full_result' => 'running', 'full_attempts' => 100]));
    }

    /**
     * resumeInterruptedFull を false にすると、やり直さない
     */
    public function testDecideResumeFullCanBeDisabled(): void
    {
        Configure::write('CuStatic.resumeInterruptedFull', false);
        $service = new CuStaticService();
        $this->assertSame('none', $service->decideResumeFull((object) ['full_result' => 'running', 'full_attempts' => 0]));
    }

    /**
     * 実行中の状態を戻せなければ、つなぎ直して試し、何回目かで戻せればそれで終える
     */
    public function testFinishStatusRetriesUntilWritten(): void
    {
        Configure::write('CuStatic.statusRetryAttempts', 3);
        Configure::write('CuStatic.statusRetryWait', 0);
        $table = $this->useFailingConfigsTable(2);
        (new CuStaticService())->finishStatus(1, 'success');
        $this->assertSame(3, $table->statusCalls);
        $this->assertSame([['success', 0], ['success', 0], ['success', 0]], $table->resultCalls);
    }

    /**
     * 上限まで試しても戻せなければ、例外を投げる（差分出力は全件出力の結果を書かない）
     */
    public function testFinishStatusGivesUpAfterMaxAttempts(): void
    {
        Configure::write('CuStatic.statusRetryAttempts', 2);
        Configure::write('CuStatic.statusRetryWait', 0);
        $table = $this->useFailingConfigsTable(99);
        try {
            (new CuStaticService())->finishStatus(1);
            $this->fail('例外が投げられませんでした');
        } catch (RuntimeException $e) {
            $this->assertSame('DB に書けません', $e->getMessage());
        }
        $this->assertSame(2, $table->statusCalls);
        $this->assertSame([], $table->resultCalls);
    }

    /**
     * 最初の $failures 回だけ updateStatus が失敗する CuStaticConfigs を使わせる
     *
     * @param int $failures 失敗させる回数
     * @return CuStaticConfigsTable
     */
    private function useFailingConfigsTable(int $failures): CuStaticConfigsTable
    {
        $table = new class (['alias' => 'CuStaticConfigs', 'table' => 'cu_static_configs', 'connection' => ConnectionManager::get('test')]) extends CuStaticConfigsTable {
            public int $failures = 0;
            public int $statusCalls = 0;
            public array $resultCalls = [];

            public function updateStatus(int $id, bool $status): bool
            {
                $this->statusCalls++;
                if ($this->statusCalls <= $this->failures) {
                    throw new RuntimeException('DB に書けません');
                }
                return true;
            }

            public function updateFullResult(int $id, string $result, ?int $attempts = null): bool
            {
                $this->resultCalls[] = [$result, $attempts];
                return true;
            }
        };
        $table->failures = $failures;
        TableRegistry::getTableLocator()->set('CuStatic.CuStaticConfigs', $table);
        return $table;
    }

}
