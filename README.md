CuStatic（静的HTML出力）プラグイン
==========

CuStatic は、baserCMS で作成した Web サイト内のページを **静的な HTML ファイルとして書き出す** baserCMS5 用プラグインです。

固定ページ・フォルダ・ブログ（記事一覧／記事詳細／カテゴリ別／タグ別／日付別／著者別／RSS）を HTML として出力し、あわせて CSS・JS・画像などの静的アセット（テーマ・プラグインの `webroot` を含む）も出力先へコピーします。

## 動作環境

- baserCMS 5.x
- PHP 8.1 以上 / CakePHP 5
- `ext-pcntl`（任意）: 並列書き出しに使用。**Linux / macOS のみ**（Windows 非対応）で、CLI の `php.ini` で有効化が必要です。無い環境では自動的にシリアル実行にフォールバックします。

## インストール

1. 管理画面から、またはFTPで `plugins`フォルダにプラグインをアップロードします。（`plugins/CuStatic`）
2. 管理システムの「プラグイン管理」から **CuStatic** をインストール（有効化）します。
3. 「オプション設定」画面で出力先フォルダなどを設定し、保存します。

## 使い方（管理画面）

管理画面メニュー「コンテンツ」内に「静的HTML出力」が追加されます。

### オプション設定

`/baser/admin/cu-static/cu_statics/config`

| 項目 | 説明 |
|------|------|
| 出力先（必須） | HTML の書き出し先フォルダの絶対パス。**全件出力時は出力先フォルダ内を一旦削除してから出力**します。 |
| ベースURL | HTML 取得元のベースURL。空の場合はサイト設定（`BcEnv`）の URL を使用します。 |
| 公開URL | 静的サイトを配信するURL（例: `https://www.example.com`）。設定すると、出力 HTML・RSS 内の取得元（管理側）の絶対URL（canonical・RSS の記事リンク・OGP 等）を公開URLへ書き換えます。アドオン（静的メールフォーム等）の許可オリジンの既定値にもなります。 |
| rsyncコマンド | 表示のみ。`setting_customize.php` の `CuStatic.rsyncCommand` に登録したコマンドを表示します（未設定なら PHP でコピー）。 |
| 出力対象 | サイト × コンテンツ種別（フォルダ／固定ページ／ブログの各種一覧・詳細）のチェックボックス。 |

### 静的HTML出力

`/baser/admin/cu-static/cu_statics/index`

「静的HTML出力」ボタンで書き出しをバックグラウンド実行します。
進捗バーと最新ログをリアルタイム表示（ポーリング）し、開始/終了時刻・経過時間の表示とログファイルのダウンロードもできます。

## 出力対象

- 固定ページ / フォルダ（インデックス）
- ブログ: 記事一覧（＋ページネーション）・RSS・カテゴリ別・タグ別・日付別（年／月／日）・著者別・記事詳細
- 静的アセット: `webroot` 直下の `css/js/img/files`、および対象サイトのテーマ・プラグインの `webroot`（URL `/{アンダースコア名}/` に対応。例: テーマ `BcThemeSample` → `bc_theme_sample/`）

### 出力時のURL変換

- 内部リンク（`<a href>`）は静的ファイルのパス（`/about` → `/about.html`、`/news/` → `/news/index.html`）へ変換します。
- canonical・`og:url`・RSS の `<link>` / `<guid>` の記事URLは、絶対URLのまま `.html` 付きのURLへ変換します（末尾 `/` のURLはそのまま）。
- 「公開URL」を設定すると、取得元のURL（ベースURL・サイトURL）を公開URLへ置き換えます。`https://` / `http://`・プロトコル相対（`//host`）・JSON エスケープ（`https:\/\/host`）の表記に対応します。
- 取得元と公開URLでパスが違うとき（サブフォルダ `/sub/` に設置したサイトをルートで公開するなど）は、ルート相対のリンク・画像などのパス（`/sub/about.html` → `/about.html`）も置き換えます。

※ 動的なコンテンツ（メールフォーム、サイト内検索など）には非対応です。
必要な場合は外部サービスで対応してください。

## ログ

書き出しログは `logs/cu_static.log` に出力されます。並列実行時はどのワーカーの出力かを判別できるよう、各行にプロセスID（`[pid:12345]`）を付与します。

