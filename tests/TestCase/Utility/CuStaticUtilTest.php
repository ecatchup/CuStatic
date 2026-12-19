<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Test\TestCase\Utility;

use BaserCore\TestSuite\BcTestCase;
use CuStatic\Utility\CuStaticUtil;

/**
 * CuStaticUtilTest
 *
 * 破壊的削除の安全判定（unsafeReason）の純粋ロジックを検証する。
 */
class CuStaticUtilTest extends BcTestCase
{

    /**
     * 空文字・空白のみは必須バリデーションへ委ねるため null（安全扱い）
     */
    public function testUnsafeReasonReturnsNullForEmpty(): void
    {
        $this->assertNull(CuStaticUtil::unsafeReason(''));
        $this->assertNull(CuStaticUtil::unsafeReason('   '));
    }

    /**
     * 実在しないパスは削除対象にならないため null（安全扱い）
     */
    public function testUnsafeReasonReturnsNullForNonExistentPath(): void
    {
        $this->assertNull(CuStaticUtil::unsafeReason('/no/such/custatic/path/xyzzy'));
    }

    /**
     * アプリの重要ディレクトリ（webroot・config）は拒否
     */
    public function testUnsafeReasonRejectsProtectedDirectories(): void
    {
        $this->assertNotNull(CuStaticUtil::unsafeReason(WWW_ROOT));
        $this->assertNotNull(CuStaticUtil::unsafeReason(CONFIG));
    }

    /**
     * アプリルート自身は保護対象ディレクトリとして拒否
     */
    public function testUnsafeReasonRejectsAppRoot(): void
    {
        $reason = CuStaticUtil::unsafeReason(ROOT);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('重要ディレクトリ', $reason);
    }

    /**
     * アプリルートの祖先（配下にアプリ本体を含む上位）は拒否
     */
    public function testUnsafeReasonRejectsAncestorOfAppRoot(): void
    {
        $parent = dirname(rtrim(ROOT, DIRECTORY_SEPARATOR));
        $reason = CuStaticUtil::unsafeReason($parent);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('アプリ本体', $reason);
    }

