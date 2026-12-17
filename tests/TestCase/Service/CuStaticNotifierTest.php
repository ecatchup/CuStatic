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
use CuStatic\Service\CuStaticCommandRunner;
use CuStatic\Service\CuStaticNotifier;

/**
 * 書き出しがうまくいかなかったとき・復旧したときの通知
 */
class CuStaticNotifierTest extends BcTestCase
{

    /**
     * @var string
     */
    protected string $stateFile;

    /**
     * @var array
     */
    protected array $configBackup = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->stateFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'custatic_notify_' . getmypid() . '.json';
        @unlink($this->stateFile);
        foreach (['notifyCommands', 'notifyEmails', 'notifyInterval'] as $key) {
            $this->configBackup[$key] = Configure::read('CuStatic.' . $key);
        }
        Configure::write('CuStatic.notifyCommands', ['echo notify']);
        Configure::write('CuStatic.notifyEmails', []);
        Configure::write('CuStatic.notifyInterval', 3600);
    }

    public function tearDown(): void
    {
        foreach ($this->configBackup as $key => $value) {
            Configure::write('CuStatic.' . $key, $value);
        }
        @unlink($this->stateFile);
        parent::tearDown();
    }

    /**
     * 知らせる先が無ければ何もしない
     */
    public function testDisabled(): void
    {
        Configure::write('CuStatic.notifyCommands', []);
        [$notifier, $runner] = $this->makeNotifier();
        $this->assertFalse($notifier->notifyProblem('error', '届きません'));
        $this->assertSame([], $runner->calls);
        $this->assertFileDoesNotExist($this->stateFile);
    }

    /**
     * 通知コマンドに、結果・説明・失敗の件数を環境変数で渡し、変更の有無に関係なく実行する
     */
    public function testNotifyProblemRunsCommands(): void
    {
        [$notifier, $runner] = $this->makeNotifier();
        $this->assertTrue($notifier->notifyProblem('failed', '取得できなかったページが 2 件あります。', [
            'mode' => 'diff',
            'exportPath' => '/no/such/dir/',
            'failedPaths' => ['/a.html', '/b.html'],
        ]));
        $this->assertCount(1, $runner->calls);
        [$context, $commands] = $runner->calls[0];
        $this->assertSame('diff', $context['mode']);
        $this->assertFalse($commands[0]['skipIfNoChange']);
        $this->assertSame('failed', $commands[0]['env']['CU_STATIC_RESULT']);
        $this->assertSame('取得できなかったページが 2 件あります。', $commands[0]['env']['CU_STATIC_MESSAGE']);
        $this->assertSame('2', $commands[0]['env']['CU_STATIC_FAILED_COUNT']);
        // 出力先が無いときは tmp で実行する
        $this->assertSame(rtrim(TMP, DIRECTORY_SEPARATOR), $commands[0]['cwd']);
    }

    /**
     * 同じ結果が続く間は、間隔の内は知らせない。結果が変わったら、間隔の内でも知らせる
     */
    public function testNotifyProblemThrottles(): void
    {
        [$notifier, $runner] = $this->makeNotifier();
        $this->assertTrue($notifier->notifyProblem('error', '届きません'));
        $this->assertFalse($notifier->notifyProblem('error', '届きません'));
        $this->assertTrue($notifier->notifyProblem('failed', '取得できません'));
        $this->assertCount(2, $runner->calls);
    }

    /**
     * 間隔を過ぎたら、同じ結果でもまた知らせる
     */
    public function testNotifyProblemAfterInterval(): void
    {
        file_put_contents($this->stateFile, json_encode(['result' => 'error', 'notified' => time() - 3601, 'since' => time() - 7200]));
        [$notifier, $runner] = $this->makeNotifier();
        $this->assertTrue($notifier->notifyProblem('error', '届きません'));
        $this->assertCount(1, $runner->calls);
        // 問題が始まった日時は引き継ぐ
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        $this->assertEqualsWithDelta(time() - 7200, $state['since'], 2);
    }

    /**
     * 知らせたあとにうまくいったら、復旧を1回だけ知らせる
     */
    public function testNotifySuccessSendsRecoveredOnce(): void
    {
        [$notifier, $runner] = $this->makeNotifier();
        // 何も知らせていなければ、復旧も知らせない
        $this->assertFalse($notifier->notifySuccess());
        $notifier->notifyProblem('error', '届きません');
        $this->assertTrue($notifier->notifySuccess(['mode' => 'all']));
        $this->assertFalse($notifier->notifySuccess(['mode' => 'all']));
        $this->assertCount(2, $runner->calls);
        $this->assertSame('recovered', $runner->calls[1][1][0]['env']['CU_STATIC_RESULT']);
        // 復旧のあとは、同じ問題でもすぐに知らせる
        $this->assertTrue($notifier->notifyProblem('error', '届きません'));
    }

    /**
     * メールは設定したアドレスに送る（カンマ区切りも受け付ける）
     */
    public function testSendMailToConfiguredEmails(): void
    {
        Configure::write('CuStatic.notifyCommands', []);
        Configure::write('CuStatic.notifyEmails', 'a@example.com, b@example.com');
        $notifier = new class ($this->stateFile) extends CuStaticNotifier {
            public array $mails = [];

            protected function sendMail(string $result, string $message, array $context): void
            {
                $this->mails[] = [$this->emails(), $result];
            }
        };
        $this->assertTrue($notifier->notifyProblem('stale', '止まっていました'));
        $this->assertSame([[['a@example.com', 'b@example.com'], 'stale']], $notifier->mails);
    }

    /**
     * メールの本文には、取得できなかったページを上限まで載せる
     */
    public function testBuildBody(): void
    {
        $notifier = new CuStaticNotifier($this->stateFile);
        $paths = array_map(fn($i) => '/export/page' . $i . '.html', range(1, 22));
        $body = $notifier->buildBody('failed', '取得できなかったページが 22 件あります。', [
            'mode' => 'diff',
            'baseUrl' => 'http://localhost',
            'failedPaths' => $paths,
        ]);
        $this->assertStringContainsString('取得できなかったページがあります', $body);
        $this->assertStringContainsString('書き出し: 差分', $body);
        $this->assertStringContainsString('書き出し元: http://localhost', $body);
        $this->assertStringContainsString('- /export/page20.html', $body);
        $this->assertStringNotContainsString('- /export/page21.html', $body);
        $this->assertStringContainsString('- ほか 2 件', $body);
    }

    /**
     * コマンドを実行せずに記録する通知クラスを作る
     *
     * @return array{0: CuStaticNotifier, 1: CuStaticCommandRunner}
     */
    private function makeNotifier(): array
    {
        $runner = new class extends CuStaticCommandRunner {
            public array $calls = [];

            public function runAll(array $context, ?\CuStatic\Service\CuStaticProgressReporter $progress = null, ?array $commands = null): array
            {
                $this->calls[] = [$context, $commands];
                return [];
            }
        };
        $notifier = new CuStaticNotifier($this->stateFile);
        $notifier->setCommandRunner($runner);
        return [$notifier, $runner];
    }

}
