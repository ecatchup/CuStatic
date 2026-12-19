<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Utility;

use Cake\Core\Configure;
use Cake\Http\ServerRequest;

/**
 * CuStaticUtil
 *
 * CuStatic プラグインの汎用ユーティリティ。
 */
class CuStaticUtil
{

    /**
     * バックグラウンド実行に使う CLI PHP バイナリのパスを解決する
     *
     * Web コンテキストの PHP_BINARY は FPM/CGI/Apache モジュールでは CLI ではない
     * バイナリを指す。また PATH 上の `php` は別バージョン（OS 標準の古い PHP 等）の
     * ことがあるため、実行中と同じビルドの CLI（PHP_BINDIR/php）を PATH より優先する。
     *
     * 解決順:
     * 1. 設定 `CuStatic.phpBinary`（setting_customize.php で明示指定）
     * 2. PHP_BINARY（CLI バイナリの場合のみ）
     * 3. PHP_BINDIR/php（実行中と同一ビルドの CLI。Remi SCL 等のバージョン別配置に対応）
     * 4. PATH 上の php（バージョン不一致の可能性がある最終手段）
     * 5. /usr/local/bin/php
     *
     * @return string
     */
    public static function getPhpBinary(): string
    {
        $configured = (string)(Configure::read('CuStatic.phpBinary') ?? '');
        if (trim($configured) !== '') {
            return trim($configured);
        }

        if (self::isCliPhpBinary(PHP_BINARY)) {
            return PHP_BINARY;
        }

        $sameBuild = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
        if (is_executable($sameBuild)) {
            return $sameBuild;
        }

        // `which` は環境により存在しないため、シェルビルトインの `command -v` を使う
        $which = trim((string)shell_exec('command -v php 2>/dev/null'));
        if ($which !== '') {
            return $which;
        }

        return '/usr/local/bin/php';
    }

    /**
     * パスが CLI の PHP バイナリらしいかを判定する
     *
     * `php`・`php8.5`・`php85` 等は CLI とみなし、
     * `php-fpm`・`php-cgi`・`httpd` 等の SAPI バイナリは除外する。
     *
     * @param string $bin 判定対象のバイナリパス
     * @return bool
     */
    public static function isCliPhpBinary(string $bin): bool
    {
        if (trim($bin) === '') {
            return false;
        }
        return (bool)preg_match('/^php[0-9.]*$/', basename($bin));
    }

    /**
     * HTML内の内部リンク（<a href>）を静的HTML向けに書き換える
     *
     * DOMDocument を使うと saveHTML() が日本語を数値文字参照（&#xxxx;）へ変換するため、
     * href 属性のみを文字列置換で書き換え、本文は一切変更しない。
     *
     * 状態を持たない純粋な文字列変換のため、本体（CuStaticService::exportHtml）だけでなく
     * アドオンが自前生成するページ（CuStaticAddonMailForm のフォームページ等）からも再利用できる。
     *
     * @param string $html
     * @param string $currentUrl 取得元ページのURL（相対リンク・ページネーション解決に使用）
     * @return string
     */
    public static function convertHtmlLinks(string $html, string $currentUrl): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $baseHost = parse_url($currentUrl, PHP_URL_HOST) ?? '';
        $currentPath = parse_url($currentUrl, PHP_URL_PATH) ?? '/';