    /**
     * アプリ外の十分に深い実在ディレクトリは安全（null）
     */
    public function testUnsafeReasonAllowsSafeExternalPath(): void
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'custatic_safe_' . getmypid();
        @mkdir($dir, 0777, true);
        try {
            $this->assertNull(CuStaticUtil::unsafeReason($dir));
        } finally {
            @rmdir($dir);
        }
    }

    /**
     * 内部リンクの href を静的HTML向けパスへ変換する
     *
     * （CuStaticService から CuStaticUtil へ移設。期待値は移設前のまま＝挙動不変の証明）
     *
     * @dataProvider convertHrefDataProvider
     */
    public function testConvertHref(string $href, string $expected): void
    {
        $this->assertSame($expected, CuStaticUtil::convertHref($href, 'example.com', '/news/current'));
    }

    public static function convertHrefDataProvider(): array
    {
        return [
            // アンカー・外部スキームはそのまま
            'アンカー' => ['#section', '#section'],
            'mailto' => ['mailto:info@example.com', 'mailto:info@example.com'],
            // 別ホストの絶対URLはそのまま
            '別ホスト' => ['https://other.example.net/foo', 'https://other.example.net/foo'],
            // 同一ホストの絶対URL → 拡張子付与
            '同一ホスト絶対URL' => ['https://example.com/about', '/about.html'],
            // 拡張子なしのルート相対 → .html 付与
            '拡張子なし' => ['/company/access', '/company/access.html'],
            // 末尾スラッシュ → index.html
            '末尾スラッシュ' => ['/company/', '/company/index.html'],
            // 拡張子付き（アセット）はそのまま
            'アセット' => ['/theme/style.css', '/theme/style.css'],
            // 相対リンクは現在パスのディレクトリ基準で解決
            '相対リンク' => ['sub/page', '/news/sub/page.html'],
            // ページネーション page>=2 → /page-N.html
            'ページネーション' => ['/news?page=2', '/news/page-2.html'],
            // page=1 は一覧本体
            'ページ1' => ['/news?page=1', '/news.html'],
            // 日付アーカイブの月はゼロ埋めに正規化
            '日付アーカイブ' => ['/news/archives/date/2026/6', '/news/archives/date/2026/06.html'],
            // ページ内の位置指定（フラグメント）は変換後も残す
            'ルートとフラグメント' => ['/#contact', '/index.html#contact'],
            '拡張子なしとフラグメント' => ['/about#team', '/about.html#team'],
            '同一ホスト絶対URLとフラグメント' => ['https://example.com/about/#team', '/about/index.html#team'],
            'ページネーションとフラグメント' => ['/news?page=2#list', '/news/page-2.html#list'],
            'アセットとフラグメント' => ['/files/doc.pdf#page=2', '/files/doc.pdf#page=2'],
        ];
    }

    /**
     * linkStyle=pretty では .html・index.html を付けない（出力ファイルとの対応は html と同じ）
     *
     * @dataProvider convertHrefPrettyDataProvider
     */
    public function testConvertHrefPretty(string $href, string $expected): void
    {
        $original = \Cake\Core\Configure::read('CuStatic.linkStyle');
        \Cake\Core\Configure::write('CuStatic.linkStyle', 'pretty');
        try {
            $this->assertSame($expected, CuStaticUtil::convertHref($href, 'example.com', '/news/current'));
        } finally {
            \Cake\Core\Configure::write('CuStatic.linkStyle', $original);
        }
    }

    public static function convertHrefPrettyDataProvider(): array
    {
        return [
            'アンカー' => ['#section', '#section'],
            '別ホスト' => ['https://other.example.net/foo', 'https://other.example.net/foo'],
            '同一ホスト絶対URL' => ['https://example.com/about', '/about'],
            '拡張子なし' => ['/company/access', '/company/access'],
            '末尾スラッシュ' => ['/company/', '/company/'],
            'ルート' => ['/', '/'],
            '/index は末尾スラッシュに揃える' => ['/news/index', '/news/'],
            'アセット' => ['/theme/style.css', '/theme/style.css'],
            '.html 付きはそのまま' => ['/about/guide.html', '/about/guide.html'],
            '相対リンク' => ['sub/page', '/news/sub/page'],
            'ページネーション' => ['/news?page=2', '/news/page-2'],
            '一覧のページネーション' => ['/news/?page=3', '/news/index/page-3'],
            'ページ1' => ['/news?page=1', '/news'],
            '日付アーカイブ' => ['/news/archives/date/2026/6', '/news/archives/date/2026/06'],
            'ルートとフラグメント' => ['/#contact', '/#contact'],
            'ページネーションとフラグメント' => ['/news?page=2#list', '/news/page-2#list'],
        ];
    }

    /**
     * linkStyle=pretty では canonical（同一ホストの絶対URL）も拡張子なしのまま
     */
    public function testConvertHeadUrlsPretty(): void
    {
        $original = \Cake\Core\Configure::read('CuStatic.linkStyle');
        \Cake\Core\Configure::write('CuStatic.linkStyle', 'pretty');
        try {
            $html = '<link rel="canonical" href="https://example.com/about">'
                . '<meta property="og:url" content="https://example.com/news/index">';
            $converted = CuStaticUtil::convertHeadUrls($html, 'https://example.com/about');
            $this->assertStringContainsString('href="https://example.com/about"', $converted);
            $this->assertStringContainsString('content="https://example.com/news/"', $converted);
        } finally {
            \Cake\Core\Configure::write('CuStatic.linkStyle', $original);
        }
    }

    /**
     * リダイレクト先は同じホストのときだけ追う
     *
     * @dataProvider resolveRedirectUrlDataProvider
     */
    public function testResolveRedirectUrl(string $url, string $location, ?string $expected): void
    {
        $this->assertSame($expected, CuStaticUtil::resolveRedirectUrl($url, $location));
    }

    public static function resolveRedirectUrlDataProvider(): array
    {
        return [
            'index を / へ（絶対URL）' => ['http://localhost/about/index', 'http://localhost/about/', 'http://localhost/about/'],
            'ルート相対' => ['http://localhost/news/index?page=2', '/news/?page=2', 'http://localhost/news/?page=2'],
            'http → https は追う' => ['http://example.com/about/index', 'https://example.com/about/', 'https://example.com/about/'],
            'ポート付き' => ['https://localhost:8543/index', 'https://localhost:8543/', 'https://localhost:8543/'],
            '相対パス' => ['http://localhost/news/index', 'page', 'http://localhost/news/page'],
            '別ホストは追わない' => ['http://localhost/about', 'https://other.example.net/about', null],
            'ポート違いは追わない' => ['http://localhost/about', 'http://localhost:8080/about', null],
            'Location なし' => ['http://localhost/about', '', null],
        ];
    }

    /**
     * メールフォームページの症状再現: <a href> の内部リンクが静的URLへ変換される
     *
     * CuStaticAddonMailForm が自前生成するフォームページ（/contact/）で、
     * `/sample` のような拡張子なしリンクが動的URLのまま残る問題の回帰テスト。
     */
    public function testConvertHtmlLinksOnMailFormPage(): void
    {
        $sourceUrl = 'https://cfadmin.example.com/contact/';
        $html = '<a href="/sample">サンプル</a>'
            . '<a href="https://cfadmin.example.com/sample">絶対URL</a>'
            . '<a href="/contact/">自ページ</a>'
            . '<a href="https://external.example.net/sample">外部</a>'
            . '<a href="mailto:info@example.com">メール</a>'
            . '<form action="/contact/confirm" method="post"></form>';

        $converted = CuStaticUtil::convertHtmlLinks($html, $sourceUrl);

        $this->assertStringContainsString('href="/sample.html"', $converted);
        // 同一ホストの絶対URLもルート相対の静的URLへ
        $this->assertStringContainsString('>絶対URL</a>', $converted);
        $this->assertStringNotContainsString('https://cfadmin.example.com/sample', $converted);
        $this->assertStringContainsString('href="/contact/index.html"', $converted);
        // 外部リンク・mailto は不変
        $this->assertStringContainsString('href="https://external.example.net/sample"', $converted);
        $this->assertStringContainsString('href="mailto:info@example.com"', $converted);
        // <a href> 以外（form action 等）は変更しない（JS の /confirm 判定を壊さない）
        $this->assertStringContainsString('action="/contact/confirm"', $converted);
    }

    /**
     * CLI の PHP バイナリ（php・バージョン付き php8.5/php85）は CLI と判定する
     */
    public function testIsCliPhpBinaryAcceptsCliBinaries(): void
    {
        $this->assertTrue(CuStaticUtil::isCliPhpBinary('/usr/bin/php'));
        $this->assertTrue(CuStaticUtil::isCliPhpBinary('/usr/local/bin/php8.5'));
        $this->assertTrue(CuStaticUtil::isCliPhpBinary('/opt/remi/php85/root/bin/php'));
        $this->assertTrue(CuStaticUtil::isCliPhpBinary('/usr/bin/php85'));
    }

    /**
     * FPM/CGI/Web サーバ等の SAPI バイナリは CLI と判定しない
     */
    public function testIsCliPhpBinaryRejectsNonCliBinaries(): void
    {
        $this->assertFalse(CuStaticUtil::isCliPhpBinary(''));
        $this->assertFalse(CuStaticUtil::isCliPhpBinary('/usr/sbin/php-fpm'));
        $this->assertFalse(CuStaticUtil::isCliPhpBinary('/opt/remi/php85/root/usr/sbin/php-fpm'));
        $this->assertFalse(CuStaticUtil::isCliPhpBinary('/usr/bin/php-cgi'));
        $this->assertFalse(CuStaticUtil::isCliPhpBinary('/usr/sbin/httpd'));
        $this->assertFalse(CuStaticUtil::isCliPhpBinary('/usr/sbin/apache2'));
    }

    /**
     * 設定 CuStatic.phpBinary が指定されていれば最優先で採用される
     */
    public function testGetPhpBinaryPrefersConfiguredValue(): void
    {
        $original = \Cake\Core\Configure::read('CuStatic.phpBinary');
        \Cake\Core\Configure::write('CuStatic.phpBinary', '/opt/remi/php85/root/bin/php');
        try {
            $this->assertSame('/opt/remi/php85/root/bin/php', CuStaticUtil::getPhpBinary());
        } finally {
            \Cake\Core\Configure::write('CuStatic.phpBinary', $original);
        }
    }

    /**
     * 設定未指定でも何らかの非空パスへ解決される（CLI 実行下では PHP_BINARY 自身）
     */
    public function testGetPhpBinaryResolvesWithoutConfig(): void
    {
        $original = \Cake\Core\Configure::read('CuStatic.phpBinary');
        \Cake\Core\Configure::write('CuStatic.phpBinary', null);
        try {
            $resolved = CuStaticUtil::getPhpBinary();
            $this->assertNotSame('', $resolved);
            // テストは CLI（phpunit）で実行されるため、PHP_BINARY がそのまま採用されるはず
            if (CuStaticUtil::isCliPhpBinary(PHP_BINARY)) {
                $this->assertSame(PHP_BINARY, $resolved);
            }
        } finally {
            \Cake\Core\Configure::write('CuStatic.phpBinary', $original);
        }
    }

    /**
     * 取得元URLを公開URLへ置き換える（スキーム違い・プロトコル相対・JSON エスケープ）
     */
    public function testReplaceOrigins(): void
    {
        $from = ['https://admin.example.com'];
        $to = 'https://www.example.com';

        $html = '<link href="https://admin.example.com/news/" rel="canonical">'
            . '<img src="http://admin.example.com/files/a.jpg">'
            . '<img src="//admin.example.com/files/b.jpg">'
            . '<script type="application/ld+json">{"url":"https:\/\/admin.example.com\/about"}</script>'
            . '<a href="https://admin.example.com">top</a>'
            . "<p>https://admin.example.com</p>";
        $expected = '<link href="https://www.example.com/news/" rel="canonical">'
            . '<img src="https://www.example.com/files/a.jpg">'
            . '<img src="//www.example.com/files/b.jpg">'
            . '<script type="application/ld+json">{"url":"https:\/\/www.example.com\/about"}</script>'
            . '<a href="https://www.example.com">top</a>'
            . "<p>https://www.example.com</p>";
        $this->assertSame($expected, CuStaticUtil::replaceOrigins($html, $from, $to));
    }

    /**
     * ホスト名の境界を判定し、別オリジン（サブドメイン延長・別ポート・パス中の文字列）は置き換えない
     */
    public function testReplaceOriginsKeepsOtherOrigins(): void
    {
        $from = ['https://admin.example.com'];
        $to = 'https://www.example.com';
        $html = '<a href="https://admin.example.com.evil.test/">x</a>'
            . '<a href="https://admin.example.com:8080/">y</a>'
            . '<a href="https://sub.admin.example.com/">z</a>'
            . '<a href="https://other.test/?u=admin.example.com/">w</a>';
        $this->assertSame($html, CuStaticUtil::replaceOrigins($html, $from, $to));
    }

    /**
     * ポート付き・サブディレクトリ付きの取得元、公開URL未設定・同一URLの扱い
     */
    public function testReplaceOriginsWithPortAndPath(): void
    {
        $this->assertSame(
            '<a href="https://www.example.com/news/">x</a>',
            CuStaticUtil::replaceOrigins('<a href="http://localhost:8080/news/">x</a>', ['http://localhost:8080'], 'https://www.example.com/')
        );
        // サブディレクトリ設置の取得元は、パスごと公開URLへ置き換える（パスの前方一致だけでは置き換えない）
        $this->assertSame(
            '<a href="https://www.example.com/news/">x</a><a href="https://admin.test/cmsx/">y</a>',
            CuStaticUtil::replaceOrigins('<a href="https://admin.test/cms/news/">x</a><a href="https://admin.test/cmsx/">y</a>', ['https://admin.test/cms'], 'https://www.example.com')
        );
        $html = '<a href="https://admin.test/">x</a>';
        $this->assertSame($html, CuStaticUtil::replaceOrigins($html, ['https://admin.test'], ''));
        $this->assertSame($html, CuStaticUtil::replaceOrigins($html, ['https://admin.test/'], 'https://admin.test'));
    }

    /**
     * ルート相対のパスの先頭にある取得元のベースパスを、公開URLのパスへ置き換える
     */
    public function testReplaceBasePaths(): void
    {
        $html = '<a href="/sub/news/index.html">a</a>'
            . '<img src="/sub/img/a.png" srcset="/sub/img/a.png 1x, /sub/img/a@2x.png 2x">'
            . '<form action="/sub/search?q=1"></form>'
            . '<script data-baseUrl="/sub"></script>'
            . '<div style="background:url(\'/sub/img/bg.png\')"></div>'
            . '<a href="/sub#top">t</a>'
            . '<a href="/subway/">x</a><a href="/other/sub/">y</a><p>/sub/ の説明</p>';
        // ルートで公開する
        $this->assertSame(
            '<a href="/news/index.html">a</a>'
            . '<img src="/img/a.png" srcset="/img/a.png 1x, /img/a@2x.png 2x">'
            . '<form action="/search?q=1"></form>'
            . '<script data-baseUrl=""></script>'
            . '<div style="background:url(\'/img/bg.png\')"></div>'
            . '<a href="/#top">t</a>'
            . '<a href="/subway/">x</a><a href="/other/sub/">y</a><p>/sub/ の説明</p>',
            CuStaticUtil::replaceBasePaths($html, ['/sub'], '')
        );
        // 別のパスで公開する
        $this->assertSame(
            '<a href="/site/news/">a</a><script data-baseUrl="/site"></script>',
            CuStaticUtil::replaceBasePaths('<a href="/sub/news/">a</a><script data-baseUrl="/sub"></script>', ['/sub/'], '/site/')
        );
        // 取得元と公開URLのパスが同じ、取得元がルートなら置き換えない
        $same = '<a href="/sub/news/">a</a>';
        $this->assertSame($same, CuStaticUtil::replaceBasePaths($same, ['/sub'], '/sub'));
        $this->assertSame($same, CuStaticUtil::replaceBasePaths($same, [], ''));
    }

    /**
     * canonical・og:url の拡張子なしURLを .html 付きへ変換する（ホストは保持）
     */
    public function testConvertHeadUrls(): void
    {
        $url = 'https://admin.example.com/about';
        $html = '<link href="https://admin.example.com/about" rel="canonical">'
            . '<link rel="canonical" href="https://admin.example.com/news/">'
            . '<meta property="og:url" content="https://admin.example.com/news/archives/2">'
            . '<link rel="stylesheet" href="https://admin.example.com/css/style">';
        $expected = '<link href="https://admin.example.com/about.html" rel="canonical">'
            . '<link rel="canonical" href="https://admin.example.com/news/">'
            . '<meta property="og:url" content="https://admin.example.com/news/archives/2.html">'
            . '<link rel="stylesheet" href="https://admin.example.com/css/style">';
        $this->assertSame($expected, CuStaticUtil::convertHeadUrls($html, $url));
    }

    /**
     * RSS の <link>・<guid> の記事URLを .html 付きへ変換する（enclosure・別ホスト・ディレクトリURLは不変）
     */
    public function testConvertFeedLinks(): void
    {
        $url = 'https://admin.example.com/news/index.rss';
        $xml = '<rss><channel><link>https://admin.example.com/</link>'
            . '<item><link>https://admin.example.com/news/archives/2</link>'
            . '<guid>https://admin.example.com/news/archives/2</guid>'
            . '<enclosure url="https://admin.example.com/files/a.jpg" type="" length=""/></item>'
            . '<item><link>https://other.test/page</link></item></channel></rss>';
        $expected = '<rss><channel><link>https://admin.example.com/</link>'
            . '<item><link>https://admin.example.com/news/archives/2.html</link>'
            . '<guid>https://admin.example.com/news/archives/2.html</guid>'
            . '<enclosure url="https://admin.example.com/files/a.jpg" type="" length=""/></item>'
            . '<item><link>https://other.test/page</link></item></channel></rss>';
        $this->assertSame($expected, CuStaticUtil::convertFeedLinks($xml, $url));
    }

    /**
     * MCP（BcMcp の McpProxy）経由のリクエストを判定する
     *
     * MCP からの保存も差分キューに積むため。/mcp・/bc-mcp どちらのパスでも
     * ルーティング結果（plugin・controller）で判定する
     *
     * @dataProvider isMcpRequestDataProvider
     */
    public function testIsMcpRequest(?array $params, bool $expected): void
    {
        $request = $params === null ? null : new \Cake\Http\ServerRequest(['params' => $params]);
        $this->assertSame($expected, CuStaticUtil::isMcpRequest($request));
    }

    public static function isMcpRequestDataProvider(): array
    {
        return [
            'MCP エンドポイント' => [['plugin' => 'BcMcp', 'controller' => 'McpProxy', 'action' => 'index'], true],
            'BcMcp の OAuth（保存しない）' => [['plugin' => 'BcMcp', 'controller' => 'Oauth2', 'action' => 'token'], false],
            'フロント' => [['plugin' => 'BaserCore', 'controller' => 'Pages', 'action' => 'display'], false],
            'プラグインなし' => [['plugin' => null, 'controller' => 'McpProxy', 'action' => 'index'], false],
            'リクエストなし（CLI）' => [null, false],
        ];
    }

    /**
     * @dataProvider urlToExportPathDataProvider
     */
    public function testUrlToExportPath(string $url, string $expected): void
    {
        $this->assertSame($expected, CuStaticUtil::urlToExportPath($url));
    }

    public static function urlToExportPathDataProvider(): array
    {
        return [
            'トップ' => ['/', 'index.html'],
            'フォルダ' => ['/news/', 'news' . DIRECTORY_SEPARATOR . 'index.html'],
            'ページ' => ['/about', 'about.html'],
            '階層ページ' => ['/service/web', 'service' . DIRECTORY_SEPARATOR . 'web.html'],
            '先頭スラッシュなし' => ['about', 'about.html'],
            '.html で終わるページ（html モード）' => ['/manuals/etc/6.html', 'manuals' . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . '6.html'],
        ];
    }

    /**
     * 固定ページの出力ファイル名。URL が .html で終わるページは linkStyle で変わる
     *
     * @dataProvider pageFilePathDataProvider
     */
    public function testPageFilePath(string $linkStyle, string $pagePath, string $expected): void
    {
        $original = \Cake\Core\Configure::read('CuStatic.linkStyle');
        \Cake\Core\Configure::write('CuStatic.linkStyle', $linkStyle);
        try {
            $this->assertSame($expected, CuStaticUtil::pageFilePath($pagePath));
        } finally {
            \Cake\Core\Configure::write('CuStatic.linkStyle', $original);
        }
    }

    public static function pageFilePathDataProvider(): array
    {
        return [
            'html: 通常' => ['html', 'about', 'about.html'],
            'html: .html で終わる' => ['html', 'manuals/etc/6.html', 'manuals/etc/6.html'],
            'html: 末尾スラッシュは無視' => ['html', 'about/', 'about.html'],
            'pretty: 通常' => ['pretty', 'about', 'about.html'],
            'pretty: .html で終わる' => ['pretty', 'manuals/etc/6.html', 'manuals/etc/6.html.html'],
        ];
    }

}
