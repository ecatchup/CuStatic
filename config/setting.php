<?php
/**
 * CuStatic Plugin setting
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

use Cake\Utility\Hash;

$config = [
    'CuStatic' => [
        // 出力対象のコンテンツ種別
        'types' => [
            'Page',
            'ContentFolder',
            'BlogContent',
            'CustomContent',
            // コンテンツリンク（リンク先へ移動するページ）。書き出し対象の「固定ページ」の設定に従う
            'ContentLink',
        ],
        // 出力対象のプラグイン（webroot コピー対象）
        // BaserCore はフッターの baser.power.gif（/baser_core/img/）、
        // BcBurgerEditor は本文ブロックの CSS・JS（/bc_burger_editor/）を公開ページが読むため含める。
        // 無効・未導入のプラグインは webroot が見つからずスキップされる
        'plugins' => [
            'BaserCore',
            'BcBlog',
            'BcBurgerEditor',
            'BcCustomContent',
            'BcFront',
        ],
        // デフォルト並列ワーカー数
        'defaultWorkers' => 4,
        // バックグラウンド実行に使う CLI PHP バイナリのパス。
        // null の場合は自動検出（PHP_BINARY → PHP_BINDIR/php → PATH 上の php）。
        // PATH 上の php が別バージョン（OS 標準の古い PHP 等）の環境では、
        // setting_customize.php で明示的に指定する（例: '/opt/remi/php85/root/bin/php'）
        'phpBinary' => null,
        // HTML取得の最大試行回数（5xx・接続エラー時にリトライ。1でリトライなし）
        'httpMaxAttempts' => 3,
        // 書き出しの前に、書き出し元のサイト（トップページ）に届くかを確かめるか。
        // 届かない場合は、出力先を空にしたり差分キューを処理したりせずに中断する（終了コード 1）。
        // 差分出力では、処理する差分があるときだけ確かめる
        'preflightCheck' => true,
        // 取得の失敗がこの件数続いたら、Web サーバ等が止まっているとみなして残りの書き出しを中断する（0 で中断しない）。
        // 並列出力ではワーカーごとに数える
        'abortAfterConsecutiveFailures' => 20,
        // 取得に失敗したページを、その回の最後に取得し直す回数（0 で取得し直さない）。
        // 取得し直す前に書き出し元のサイトに届くかを確かめ、届かなければ取得し直さない
        'retryFailedPages' => 1,
        // 取得し直すまでに待つ秒数（Web サーバの再起動などが終わるのを待つ）
        'retryWait' => 30,
        // 取得し直しても取得できなかったページを、次の差分出力へ持ち越して取得し直す。
        // 失敗がこの回数続いたページは、取り直しをやめてログに残す（0 で持ち越さない）。
        // 差分キューから書き出したページは、失敗するとキューが残るため、この数え方の対象外
        'retryMaxRuns' => 5,
        // 書き出しがうまくいかなかったとき・復旧したときに実行するコマンド（書き出し後コマンドと同じ形。詳細は docs/advanced.md）。
        // 環境変数 CU_STATIC_RESULT（failed / error / stale / recovered）・CU_STATIC_MESSAGE・CU_STATIC_FAILED_COUNT を渡す
        'notifyCommands' => [],
        // 書き出しがうまくいかなかったとき・復旧したときに知らせるメールアドレス（配列。空なら送らない）。
        // サイト基本設定のメールの設定で送る。DB やメールサーバが止まっていると送れないため、notifyCommands との併用を勧める
        'notifyEmails' => [],
        // 同じ結果が続く間は、この秒数に1回だけ知らせる（毎分の差分出力で知らせ続けないため）
        'notifyInterval' => 3600,
        // 取得に失敗したページがある回は、書き出し後コマンド（afterExportCommands）を実行しない。
        // 欠けたサイトをデプロイ・公開しないため
        'skipCommandsOnFailure' => true,
        // ブログ投稿集計時のチャンク件数（大量投稿時のメモリ抑制。1件ずつ全件ロードしない）
        'chunkSize' => 1000,
        // CRON による差分出力を使用するか
        // true の場合: 管理画面に「定期実行出力（CRON）設定」が表示され、
        // コンテンツ更新時に差分キューが蓄積されます。
        'cronEnabled' => false,
        // 差分出力時にアップロードファイル（webroot/files 配下）を増分同期するか。
        // アイキャッチ等の新規アップロード画像を差分出力でも静的サイトへ反映する。
        // 同一サイズ・更新日時のファイルはスキップされる（rsyncCommand 設定時は rsync に委譲）
        'diffSyncFiles' => true,
        // アセット（css・js・img・files・プラグインの webroot）のコピーに使う rsync コマンド。
        // 空の場合は PHP でコピーする。コピー元・コピー先はこの後ろに付けて実行する（例: 'rsync -a --delete'）。
        // 管理画面からは登録できない（任意のコマンドを実行できる経路を作らないため。書き出し後コマンドと同じ）
        'rsyncCommand' => '',
        // 記事が 0 件でも一覧（1ページ目）を書き出すアーカイブの種類（category・tag・author）。
        // 動的サイトでは、記事の無いカテゴリ・タグ・著者も「記事がありません」の一覧が開くため、
        // テーマで記事の有無に関係なく並べている場合は指定するとリンク切れにならない（例: ['category', 'tag']）。
        // タグは全タグ、著者は利用できるユーザー全員が対象になる。日付別は、記事の無い日付が決まらないので対象外
        'exportEmptyArchives' => [],
        // 全件出力で、webroot 直下のファイル・フォルダ（favicon・robots.txt・ads.txt・PDF 等）も出力先へコピーするか。
        // css・js・img・files（上でコピーするもの）、プラグインのアセット（シンボリックリンク・
        // 有効なプラグイン名のフォルダ）、PHP のファイル、. で始まるもの（.htaccess 等）、web.config はコピーしない
        'copyRootFiles' => true,
        // webroot 直下でコピーしないもの（名前で指定。例: ['sitemap.xml', 'old_pdf']）
        'rootExclude' => [],
        // 差分出力で変更があったときに常に再生成するURL。
        // テーマ側でブログ記事一覧等を埋め込んでいるページ（トップ等）は差分キューに載らないため、
        // ここに指定して一緒に再生成する（例: ['/']）
        'diffExtraUrls' => [],
        // 全件出力で、出力先に書き出すリダイレクトの一覧（元のURL => 先のURL。301）。
        // Cloudflare Workers Static Assets・Pages、Netlify の _redirects の形式（1行に「元 先 301」）で書く。
        // .htaccess の Redirect / RewriteRule のうち、URL が決まっているものを写す（例: ['/old/' => '/new/']）。
        // 空なら書き出さない。アドオンは CuStatic.afterExport で同じファイルに行を足せる
        'redirects' => [],
        // リダイレクトの一覧のファイル名（出力先の直下）
        'redirectsFile' => '_redirects',
        // 内部リンク・canonical・RSS のURLの書き方。出力ファイルの配置はどちらも同じ。
        // html: /about.html・/company/index.html（拡張子なしのURLを解決できない Apache 等）
        // pretty: /about・/company/（Cloudflare Workers Static Assets・Pages 等、
        //         拡張子なしのURLで .html を返すホスティング向け。公開URLを動的サイトと同じに保てる）
        'linkStyle' => 'html',
        // 実行ロックの有効期限（秒）。実行中(status=1)でも開始からこの秒数を超え、
        // かつ staleAfter 秒進んでいなければ、異常終了で取り残された stale ロックとみなし、次回実行が奪取して再開します。
        // 書き出しを始めたプロセスが同じサーバの上にもう無いときは、この秒数を待たずに奪取します。
        // 管理画面の実行ボタンも同じ基準で、止まっている書き出しを再実行できます。
        'lockTimeout' => 3600,
        // 書き出しが進んでいないとみなすまでの秒数。進捗を書くたびに最後に進んだ日時を更新し、
        // 開始から lockTimeout を超えても、この秒数の内に進んでいれば実行中として扱います（長い全件出力を二重に動かさない）。
        'staleAfter' => 600,
        // 最後の全件出力が途中で終わったまま（強制終了・エラー）なら、差分出力の代わりに全件出力をやり直す。
        // 書き出し元に届かない間は、出力先を空にする前に中断するため、メンテナンス明けに自動で戻ります。
        'resumeInterruptedFull' => true,
        // 自動でやり直す回数の上限。超えたら知らせて、やり直しをやめます（全件出力が最後まで終われば数え直す。0 で上限なし）。
        // 書き出し元に届かず中断した回は数えません。
        'resumeFullMaxRuns' => 3,
        // 書き出しを終えて実行中の状態を戻すとき、DB へ書けなければ、つなぎ直して試す回数と間隔（秒）。
        // それでも戻せなければ、止まった書き出しとして次の回が引き継ぎます。
        'statusRetryAttempts' => 3,
        'statusRetryWait' => 5,
        // 全件出力を作る作業用のフォルダ（例: TMP . 'cu_static_build'）。指定すると、全件出力をここに作ってから
        // 出力先へ同期します（中身が変わったファイルを写し、無くなったファイルを消す）。書いている間や途中で落ちたときも、
        // 公開中の中身は前のまま残ります。作業用のフォルダの分だけディスクが要ります。空なら出力先に直接作ります。
        // 出力先と同じ・出力先の中・出力先を含むフォルダは指定できません。
        'stagingPath' => '',
        // アップロードファイルURLの乱数クエリ（?123456789）を除去する。
        // BcUploadHelper がレンダリングごとに '?' . rand() を付与するため、
        // 除去しないと内容が同じでも毎回HTMLが変わり、git/rsync の差分ノイズになる。
        'normalizeUploadQuery' => true,
        // ブログコメントの投稿フォームを静的HTMLから除去する。
        // CSRFトークン・captcha はセッション前提のため静的サイトでは送信できず、
        // かつレンダリングごとに値が変わり差分ノイズになる（コメント一覧の表示は残る）。
        'removeBlogCommentForm' => true,
    ],
    'BcApp' => [
        'adminNavigation' => [
            'Contents' => [
                'CuStatics' => [
                    'title' => '静的HTML出力',
                    'type' => 'cu_static',
                    'icon' => 'bca-icon--file',
                    'menus' => [
                        'CuStatics' => [
                            'title' => '静的HTML出力',
                            'url' => [
                                'prefix' => 'Admin',
                                'plugin' => 'CuStatic',
                                'controller' => 'CuStatics',
                                'action' => 'index',
                            ],
                        ],
                        'CuStaticConfigs' => [
                            'title' => 'オプション設定',
                            'url' => [
                                'prefix' => 'Admin',
                                'plugin' => 'CuStatic',
                                'controller' => 'CuStatics',
                                'action' => 'config',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];

if (file_exists(__DIR__ . DS . 'setting_customize.php')) {
    $customize_config = [];
    include __DIR__ . DS . 'setting_customize.php';
    $config = Hash::merge($config, $customize_config);
}

return $config;
