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

    public function setUp(): void
    {
        parent::setUp();
        $this->CuStaticConfigs = TableRegistry::getTableLocator()->get('CuStatic.CuStaticConfigs');
        $this->lockTimeoutBackup = Configure::read('CuStatic.lockTimeout');
        Configure::write('CuStatic.lockTimeout', 3600);
    }

    public function tearDown(): void
    {
        Configure::write('CuStatic.lockTimeout', $this->lockTimeoutBackup);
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

}
