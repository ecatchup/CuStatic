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
use Cake\Database\Schema\TableSchema;
use Cake\ORM\TableRegistry;
use CuStatic\Model\Table\CuStaticRetriesTable;

/**
 * 取得できなかったページの持ち越し（記録・取り直しの対象・上限）
 */
class CuStaticRetriesTableTest extends BcTestCase
{

    /**
     * @var CuStaticRetriesTable
     */
    protected $Retries;

    public function setUp(): void
    {
        parent::setUp();
        $this->Retries = TableRegistry::getTableLocator()->get('CuStatic.CuStaticRetries');
        // テスト用 DB にはプラグインのマイグレーションが流れないため、テストの間だけ表を作る
        $connection = $this->Retries->getConnection();
        $this->dropRetriesTable();
        $schema = new TableSchema($this->Retries->getTable(), [
            'id' => ['type' => 'integer', 'autoIncrement' => true, 'null' => false],
            'url' => ['type' => 'text', 'null' => true],
            'path' => ['type' => 'text', 'null' => true],
            'publish' => ['type' => 'boolean', 'default' => true, 'null' => false],
            'attempts' => ['type' => 'integer', 'default' => 0, 'null' => false],
            'created' => ['type' => 'datetime', 'null' => true],
            'modified' => ['type' => 'datetime', 'null' => true],
        ]);
        $schema->addConstraint('primary', ['type' => 'primary', 'columns' => ['id']]);
        foreach ($schema->createSql($connection) as $sql) {
            $connection->execute($sql);
        }
        $this->Retries->getSchema();
    }

    public function tearDown(): void
    {
        $this->dropRetriesTable();
        TableRegistry::getTableLocator()->clear();
        parent::tearDown();
    }

    /**
     * 全件出力：失敗したページを足し、取得できたページと対象外のページを消す
     */
    public function testRecordFull(): void
    {
        $this->insert('/export/old.html', 1);   // 全件出力の対象から外れた（消えたページ）
        $this->insert('/export/fixed.html', 2); // 今回は取得できた
        $this->insert('/export/again.html', 1); // 今回も失敗

        $jobs = $this->jobs(['/export/fixed.html', '/export/again.html', '/export/new.html', '/export/ok.html']);
        $givenUp = $this->Retries->record($jobs, ['/export/again.html', '/export/new.html'], 5, true);

        $this->assertSame([], $givenUp);
        $this->assertSame(['/export/again.html' => 2, '/export/new.html' => 1], $this->rows());
    }

    /**
     * 差分出力：対象に含まれない行（今回取得し直さなかったページ）は残す
     */
    public function testRecordDiffKeepsUntracked(): void
    {
        $this->insert('/export/other.html', 1);
        $this->insert('/export/fixed.html', 1);

        $this->Retries->record($this->jobs(['/export/fixed.html']), [], 5, false);

        $this->assertSame(['/export/other.html' => 1], $this->rows());
    }

    /**
     * 失敗が上限の回数に達したページは、取り直しをやめて消す
     */
    public function testRecordGivesUpAtMaxRuns(): void
    {
        $this->insert('/export/broken.html', 2);

        $givenUp = $this->Retries->record($this->jobs(['/export/broken.html', '/export/once.html']), ['/export/broken.html', '/export/once.html'], 3, false);

        $this->assertSame(['/export/broken.html'], $givenUp);
        $this->assertSame(['/export/once.html' => 1], $this->rows());
    }

    /**
     * 取り直しの対象は、今の出力先にあるページだけ
     */
    public function testFindJobsFiltersByExportPath(): void
    {
        $this->insert('/export/a.html', 1, false);
        $this->insert('/old-export/b.html', 1);

        $jobs = $this->Retries->findJobs('/export/');

        $this->assertSame([
            '/export/a.html' => ['url' => 'http://localhost/a.html', 'path' => '/export/a.html', 'publish' => false],
        ], $jobs);
    }

    /**
     * 行を足す
     */
    private function insert(string $path, int $attempts, bool $publish = true): void
    {
        $this->Retries->saveOrFail($this->Retries->newEntity([
            'url' => 'http://localhost/' . basename($path),
            'path' => $path,
            'publish' => $publish,
            'attempts' => $attempts,
        ]));
    }

    /**
     * 出力先パスからジョブを作る
     *
     * @param array<int, string> $paths
     * @return array
     */
    private function jobs(array $paths): array
    {
        return array_map(fn(string $path) => ['url' => 'http://localhost/' . basename($path), 'path' => $path, 'publish' => true], $paths);
    }

    /**
     * 出力先パス => 失敗の回数
     *
     * @return array<string, int>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->Retries->find()->orderBy(['id' => 'ASC'])->all() as $row) {
            $rows[(string) $row->path] = (int) $row->attempts;
        }
        ksort($rows);
        return $rows;
    }

    /**
     * テスト用の表を消す
     */
    private function dropRetriesTable(): void
    {
        $connection = $this->Retries->getConnection();
        $table = $this->Retries->getTable();
        if (in_array($table, $connection->getSchemaCollection()->listTables(), true)) {
            $schema = new TableSchema($table);
            foreach ($schema->dropSql($connection) as $sql) {
                $connection->execute($sql);
            }
        }
    }

}
