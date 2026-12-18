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
use CuStatic\Service\CuStaticService;
use RuntimeException;

/**
 * 全件出力を作業用のフォルダに作り、出力先へ同期する
 */
class CuStaticServiceStagingTest extends BcTestCase
{

    /**
     * @var string
     */
    protected string $tmp;

    /**
     * @var string 作業用のフォルダ
     */
    protected string $staging;

    /**
     * @var string 出力先
     */
    protected string $export;

    /**
     * @var mixed
     */
    protected $stagingBackup;

    public function setUp(): void
    {
        parent::setUp();
        if (!defined('LOG_CU_STATIC')) {
            define('LOG_CU_STATIC', 'cu_static');
        }
        $this->tmp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'custatic_staging_' . getmypid() . DIRECTORY_SEPARATOR;
        $this->staging = $this->tmp . 'build' . DIRECTORY_SEPARATOR;
        $this->export = $this->tmp . 'public' . DIRECTORY_SEPARATOR;
        mkdir($this->staging, 0777, true);
        mkdir($this->export, 0777, true);
        $this->stagingBackup = Configure::read('CuStatic.stagingPath');
    }

    public function tearDown(): void
    {
        Configure::write('CuStatic.stagingPath', $this->stagingBackup);
        if (is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
        parent::tearDown();
    }

    /**
     * 作業用のフォルダを指定しなければ使わない
     */
    public function testGetStagingPathEmpty(): void
    {
        Configure::write('CuStatic.stagingPath', '');
        $this->assertSame('', (new CuStaticService())->getStagingPath($this->export));
    }

    /**
     * 末尾の区切り文字を付けて返す
     */
    public function testGetStagingPath(): void
    {
        Configure::write('CuStatic.stagingPath', rtrim($this->staging, DIRECTORY_SEPARATOR));
        $this->assertSame($this->staging, (new CuStaticService())->getStagingPath($this->export));
    }

    /**
     * 出力先と同じ・出力先の中・出力先を含むフォルダは使えない
     */
    public function testGetStagingPathRejectsOverlap(): void
    {
        $service = new CuStaticService();
        foreach ([$this->export, $this->export . 'build', $this->tmp] as $path) {
            Configure::write('CuStatic.stagingPath', $path);
            try {
                $service->getStagingPath($this->export);
                $this->fail('例外が投げられませんでした: ' . $path);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('CuStatic.stagingPath', $e->getMessage());
            }
        }
    }

    /**
     * 変わったファイルを写し、無くなったものを消し、出力先のフォルダ自体は作り直さない
     */
    public function testPublishStaging(): void
    {
        // 公開中: 古い about・変わらない css・消えたページとフォルダ・ファイルからフォルダに変わるもの
        $this->makeFile($this->export . 'about.html', 'old about');
        $this->makeFile($this->export . 'css/style.css', 'body{}', 1000000000);
        $this->makeFile($this->export . 'gone.html', 'gone');
        $this->makeFile($this->export . 'old/index.html', 'old dir');
        $this->makeFile($this->export . 'news', 'was a file');
        $inode = fileinode($this->export);

        // 作業用: 新しい about・同じ css・新しいページ・news がフォルダに
        $this->makeFile($this->staging . 'about.html', 'new about');
        $this->makeFile($this->staging . 'css/style.css', 'body{}', 1000000000);
        $this->makeFile($this->staging . 'service/index.html', 'service');
        $this->makeFile($this->staging . 'news/index.html', 'news');

        (new CuStaticService())->publishStaging($this->staging, $this->export);

        $this->assertSame($inode, fileinode($this->export));
        $this->assertSame('new about', file_get_contents($this->export . 'about.html'));
        $this->assertSame('body{}', file_get_contents($this->export . 'css/style.css'));
        $this->assertSame('service', file_get_contents($this->export . 'service/index.html'));
        $this->assertSame('news', file_get_contents($this->export . 'news/index.html'));
        $this->assertFileDoesNotExist($this->export . 'gone.html');
        $this->assertDirectoryDoesNotExist($this->export . 'old');
        // 別名で書いた一時ファイルが残っていない
        $this->assertSame([], glob($this->export . '.cu_static_sync_*'));
        // 作業用のフォルダは空になる（フォルダ自体は残す）
        $this->assertDirectoryExists($this->staging);
        $this->assertSame([], array_diff(scandir($this->staging), ['.', '..']));
    }

    /**
     * 取得できなかったページは、公開中のものを残す
     */
    public function testPublishStagingKeepsFailedPages(): void
    {
        $this->makeFile($this->export . 'about.html', 'old about');
        $this->makeFile($this->export . 'blog/1.html', 'old post');
        $this->makeFile($this->staging . 'index.html', 'top');

        (new CuStaticService())->publishStaging($this->staging, $this->export, [
            $this->staging . 'about.html',
            $this->staging . 'blog/1.html',
            // 公開中にも無いページは、何も残らない
            $this->staging . 'new.html',
        ]);

        $this->assertSame('old about', file_get_contents($this->export . 'about.html'));
        $this->assertSame('old post', file_get_contents($this->export . 'blog/1.html'));
        $this->assertSame('top', file_get_contents($this->export . 'index.html'));
        $this->assertFileDoesNotExist($this->export . 'new.html');
    }

    /**
     * 取得できなかったページの公開中のものを残せなければ、同期せずに止める（出力先から何も消さない）
     */
    public function testPublishStagingStopsWhenFailedPageCannotBeKept(): void
    {
        $this->makeFile($this->export . 'about.html', 'old about');
        $this->makeFile($this->export . 'other.html', 'other');
        $this->makeFile($this->staging . 'index.html', 'top');
        // 写す先がフォルダになっていて、写せない
        mkdir($this->staging . 'about.html');

        try {
            (new CuStaticService())->publishStaging($this->staging, $this->export, [$this->staging . 'about.html']);
            $this->fail('例外が投げられませんでした');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('同期せずに中断しました', $e->getMessage());
        }
        $this->assertSame('old about', file_get_contents($this->export . 'about.html'));
        $this->assertSame('other', file_get_contents($this->export . 'other.html'));
        $this->assertFileDoesNotExist($this->export . 'index.html');
    }

    /**
     * webroot 直下のコピーで、作業用のフォルダに作るときの出力先も除く
     */
    public function testCopyRootFilesSkipsGivenPaths(): void
    {
        $www = $this->tmp . 'www' . DIRECTORY_SEPARATOR;
        $this->makeFile($www . 'robots.txt', 'robots');
        $this->makeFile($www . 'static/index.html', 'published site');
        $this->makeFile($www . 'docs/a.pdf', 'pdf');

        $copied = (new CuStaticService())->copyRootFiles($www, $this->staging, [$www . 'static']);

        sort($copied);
        $this->assertSame(['docs', 'robots.txt'], $copied);
        $this->assertDirectoryDoesNotExist($this->staging . 'static');
    }

    /**
     * ファイルを作る
     *
     * @param string $path
     * @param string $content
     * @param int|null $mtime
     * @return void
     */
    private function makeFile(string $path, string $content, ?int $mtime = null): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
        if ($mtime !== null) {
            touch($path, $mtime);
        }
    }

}
