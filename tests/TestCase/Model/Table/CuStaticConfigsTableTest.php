<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Test\TestCase\Model\Table;

use BaserCore\TestSuite\BcTestCase;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use CuStatic\Model\Table\CuStaticConfigsTable;

/**
 * 書き出しの実行中判定（CLI と管理画面の実行ボタンで共通）
 */
class CuStaticConfigsTableTest extends BcTestCase
{

    /**
     * @var CuStaticConfigsTable
     */
    protected $CuStaticConfigs;

    /**
     * @var mixed
     */
    protected $lockTimeoutBackup;

    /**
     * @var mixed
     */
    protected $staleAfterBackup;

    public function setUp(): void
    {
        parent::setUp();
        $this->CuStaticConfigs = TableRegistry::getTableLocator()->get('CuStatic.CuStaticConfigs');
        $this->lockTimeoutBackup = Configure::read('CuStatic.lockTimeout');
        Configure::write('CuStatic.lockTimeout', 3600);
        $this->staleAfterBackup = Configure::read('CuStatic.staleAfter');
        Configure::write('CuStatic.staleAfter', 600);
    }

    public function tearDown(): void
    {
        Configure::write('CuStatic.lockTimeout', $this->lockTimeoutBackup);
        Configure::write('CuStatic.staleAfter', $this->staleAfterBackup);
        unset($this->CuStaticConfigs);
        parent::tearDown();
    }

    /**
     * 実行中フラグが無ければ実行中でも stale でもない
     */
    public function testNotRunningWhenStatusOff(): void
    {
        $now = time();
        $config = (object) ['status' => false, 'started' => new DateTime('@' . ($now - 10))];
        $this->assertFalse($this->CuStaticConfigs->isRunning($config, $now));
        $this->assertFalse($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 開始から lockTimeout 以内なら実行中
     */
    public function testRunningWithinLockTimeout(): void
    {
        $now = time();
        $config = (object) ['status' => true, 'started' => new DateTime('@' . ($now - 3599))];
        $this->assertTrue($this->CuStaticConfigs->isRunning($config, $now));
        $this->assertFalse($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 開始から lockTimeout を超えたら止まっている（stale）とみなす
     */
    public function testStaleAfterLockTimeout(): void
    {
        $now = time();
        $config = (object) ['status' => true, 'started' => new DateTime('@' . ($now - 3600))];
        $this->assertFalse($this->CuStaticConfigs->isRunning($config, $now));
        $this->assertTrue($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 開始時刻の記録が無い実行中フラグは stale とみなす（CLI の従来の判定と同じ）
     */
    public function testStaleWithoutStarted(): void
    {
        $config = (object) ['status' => true, 'started' => null];
        $this->assertFalse($this->CuStaticConfigs->isRunning($config));
        $this->assertTrue($this->CuStaticConfigs->isStale($config));
    }


    /**
     * 同じサーバで、書き出しを始めたプロセスがもう無ければ、開始から間もなくても止まっているとみなす
     */
    public function testStaleWhenProcessIsGone(): void
    {
        $now = time();
        $config = (object) [
            'status' => true,
            'started' => new DateTime('@' . ($now - 60)),
            'heartbeat' => new DateTime('@' . ($now - 5)),
            'pid' => $this->finishedPid(),
            'hostname' => gethostname(),
        ];
        $this->assertSame('dead', $this->CuStaticConfigs->getProcessState($config));
        $this->assertFalse($this->CuStaticConfigs->isRunning($config, $now));
        $this->assertTrue($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 進み続けている書き出しは、開始から lockTimeout を超えても実行中として扱う
     */
    public function testRunningWhileHeartbeatIsFresh(): void
    {
        $now = time();
        $config = (object) [
            'status' => true,
            'started' => new DateTime('@' . ($now - 7200)),
            'heartbeat' => new DateTime('@' . ($now - 599)),
            'pid' => getmypid(),
            'hostname' => gethostname(),
        ];
        $this->assertSame('alive', $this->CuStaticConfigs->getProcessState($config));
        $this->assertTrue($this->CuStaticConfigs->isRunning($config, $now));
    }

    /**
     * プロセスが残っていても、lockTimeout を超えて staleAfter の間進んでいなければ止まっているとみなす
     * （止まったまま応答しないプロセスや、別のプロセスに同じIDが使い回された場合）
     */
    public function testStaleWhenHeartbeatIsOldEvenIfProcessExists(): void
    {
        $now = time();
        $config = (object) [
            'status' => true,
            'started' => new DateTime('@' . ($now - 7200)),
            'heartbeat' => new DateTime('@' . ($now - 600)),
            'pid' => getmypid(),
            'hostname' => gethostname(),
        ];
        $this->assertFalse($this->CuStaticConfigs->isRunning($config, $now));
        $this->assertTrue($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 別のサーバで動いている書き出しは、プロセスを確かめず、時間だけで判定する
     */
    public function testOtherHostIsJudgedByTimeOnly(): void
    {
        $now = time();
        $config = (object) [
            'status' => true,
            'started' => new DateTime('@' . ($now - 60)),
            'heartbeat' => new DateTime('@' . ($now - 60)),
            'pid' => $this->finishedPid(),
            'hostname' => 'other-host.example',
        ];
        $this->assertSame('unknown', $this->CuStaticConfigs->getProcessState($config));
        $this->assertTrue($this->CuStaticConfigs->isRunning($config, $now));
        $config->started = new DateTime('@' . ($now - 3600));
        $config->heartbeat = new DateTime('@' . ($now - 600));
        $this->assertTrue($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * staleAfter を 0 にすると、進み具合を見ずに lockTimeout だけで判定する（これまでの判定）
     */
    public function testStaleAfterZeroUsesLockTimeoutOnly(): void
    {
        Configure::write('CuStatic.staleAfter', 0);
        $now = time();
        $config = (object) [
            'status' => true,
            'started' => new DateTime('@' . ($now - 3600)),
            'heartbeat' => new DateTime('@' . ($now - 1)),
        ];
        $this->assertTrue($this->CuStaticConfigs->isStale($config, $now));
    }

    /**
     * 終わったプロセスのIDを返す
     *
     * @return int
     */
    private function finishedPid(): int
    {
        $proc = proc_open(['sh', '-c', 'exit 0'], [], $pipes);
        $pid = (int) proc_get_status($proc)['pid'];
        proc_close($proc);
        return $pid;
    }

}
