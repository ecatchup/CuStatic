<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Service;

use BaserCore\Mailer\BcMailer;
use BaserCore\Utility\BcSiteConfig;
use Cake\Core\Configure;
use Cake\Log\Log;

/**
 * CuStaticNotifier
 *
 * 書き出しがうまくいかなかったとき・復旧したときに知らせる。
 *
 * 知らせ方は2つ（どちらも設定したときだけ動く）:
 *  - 設定 `CuStatic.notifyCommands` のコマンドを実行する（Slack の Webhook への送信や、死活監視への通知など）。
 *    書き出し後コマンドと同じ形で書き、環境変数 CU_STATIC_RESULT / CU_STATIC_MESSAGE / CU_STATIC_FAILED_COUNT を渡す
 *  - 設定 `CuStatic.notifyEmails` のアドレスにメールを送る（サイト基本設定のメールの設定を使う）
 *
 * 知らせる結果（CU_STATIC_RESULT）:
 *  - failed: 取得できなかったページが残った
 *  - error: 書き出しが途中で止まった（書き出し元に届かない、処理の失敗など）
 *  - stale: 前回の書き出しが途中で止まったまま残っていた
 *  - recovered: 上のどれかを知らせたあと、書き出しがうまくいった
 *
 * 毎分の差分出力で同じ知らせを送り続けないよう、同じ結果が続く間は `CuStatic.notifyInterval` 秒に1回だけ知らせる。
 * 知らせた状態は tmp/cu_static_notify.json に覚えておく（DB が止まっていても使えるようにファイルにしている）。
 * 知らせる処理に失敗しても、書き出しには影響させない。
 */
class CuStaticNotifier
{

    /**
     * メールに載せる、取得できなかったページの上限
     */
    private const MAIL_PATH_LIMIT = 20;

    /**
     * 結果ごとの見出し
     */
    private const TITLES = [
        'failed' => '取得できなかったページがあります',
        'error' => '書き出しが途中で止まりました',
        'stale' => '前回の書き出しが途中で止まっていました',
        'recovered' => '書き出しが復旧しました',
    ];

    /**
     * 状態を覚えておくファイル
     *
     * @var string
     */
    protected string $stateFile;

    /**
     * コマンドの実行クラス（テストで差し替え可能）
     *
     * @var CuStaticCommandRunner|null
     */
    protected ?CuStaticCommandRunner $commandRunner = null;

    /**
     * Constructor
     *
     * @param string|null $stateFile 状態を覚えておくファイル（省略時は tmp/cu_static_notify.json）
     */
    public function __construct(?string $stateFile = null)
    {
        $this->stateFile = $stateFile ?? TMP . 'cu_static_notify.json';
    }

    /**
     * コマンドの実行クラスを設定する
     *
     * @param CuStaticCommandRunner $runner
     * @return void
     */
    public function setCommandRunner(CuStaticCommandRunner $runner): void
    {
        $this->commandRunner = $runner;
    }