## 設定のカスタマイズ

`config/setting_customize.php.default` を `config/setting_customize.php` にコピーすると、既定値を上書きできます（`.gitignore` 対象のためコミットされません）。

| キー | 既定値 | 説明 |
|------|--------|------|
| `CuStatic.defaultWorkers` | `4` | 既定の並列ワーカー数 |
| `CuStatic.cronEnabled` | `false` | 差分書き出し（CRON）機能の有効化フラグ |
| `CuStatic.types` | `Page` / `ContentFolder` / `BlogContent` / `CustomContent` / `ContentLink` | 書き出し対象のコンテンツ種別。`ContentLink`（コンテンツリンク）は、動的サイトが返すリンク先へ移動するページを固定ページと同じ名前で書き出す（出力対象の「固定ページ」の設定に従う） |
| `CuStatic.plugins` | `BaserCore` / `BcBlog` / `BcBurgerEditor` / `BcCustomContent` / `BcFront` | `webroot` コピー対象のプラグイン（無効・未導入のものはスキップ） |
| `CuStatic.httpMaxAttempts` | `3` | HTML取得の最大試行回数（5xx・接続エラー時にリトライ。1でリトライなし） |
| `CuStatic.preflightCheck` | `true` | 書き出しの前に、書き出し元のサイト（トップページ）に届くかを確かめる。届かなければ出力先を空にしたり差分キューを処理したりせずに中断する（終了コード 1）。差分出力では処理する差分があるときだけ確かめる |
| `CuStatic.abortAfterConsecutiveFailures` | `20` | 取得の失敗がこの件数続いたら、Web サーバ等が止まっているとみなして残りの書き出しを中断する（並列出力ではワーカーごと。0 で中断しない） |
| `CuStatic.retryFailedPages` | `1` | 取得に失敗したページを、その回の最後に取得し直す回数（0 で取得し直さない）。取得し直す前に書き出し元のサイトに届くかを確かめ、届かなければ取得し直さない |
| `CuStatic.retryWait` | `30` | 取得し直すまでに待つ秒数 |
| `CuStatic.retryMaxRuns` | `5` | 取得し直しても取得できなかったページを次の差分出力へ持ち越し、失敗がこの回数続いたら取り直しをやめる（0 で持ち越さない） |
| `CuStatic.skipCommandsOnFailure` | `true` | 取得に失敗したページがある回は、書き出し後コマンドを実行しない（欠けたサイトをデプロイ・公開しないため） |
| `CuStatic.chunkSize` | `1000` | ブログ投稿集計時のチャンク件数（大量投稿時のメモリ抑制） |
| `CuStatic.rsyncCommand` | `''`（PHP でコピー） | アセット（css・js・img・files・プラグインの webroot）のコピーに使う rsync コマンド（例: `rsync -a --delete`）。すべてのコピーに同じ指定が効くので、`files` の一部だけを除外するときはルート固定（`--exclude=/basercms/`）で書く。管理画面からは登録できない |
| `CuStatic.exportEmptyArchives` | `[]` | 記事が 0 件でも一覧（1ページ目）を書き出すアーカイブの種類（`category`・`tag`・`author`）。動的サイトでは記事の無いカテゴリ・タグ・著者も「記事がありません」の一覧が開くため、テーマで記事の有無に関係なく並べている場合は指定するとリンク切れにならない（例 `['category', 'tag']`）。タグは全タグ、著者は利用できるユーザー全員が対象。日付別は対象外（記事の無い日付が決まらないため） |
| `CuStatic.copyRootFiles` | `true` | 全件出力で、webroot 直下のファイル・フォルダ（favicon・robots.txt・ads.txt・PDF 等）も出力先へコピーする。css・js・img・files、プラグインのアセット（シンボリックリンク・有効なプラグイン名のフォルダ）、PHP のファイル、`.` で始まるもの（`.htaccess` 等）、`web.config` はコピーしない |
| `CuStatic.rootExclude` | `[]` | webroot 直下でコピーしないものの名前（例: `['sitemap.xml']`） |
| `CuStatic.lockTimeout` | `3600` | 実行ロックの有効期限（秒）。開始からこの秒数を超え、`staleAfter` の間進んでいない実行中フラグは stale として次回実行が奪取。始めたプロセスが同じサーバにもう無ければ待たずに奪取。管理画面の実行ボタンも同じ基準で、止まっている書き出しを再実行できる |
| `CuStatic.staleAfter` | `600` | 書き出しが進んでいないとみなすまでの秒数。この内に進んでいれば、lockTimeout を超えても実行中として扱う（0 で lockTimeout だけで判定） |
| `CuStatic.resumeInterruptedFull` | `true` | 最後の全件出力が途中で終わったまま（強制終了・エラー）なら、次の差分出力が代わりに全件出力をやり直す |
| `CuStatic.resumeFullMaxRuns` | `3` | 全件出力を自動でやり直す回数の上限。書き出し元に届かず中断した回は数えない（0 で上限なし） |
| `CuStatic.statusRetryAttempts` | `3` | 書き出しを終えて実行中の状態を戻すとき、DB へ書けなければつなぎ直して試す回数。それでも戻せなければ、止まった書き出しとして次の回が引き継ぐ |
| `CuStatic.statusRetryWait` | `5` | 上の試し直しの間隔（秒） |
| `CuStatic.stagingPath` | `''` | 全件出力を作る作業用のフォルダ（例: `TMP . 'cu_static_build'`）。指定すると、ここに作ってから出力先へ同期する（変わったファイルを写し、無くなったファイルを消す）。書いている間や途中で落ちたときも、公開中の中身は前のまま残る。作業用のフォルダの分だけディスクが要る。空なら出力先に直接作る |
| `CuStatic.linkStyle` | `html` | 内部リンク・canonical・RSS のURLの書き方。`html` は `/about.html`・`/company/index.html`、`pretty` は `/about`・`/company/`（ページ送りは `/news/index/page-2`）。出力ファイルの配置は同じ。Cloudflare Workers Static Assets・Pages など、拡張子なしのURLで `.html` を返すホスティングでは `pretty` にすると公開URLを動的サイトと同じに保てる |
| `CuStatic.redirects` | `[]` | 全件出力で、出力先に書き出すリダイレクト（`元のURL => 先のURL`、301）。Cloudflare Workers Static Assets・Pages、Netlify の `_redirects` の形式（1行に「元 先 301」）で書く。`.htaccess` の Redirect・RewriteRule のうち URL が決まっているものを写す。空なら書き出さない。アドオンは `CuStatic.afterExport` で同じファイルに行を足せる |
| `CuStatic.redirectsFile` | `_redirects` | リダイレクトの一覧のファイル名（出力先の直下） |
| `CuStatic.rewritePublicUrl` | `true` | 公開URL設定時に、出力内容の取得元URLを公開URLへ書き換えるか |
| `CuStatic.afterExportCommands` | `[]` | 書き出し完了後に実行するコマンド（CDN キャッシュ削除・デプロイ等）。詳細は [応用機能](docs/advanced.md#書き出し後コマンド) |
| `CuStatic.afterExportCommandTimeout` | `300` | 書き出し後コマンドの既定タイムアウト（秒） |
| `CuStatic.notifyCommands` | `[]` | 書き出しがうまくいかなかったとき・復旧したときに実行するコマンド（Slack への送信等）。詳細は [応用機能](docs/advanced.md#うまくいかなかったときの通知) |
| `CuStatic.notifyEmails` | `[]` | 書き出しがうまくいかなかったとき・復旧したときに知らせるメールアドレス（空なら送らない） |
| `CuStatic.notifyInterval` | `3600` | 同じ結果が続く間は、この秒数に1回だけ知らせる |
| `CuStatic.phpBinary` | `null`（自動検出） | バックグラウンド実行に使う CLI PHP バイナリのパス。PATH 上の `php` が別バージョン（OS 標準の古い PHP 等）のサーバでは明示的に指定する（例: `/opt/remi/php85/root/bin/php`） |

## Thanks
- [http://basercms.net](http://basercms.net/)
- [http://wiki.basercms.net/](http://wiki.basercms.net/)
- [http://cakephp.jp](http://cakephp.jp)

## License
Lincensed under the MIT lincense since version 2.0