        return (string) preg_replace_callback(
            '/(<a\b[^>]*?\shref\s*=\s*)(["\'])(.*?)\2/i',
            fn($m) => $m[1] . $m[2] . self::convertHref($m[3], $baseHost, $currentPath) . $m[2],
            $html
        );
    }

    /**
     * 単一の href を静的HTML向けパスへ変換する
     *
     * 変換対象は同一ホストの内部リンクのみ。外部URL・アンカー・mailto 等はそのまま返す。
     *   - 末尾 / → /index.html
     *   - 拡張子なし → .html 付与
     *   - ページネーション ?page=N（N>=2）→ {パス}/page-N.html（baserCMS5 のクエリ形式に対応）
     * 設定 `CuStatic.linkStyle` が pretty の場合は .html・index.html を付けない（applyLinkStyle()）。
     *
     * @param string $href 元の href
     * @param string $baseHost 対象ホスト
     * @param string $currentPath 取得元ページのパス（相対リンク解決の基準）
     * @return string
     */
    public static function convertHref(string $href, string $baseHost, string $currentPath): string
    {
        $raw = trim($href);
        if ($raw === '') {
            return $href;
        }

        // アンカー・外部スキームはそのまま
        // 区切り文字は ~ を使用（パターンに含まれるアンカー # をリテラルとして扱うため。# 区切りだと誤認して warning になる）
        if (preg_match('~^(#|mailto:|tel:|javascript:|ftp:|data:)~i', $raw)) {
            return $href;
        }

        // 属性値のエスケープを戻し（&amp; → &）、フラグメントを分けて解析する（変換後に付け直す）
        [$decoded, $fragment] = array_pad(explode('#', str_replace('&amp;', '&', $raw), 2), 2, null);
        $fragment = $fragment === null ? '' : '#' . $fragment;
        if ($decoded === '') {
            return $href;
        }

        $query = '';
        if (preg_match('#^https?://#i', $decoded) || str_starts_with($decoded, '//')) {
            // 絶対URL：別ホストはスキップ
            $p = parse_url($decoded);
            if (($p['host'] ?? '') !== $baseHost) {
                return $href;
            }
            $path = $p['path'] ?? '/';
            $query = $p['query'] ?? '';
        } elseif (str_starts_with($decoded, '?')) {
            // クエリのみ（ページネーション等）→ 現在ページのパスに対する相対
            $path = $currentPath;
            $query = substr($decoded, 1);
        } else {
            [$p, $query] = array_pad(explode('?', $decoded, 2), 2, '');
            if (str_starts_with($p, '/')) {
                $path = $p; // ルート相対
            } else {
                // その他の相対 → 現在パスのディレクトリ基準
                $path = rtrim(str_replace('\\', '/', dirname($currentPath)), '/') . '/' . $p;
            }
        }

        if ($path === '') {
            $path = '/';
        }

        // 拡張子付き（CSS/JS/画像等）はそのまま
        if (pathinfo($path, PATHINFO_EXTENSION) !== '') {
            return $href;
        }

        // 末尾スラッシュ → index
        if (str_ends_with($path, '/')) {
            $path .= 'index';
        }

        // 日付アーカイブの月・日をゼロ埋めに正規化する。
        // baserCMS はウィジェットにより前ゼロ有無が異なる（カレンダー: /date/2026/6・/date/2026/7/2、
        // 月別/日別アーカイブ: /date/2026/07）。出力ファイルは前ゼロ形式のため、リンク側を揃える。
        $path = (string) preg_replace_callback(
            '#(/archives/date)/(\d{4})(?:/(\d{1,2}))?(?:/(\d{1,2}))?$#',
            function ($mm) {
                $out = $mm[1] . '/' . $mm[2];
                if (($mm[3] ?? '') !== '') {
                    $out .= '/' . str_pad($mm[3], 2, '0', STR_PAD_LEFT);
                }
                if (($mm[4] ?? '') !== '') {
                    $out .= '/' . str_pad($mm[4], 2, '0', STR_PAD_LEFT);
                }
                return $out;
            },
            $path
        );

        // ページネーション ?page=N（N>=2）。page=1・クエリなしは一覧本体（index等）
        if ($query !== '' && preg_match('/(?:^|&)page=(\d+)/', $query, $m) && (int) $m[1] >= 2) {
            return self::applyLinkStyle(rtrim($path, '/') . '/page-' . (int) $m[1] . '.html') . $fragment;
        }

        return self::applyLinkStyle($path . '.html') . $fragment;
    }

    /**
     * 設定 `CuStatic.linkStyle` に合わせて、出力ファイルのパスをリンク用のURLにする
     *
     * - html（既定）: そのまま（/about.html・/company/index.html）
     * - pretty: 拡張子を付けない（/about・/company/）。出力ファイルの配置は html と同じで、
     *   拡張子なしのURLで .html を返すホスティング（Cloudflare Workers Static Assets、
     *   Cloudflare Pages、Netlify 等）向け
     *
     * @param string $htmlPath 出力ファイルに対応するパス（.html 付き）
     * @return string
     */
    public static function applyLinkStyle(string $htmlPath): string
    {
        if ((Configure::read('CuStatic.linkStyle') ?? 'html') !== 'pretty') {
            return $htmlPath;
        }
        if (str_ends_with($htmlPath, '/index.html')) {
            return substr($htmlPath, 0, -strlen('index.html'));
        }
        return substr($htmlPath, 0, -strlen('.html'));
    }

    /**
     * HTML の head 内で絶対URLを持つ参照（canonical・og:url）を静的HTML向けURLへ書き換える
     *
     * canonical はフルURL（取得元ホスト）で出力されるため convertHtmlLinks() の対象外であり、
     * 拡張子なし（/about 等）のまま残ると静的サイト上では存在しないURLを指してしまう。
     * 内部リンクと同じく .html 付きのURLへ揃える（ホスト部分は保持する）。
     *
     * @param string $html
     * @param string $currentUrl 取得元ページのURL
     * @return string
     */
    public static function convertHeadUrls(string $html, string $currentUrl): string
    {
        if (trim($html) === '') {
            return $html;
        }
        $baseHost = parse_url($currentUrl, PHP_URL_HOST) ?? '';

        // <link rel="canonical" href="..."> / <meta property="og:url" content="...">（属性順は問わない）
        return (string) preg_replace_callback(
            '/<(?:link\b[^>]*\brel\s*=\s*(["\'])canonical\1|meta\b[^>]*\bproperty\s*=\s*(["\'])og:url\2)[^>]*>/i',
            function ($m) use ($baseHost) {
                return (string) preg_replace_callback(
                    '/(\s(?:href|content)\s*=\s*)(["\'])(.*?)\2/i',
                    fn($a) => $a[1] . $a[2] . self::toStaticAbsoluteUrl($a[3], $baseHost) . $a[2],
                    $m[0]
                );
            },
            $html
        );
    }

    /**
     * RSS/XML フィード内の <link>・<guid> の記事URLを静的HTML向けURLへ書き換える
     *
     * フィードの記事URLは拡張子なし（/news/archives/1 等）で出力されるため、
     * 静的サイト上で存在する .html 付きのURLへ変換する。フィードでは絶対URLが必須のため
     * ホスト部分は保持する（enclosure 等の拡張子付きURLは変換しない）。
     *
     * @param string $xml
     * @param string $currentUrl 取得元フィードのURL
     * @return string
     */
    public static function convertFeedLinks(string $xml, string $currentUrl): string
    {
        if (trim($xml) === '') {
            return $xml;
        }
        $baseHost = parse_url($currentUrl, PHP_URL_HOST) ?? '';

        return (string) preg_replace_callback(
            '#(<(link|guid)\b[^>]*>)\s*([^<]*?)\s*(</\2>)#i',
            fn($m) => $m[1] . self::toStaticAbsoluteUrl($m[3], $baseHost) . $m[4],
            $xml
        );
    }

    /**
     * 同一ホストの絶対URLを、ホストを保ったまま静的HTML向けURLへ変換する
     *
     * 末尾スラッシュのURL（ディレクトリ）は静的サイトでもそのまま解決できるため変換しない。
     * 別ホスト・相対URL・拡張子付きURLはそのまま返す。
     *
     * @param string $url
     * @param string $baseHost 取得元ホスト
     * @return string
     */
    public static function toStaticAbsoluteUrl(string $url, string $baseHost): string
    {
        $decoded = str_replace('&amp;', '&', trim($url));
        if (!preg_match('#^(https?:)?//#i', $decoded)) {
            return $url;
        }
        $p = parse_url($decoded);
        if ($p === false || ($p['host'] ?? '') !== $baseHost) {
            return $url;
        }
        $path = $p['path'] ?? '/';
        if ($path === '' || str_ends_with($path, '/') && empty($p['query'])) {
            return $url;
        }

        $converted = self::convertHref($url, $baseHost, '/');
        if ($converted === $url) {
            return $url;
        }
        $origin = (isset($p['scheme']) ? $p['scheme'] . ':' : '') . '//' . $p['host']
            . (isset($p['port']) ? ':' . $p['port'] : '');
        return $origin . $converted;
    }

    /**
     * 出力内容に含まれる取得元のURL（オリジン＋ベースパス）を公開URLへ置き換える
     *
     * canonical・RSS・OGP・JSON-LD 等のフルURLは取得元（管理側）のホストで生成されるため、
     * 静的サイトの公開URLへ書き換える。次の表記に対応する。
     *   - https://host / http://host（スキームの違いは問わない）
     *   - //host（プロトコル相対。置換後もプロトコル相対のまま）
     *   - https:\/\/host（JSON エスケープ形式）
     * ホストの直後が区切り文字（/ ? # 引用符 < > 空白 \ 等）または末尾の場合のみ置換し、
     * host.example.com.evil や host:8080 等の別オリジンを誤って置換しない。
     *
     * @param string $content
     * @param array<int, string> $fromUrls 置換元URL（取得元ベースURL・サイトURL等）
     * @param string $toUrl 置換先（公開URL）
     * @return string
     */
    public static function replaceOrigins(string $content, array $fromUrls, string $toUrl): string
    {
        $to = self::splitUrl($toUrl);
        if ($content === '' || $to === null) {
            return $content;
        }

        $targets = [];
        foreach ($fromUrls as $fromUrl) {
            $from = self::splitUrl((string) $fromUrl);
            if ($from === null || strcasecmp($from['authority'], $to['authority']) === 0) {
                continue;
            }
            $targets[strtolower($from['authority'])] = $from['authority'];
        }
        if (!$targets) {
            return $content;
        }
        // パス付き（サブディレクトリ設置）を優先して置換するため長い順に並べる
        uksort($targets, fn($a, $b) => strlen($b) <=> strlen($a));

        foreach ($targets as $authority) {
            $content = (string) preg_replace_callback(
                '~(?:(https?:)|(?<![:\w\\\\/]))(//|\\\\/\\\\/)' . preg_quote($authority, '~')
                    . '(?=[/?#"\'<>\s\\\\),;&]|$)~i',
                function ($m) use ($to) {
                    $replacement = ($m[1] !== '' ? $to['scheme'] . ':' : '') . '//' . $to['authority'];
                    // JSON エスケープ形式（\/\/）はスラッシュを同じ形式へ揃える
                    return $m[2] === '//' ? $replacement : str_replace('/', '\\/', $replacement);
                },
                $content
            );
        }
        return $content;
    }

    /**
     * 出力内容のルート相対のパスの先頭にある取得元のベースパスを、公開URLのパスへ置き換える
     *
     * サブフォルダ（/sub/）に設置した取得元をルートで公開するとき等に使う。
     * フルURLは replaceOrigins() がパスごと置き換えるが、ルート相対の /sub/… は残るため、ここで揃える。
     * 対象は次の位置にあるパスだけで、本文の文字列は置き換えない。
     *   - 属性値の先頭（href="/sub/…"・src・action・data-baseUrl="/sub" 等）
     *   - CSS の url(/sub/…)
     *   - srcset の各候補の先頭
     * ベースパスの直後が区切り文字（/ ? # 引用符 空白 ) 等）または末尾の場合のみ置換し、/subway 等は置き換えない。
     *
     * @param string $content
     * @param array<int, string> $fromPaths 取得元のベースパス（例: /sub。末尾スラッシュなし）
     * @param string $toPath 公開URLのパス（ルートなら空文字。末尾スラッシュなし）
     * @return string
     */
    public static function replaceBasePaths(string $content, array $fromPaths, string $toPath): string
    {
        $toPath = rtrim($toPath, '/');
        $paths = [];
        foreach ($fromPaths as $path) {
            $path = rtrim((string) $path, '/');
            if ($path !== '' && $path !== $toPath) {
                $paths[] = $path;
            }
        }
        if ($content === '' || !$paths) {
            return $content;
        }
        // 長いパスを先に試す（/a/b と /a の両方がある場合）
        usort($paths, fn($a, $b) => strlen($b) <=> strlen($a));
        $alt = implode('|', array_map(fn($p) => preg_quote($p, '~'), $paths));
        $boundary = '(?=[/?#"\'\s),]|$)';

        // srcset は候補ごとに置き換える（先頭の候補は属性値の先頭として下で置き換わる）
        $content = (string) preg_replace_callback(
            '~(\bsrcset\s*=\s*)(["\'])(.*?)\2~is',
            fn($m) => $m[1] . $m[2] . preg_replace('~(,\s*)(?:' . $alt . ')' . $boundary . '~', '$1' . str_replace('$', '\\$', $toPath), $m[3]) . $m[2],
            $content
        );

        return (string) preg_replace_callback(
            '~(=\s*["\']|\burl\(\s*["\']?)(?:' . $alt . ')(?=([/?#"\'\s),]|$))~i',
            function ($m) use ($toPath) {
                // ルートで公開するとき、/sub?x・/sub#x は /?x・/#x にする（?x だけだと今のページを指すため）
                if ($toPath === '' && in_array($m[2] ?? '', ['?', '#'], true)) {
                    return $m[1] . '/';
                }
                return $m[1] . $toPath;
            },
            $content
        );
    }

    /**
     * URL をスキームと「ホスト[:ポート][/パス]」（末尾スラッシュなし）に分解する
     *
     * @param string $url
     * @return array{scheme:string, authority:string}|null 解析できない場合は null
     */
    private static function splitUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        $p = parse_url($url);
        if ($p === false || empty($p['host'])) {
            return null;
        }
        return [
            'scheme' => strtolower($p['scheme']),
            'authority' => $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . rtrim($p['path'] ?? '', '/'),
        ];
    }

    /**
     * 破壊的削除に対して危険な出力先パスなら理由文字列を、安全なら null を返す
     *
     * 全件モードは出力先を丸ごと削除するため、設定ミスでアプリ本体・webroot・config 等や
     * その祖先、システム上位ディレクトリを指していると重大事故になる。
     * 出力時（Service）と保存時（Table バリデーション）の両方から同一基準で利用する。
     * 実在しないパスは（削除対象にならないため）安全扱いとし null を返す。
     * 空文字は必須バリデーションへ委ねるため null を返す。
     *
     * @param string $exportPath 判定対象の出力先パス
     * @return string|null 危険な場合は理由、安全な場合は null
     */
    public static function unsafeReason(string $exportPath): ?string
    {
        if (trim($exportPath) === '') {
            return null;
        }

        $real = realpath($exportPath);
        // 実在しない（＝そもそも削除対象にならない）場合は安全扱い
        if ($real === false) {
            return null;
        }
        $real = rtrim($real, DIRECTORY_SEPARATOR);

        // ファイルシステム直下（空・"/"）は拒否
        if ($real === '') {
            return 'ファイルシステム直下は指定できません。';
        }

        // セグメントが浅すぎるパス（例: /var, /usr, /home）は拒否
        $segments = array_values(array_filter(explode(DIRECTORY_SEPARATOR, $real), 'strlen'));
        if (count($segments) < 2) {
            return 'パスが浅すぎます。システム上位ディレクトリは指定できません。';
        }

        $root = rtrim(ROOT, DIRECTORY_SEPARATOR);

        // アプリの重要ディレクトリそのものを指している場合は拒否
        if (in_array($real, self::protectedPaths($root), true)) {
            return 'アプリケーションの重要ディレクトリ（webroot・config・plugins・vendor 等）は指定できません。';
        }

        // アプリルート自身、またはその祖先（配下にアプリ本体を含む）を指している場合は拒否
        if ($real === $root || str_starts_with($root . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR)) {
            return 'アプリ本体を含む上位ディレクトリは指定できません。';
        }

        return null;
    }

    /**
     * 保護対象（削除してはならない）ディレクトリの実パス一覧を返す
     *
     * @param string $root ROOT（末尾セパレータなし）
     * @return array<int, string>
     */
    private static function protectedPaths(string $root): array
    {
        $paths = [
            $root,
            defined('WWW_ROOT') ? WWW_ROOT : $root . DIRECTORY_SEPARATOR . 'webroot',
            defined('CONFIG') ? CONFIG : $root . DIRECTORY_SEPARATOR . 'config',
            defined('TMP') ? TMP : null,
            defined('LOGS') ? LOGS : null,
            $root . DIRECTORY_SEPARATOR . 'plugins',
            $root . DIRECTORY_SEPARATOR . 'vendor',
            $root . DIRECTORY_SEPARATOR . 'src',
            $root . DIRECTORY_SEPARATOR . 'bin',
        ];

        $result = [];
        foreach ($paths as $p) {
            if ($p) {
                $result[] = rtrim((string) $p, DIRECTORY_SEPARATOR);
            }
        }

        return $result;
    }

    /**
     * MCP（BcMcp）経由のリクエストかどうか
     *
     * MCP のツール呼び出しは管理画面（/baser/admin）を通らないため BcUtil::isAdminSystem() が false になる。
     * 差分キューに積む対象として、MCP エンドポイント（McpProxy）のリクエストを判定する。
     * OAuth 等の BcMcp の他コントローラは保存を伴わないため対象外。
     *
     * @param ServerRequest|null $request リクエスト（CLI 等では null）
     * @return bool
     */
    public static function isMcpRequest(?ServerRequest $request): bool
    {
        return $request !== null
            && $request->getParam('plugin') === 'BcMcp'
            && $request->getParam('controller') === 'McpProxy';
    }

    /**
     * サイト内URLを出力先からの相対パスへ変換する
     *
     * 末尾スラッシュはフォルダとして index.html、それ以外は .html を付ける
     * （例: '/' → 'index.html'、'/news/' → 'news/index.html'、'/about' → 'about.html'）。
     *
     * @param string $url サイト内URL
     * @return string 出力先からの相対パス
     */
    public static function urlToExportPath(string $url): string
    {
        $path = str_replace('/', DIRECTORY_SEPARATOR, ltrim($url, '/'));
        if ($path === '' || str_ends_with($path, DIRECTORY_SEPARATOR)) {
            return $path . 'index.html';
        }
        return self::pageFilePath($path);
    }

    /**
     * 固定ページ等の出力ファイル名（出力先からの相対パス）を返す
     *
     * 通常は URL に .html を付ける（'about' → 'about.html'）。
     * URL が .html で終わるページ（4系から移行したサイトに多い。例: 'manuals/etc/6.html'）は、
     *   - linkStyle が html のときは URL のままの名前にする（本文のリンク /manuals/etc/6.html がそのまま届くように）
     *   - pretty のときは .html を付ける（'6.html.html'）。拡張子なしのURLで .html を返すホスティングでは、
     *     /manuals/etc/6.html で 6.html.html が返り URL が変わらない（6.html だと /manuals/etc/6 へ転送される）
     *
     * @param string $pagePath URL のパス（出力先からの相対。末尾の / は無視する）
     * @return string
     */
    public static function pageFilePath(string $pagePath): string
    {
        $path = rtrim($pagePath, '/');
        if (str_ends_with($path, '.html') && (Configure::read('CuStatic.linkStyle') ?? 'html') !== 'pretty') {
            return $path;
        }
        return $path . '.html';
    }

    /**
     * リダイレクト先（Location ヘッダ）を、取得元と同じホストの絶対URLにする
     *
     * 別のホストへのリダイレクトは追わない（null を返す）。取得元とホスト・ポートが同じなら
     * スキームの違い（http → https）は許す。
     *
     * @param string $url 取得したURL
     * @param string $location Location ヘッダの値
     * @return string|null 次に取得するURL。追わない場合は null
     */
    public static function resolveRedirectUrl(string $url, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }
        $from = parse_url($url);
        if ($from === false || empty($from['host'])) {
            return null;
        }
        $origin = ($from['scheme'] ?? 'http') . '://' . $from['host'] . (isset($from['port']) ? ':' . $from['port'] : '');

        if (str_starts_with($location, '//')) {
            $location = ($from['scheme'] ?? 'http') . ':' . $location;
        } elseif (str_starts_with($location, '/')) {
            return $origin . $location;
        } elseif (!preg_match('#^https?://#i', $location)) {
            // 相対パスは取得元のディレクトリ基準
            $dir = rtrim(str_replace('\\', '/', dirname($from['path'] ?? '/')), '/');
            return $origin . $dir . '/' . $location;
        }

        $to = parse_url($location);
        if ($to === false || strcasecmp($to['host'] ?? '', $from['host']) !== 0 || ($to['port'] ?? null) !== ($from['port'] ?? null)) {
            return null;
        }
        return $location;
    }

}