    /**
     * 知らせる先が設定されているか
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return (bool) CuStaticCommandRunner::getCommands($this->rawCommands()) || (bool) $this->emails();
    }

    /**
     * うまくいかなかったことを知らせる
     *
     * @param string $result failed / error / stale
     * @param string $message 状況の説明
     * @param array $context mode / exportPath / baseUrl / publicUrl / failedPaths
     * @return bool 知らせたかどうか（間隔の内で見送った場合は false）
     */
    public function notifyProblem(string $result, string $message, array $context = []): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        $state = $this->readState();
        $now = time();
        $interval = max(0, (int) (Configure::read('CuStatic.notifyInterval') ?? 3600));
        $same = ($state['result'] ?? 'ok') === $result;
        if ($same && $now - (int) ($state['notified'] ?? 0) < $interval) {
            $this->log(sprintf('[notify] 前回の通知から %d 分たっていないため、通知を見送ります（%s）', intdiv($now - (int) $state['notified'], 60), $result));
            // 失敗が続いている間も、最後に起きた日時は覚えておく
            $this->writeState(['result' => $result, 'notified' => (int) $state['notified'], 'since' => (int) ($state['since'] ?? $now)]);
            return false;
        }
        $this->send($result, $message, $context);
        $this->writeState(['result' => $result, 'notified' => $now, 'since' => $same ? (int) ($state['since'] ?? $now) : $now]);
        return true;
    }

    /**
     * 書き出しがうまくいったことを伝える（前にうまくいかなかったことを知らせていれば、復旧を知らせる）
     *
     * @param array $context mode / exportPath / baseUrl / publicUrl
     * @return bool 復旧を知らせたかどうか
     */
    public function notifySuccess(array $context = []): bool
    {
        $state = $this->readState();
        if (($state['result'] ?? 'ok') === 'ok') {
            return false;
        }
        $since = (int) ($state['since'] ?? 0);
        $message = $since
            ? sprintf('%s から続いていた問題（%s）が解消し、書き出しがうまくいきました。', date('Y-m-d H:i', $since), $state['result'])
            : '書き出しがうまくいきました。';
        if ($this->isEnabled()) {
            $this->send('recovered', $message, $context);
        }
        $this->writeState(['result' => 'ok', 'notified' => time(), 'since' => 0]);
        return true;
    }

    /**
     * コマンドとメールで知らせる
     *
     * @param string $result
     * @param string $message
     * @param array $context
     * @return void
     */
    protected function send(string $result, string $message, array $context): void
    {
        $this->log(sprintf('[notify] 通知します（%s）: %s', $result, $message));
        $this->runCommands($result, $message, $context);
        $this->sendMail($result, $message, $context);
    }

    /**
     * 通知コマンドを実行する
     *
     * @param string $result
     * @param string $message
     * @param array $context
     * @return void
     */
    protected function runCommands(string $result, string $message, array $context): void
    {
        $commands = CuStaticCommandRunner::getCommands($this->rawCommands());
        if (!$commands) {
            return;
        }
        $exportPath = (string) ($context['exportPath'] ?? '');
        // 書き出しが止まったときは出力先が無いこともあるので、その場合は tmp で実行する
        $defaultCwd = $exportPath !== '' && is_dir($exportPath) ? $exportPath : rtrim(TMP, DIRECTORY_SEPARATOR);
        $env = [
            'CU_STATIC_RESULT' => $result,
            'CU_STATIC_MESSAGE' => $message,
            'CU_STATIC_FAILED_COUNT' => (string) count((array) ($context['failedPaths'] ?? [])),
        ];
        foreach ($commands as &$command) {
            // 通知は変更の有無に関係なく実行する
            $command['skipIfNoChange'] = false;
            $command['env'] = array_merge($command['env'], $env);
            if ($command['cwd'] === '') {
                $command['cwd'] = $defaultCwd;
            }
        }
        unset($command);
        try {
            $this->commandRunner ??= new CuStaticCommandRunner('notifyCommand');
            $this->commandRunner->runAll([
                'exportPath' => $exportPath,
                'mode' => (string) ($context['mode'] ?? 'all'),
                'jobCount' => 0,
                'deleteCount' => 0,
                'publicUrl' => (string) ($context['publicUrl'] ?? ''),
                'baseUrl' => (string) ($context['baseUrl'] ?? ''),
            ], null, $commands);
        } catch (\Throwable $e) {
            $this->log(sprintf('[notify] 通知コマンドを実行できませんでした: %s', $e->getMessage()), 'error');
        }
    }

    /**
     * 通知メールを送る
     *
     * @param string $result
     * @param string $message
     * @param array $context
     * @return void
     */
    protected function sendMail(string $result, string $message, array $context): void
    {
        $emails = $this->emails();
        if (!$emails) {
            return;
        }
        try {
            $mailer = $this->createMailer();
            $siteName = (string) BcSiteConfig::get('formal_name');
            $mailer->getMessage()
                ->setTo($emails)
                ->setSubject(sprintf('[CuStatic] %s%s', self::TITLES[$result] ?? $result, $siteName !== '' ? '（' . $siteName . '）' : ''))
                ->setEmailFormat('text')
                ->setBodyText($this->buildBody($result, $message, $context));
            $mailer->getTransport()->send($mailer->getMessage());
            $this->log(sprintf('[notify] 通知メールを送りました: %s', implode(', ', $emails)));
        } catch (\Throwable $e) {
            // DB やメールサーバが止まっていると送れないため、コマンドでの通知と組み合わせて使う
            $this->log(sprintf('[notify] 通知メールを送れませんでした: %s', $e->getMessage()), 'error');
        }
    }

    /**
     * メールの送信クラスを作る（テストで差し替え可能）
     *
     * @return BcMailer
     */
    protected function createMailer(): BcMailer
    {
        return new BcMailer();
    }

    /**
     * メールの本文を作る
     *
     * @param string $result
     * @param string $message
     * @param array $context
     * @return string
     */
    public function buildBody(string $result, string $message, array $context): string
    {
        $mode = (string) ($context['mode'] ?? '');
        $lines = [
            self::TITLES[$result] ?? $result,
            '',
            $message,
            '',
            '日時: ' . date('Y-m-d H:i:s'),
            '書き出し: ' . ($mode === 'diff' ? '差分' : ($mode === 'all' ? '全件' : $mode)),
        ];
        if (!empty($context['baseUrl'])) {
            $lines[] = '書き出し元: ' . $context['baseUrl'];
        }
        $paths = array_values((array) ($context['failedPaths'] ?? []));
        if ($paths) {
            $lines[] = '';
            $lines[] = sprintf('取得できなかったページ（%d 件）:', count($paths));
            foreach (array_slice($paths, 0, self::MAIL_PATH_LIMIT) as $path) {
                $lines[] = '- ' . $path;
            }
            if (count($paths) > self::MAIL_PATH_LIMIT) {
                $lines[] = sprintf('- ほか %d 件', count($paths) - self::MAIL_PATH_LIMIT);
            }
        }
        $lines[] = '';
        $lines[] = '詳しくはログ（logs/cu_static.log）を確認してください。';
        return implode("\n", $lines) . "\n";
    }

    /**
     * 設定 `CuStatic.notifyCommands`
     *
     * @return array
     */
    protected function rawCommands(): array
    {
        return (array) (Configure::read('CuStatic.notifyCommands') ?? []);
    }

    /**
     * 設定 `CuStatic.notifyEmails` をアドレスの配列にする（カンマ区切りの文字列も受け付ける）
     *
     * @return array<int, string>
     */
    protected function emails(): array
    {
        $value = Configure::read('CuStatic.notifyEmails') ?? [];
        $items = is_array($value) ? $value : explode(',', (string) $value);
        return array_values(array_filter(array_map(fn($v) => trim((string) $v), $items), fn($v) => $v !== ''));
    }

    /**
     * 覚えておいた状態を読む
     *
     * @return array{result?: string, notified?: int, since?: int}
     */
    protected function readState(): array
    {
        if (!is_file($this->stateFile)) {
            return [];
        }
        $state = json_decode((string) @file_get_contents($this->stateFile), true);
        return is_array($state) ? $state : [];
    }

    /**
     * 状態を覚えておく
     *
     * @param array $state
     * @return void
     */
    protected function writeState(array $state): void
    {
        if (@file_put_contents($this->stateFile, json_encode($state), LOCK_EX) === false) {
            $this->log(sprintf('[notify] 通知の状態を保存できませんでした: %s', $this->stateFile), 'error');
        }
    }

    /**
     * cu_static.log へ書き出す
     *
     * @param string $message
     * @param string $level
     * @return void
     */
    protected function log(string $message, string $level = 'info'): void
    {
        Log::write($level, sprintf('[pid:%d] %s', getmypid(), $message), ['scope' => ['cu_static']]);
    }

}
