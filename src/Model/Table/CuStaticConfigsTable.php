<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Model\Table;

use ArrayObject;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use BaserCore\Model\Table\AppTable;
use Cake\Validation\Validator;

/**
 * CuStaticConfigsTable
 *
 * 静的HTML出力プラグインの設定を管理する。
 * 旧版のKV形式（cu_static_configs）をカラム型に変更。
 */
class CuStaticConfigsTable extends AppTable
{

    /**
     * initialize
     *
     * @param array $config
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cu_static_configs');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * バリデーション設定
     *
     * @param Validator $validator
     * @return Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('export_path', 'create')
            ->notEmptyString('export_path', '出力先フォルダを入力してください。')
            // 全件モードは出力先を丸ごと削除するため、アプリ本体・webroot 等の
            // 重要ディレクトリやその祖先を保存段階で弾く（出力時の検証と同一基準）。
            ->add('export_path', 'safePath', [
                'rule' => function ($value) {
                    return \CuStatic\Utility\CuStaticUtil::unsafeReason((string)$value) ?? true;
                },
            ]);

        // CakePHP 標準の url ルールは http://localhost 等の TLD なしホストを
        // 不正と判定するため使わない。URL として必要な
        // 「http(s) スキーム + ホスト」の構造のみを検証する。
        $validUrl = function ($value) {
            $parts = parse_url((string)$value);
            return !empty($parts['scheme'])
                && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
                && !empty($parts['host']);
        };

        $validator
            ->allowEmptyString('base_url')
            ->add('base_url', 'validUrl', [
                'rule' => $validUrl,
                'message' => 'URLの形式が正しくありません。',
            ]);

        $validator
            ->allowEmptyString('public_url')
            ->add('public_url', 'validUrl', [
                'rule' => $validUrl,
                'message' => 'URLの形式が正しくありません。',
            ]);

        return $validator;
    }

    /**
     * 設定を1件取得する（常に1レコードのみ）
     *
     * @return \Cake\Datasource\EntityInterface|null
     */
    public function getConfig()
    {
        return $this->find()->first();
    }

    /**
     * 保存前に target_config を JSON 文字列へ正規化する
     *
     * @param EventInterface $event
     * @param ArrayObject $data
     * @param ArrayObject $options
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (!$data->offsetExists('target_config')) {
            return;
        }
        if (!is_array($data['target_config'])) {
            return;
        }
        $data['target_config'] = $data['target_config']
            ? json_encode($data['target_config'], JSON_UNESCAPED_UNICODE)
            : '{}';
    }

    /**
     * 進捗を更新する
     *
     * @param int $id レコードID
     * @param int $progress 現在の進捗
     * @param int $progressMax 進捗最大値
     * @return bool
     */
    public function updateProgress(int $id, int $progress, int $progressMax): bool
    {
        $fields = ['progress' => $progress, 'progress_max' => $progressMax];
        // 進捗を書くたびに、最後に進んだ日時（止まったかの判定に使う）も更新する
        if ($this->hasLockOwnerColumns()) {
            $fields['heartbeat'] = new \Cake\I18n\DateTime();
        }
        return (bool) $this->updateAll($fields, ['id' => $id]);
    }

    /**
     * 実行フラグを設定する
     *
     * 開始時（$status=true）は開始時刻を記録し完了時刻をクリアする。
     * あわせて、実行しているプロセスのID・ホスト名・最後に進んだ日時を記録する。
     * 終了時（$status=false）は完了時刻を記録し、プロセスのIDとホスト名を消す。
     *
     * @param int $id レコードID
     * @param bool $status 実行中フラグ
     * @return bool
     */
    public function updateStatus(int $id, bool $status): bool
    {
        $now = new \Cake\I18n\DateTime();
        $fields = ['status' => $status];
        if ($status) {
            $fields['started'] = $now;
            $fields['finished'] = null;
        } else {
            $fields['finished'] = $now;
        }
        // 列を足すマイグレーションを流す前でも書き出しが止まらないよう、列があるときだけ書く
        if ($this->hasLockOwnerColumns()) {
            $fields['pid'] = $status ? getmypid() : null;
            $fields['hostname'] = $status ? (string) gethostname() : null;
            $fields['heartbeat'] = $status ? $now : null;
        }

        return (bool) $this->updateAll($fields, ['id' => $id]);
    }

    /**
     * 止まったかの判定に使う列（pid・hostname・heartbeat）があるかどうか
     *
     * @return bool
     */
    public function hasLockOwnerColumns(): bool
    {
        try {
            $schema = $this->getSchema();
            return $schema->hasColumn('pid') && $schema->hasColumn('hostname') && $schema->hasColumn('heartbeat');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 全件出力をやり直すための列（full_result・full_attempts）があるかどうか
     *
     * @return bool
     */
    public function hasFullResultColumns(): bool
    {
        try {
            $schema = $this->getSchema();
            return $schema->hasColumn('full_result') && $schema->hasColumn('full_attempts');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 最後の全件出力の結果を記録する
     *
     * 列を足すマイグレーションを流す前は何もしない（書き出しは止めない）。
     *
     * @param int $id レコードID
     * @param string $result running / success / error
     * @param int|null $attempts 自動でやり直した回数（null のときは変えない）
     * @return bool
     */
    public function updateFullResult(int $id, string $result, ?int $attempts = null): bool
    {
        if (!$this->hasFullResultColumns()) {
            return false;
        }
        $fields = ['full_result' => $result];
        if ($attempts !== null) {
            $fields['full_attempts'] = $attempts;
        }
        return (bool) $this->updateAll($fields, ['id' => $id]);
    }

    /**
     * 自動でやり直した回数を記録する
     *
     * @param int $id レコードID
     * @param int $attempts 回数
     * @return bool
     */
    public function updateFullAttempts(int $id, int $attempts): bool
    {
        if (!$this->hasFullResultColumns()) {
            return false;
        }
        return (bool) $this->updateAll(['full_attempts' => $attempts], ['id' => $id]);
    }

    /**
     * 書き出しが実行中かどうか
     *
     * 実行中フラグ（status）が立っていても、次のときは止まっている（stale）とみなし、実行中ではないと判定する。
     *
     * - 書き出しを始めたプロセスが、同じサーバの上にもう無いとき（すぐに判定できる）
     * - 最後に進んでから `CuStatic.staleAfter` 秒たち、かつ開始から `CuStatic.lockTimeout` 秒を超えたとき
     *
     * 進み続けている書き出しは、開始から lockTimeout を超えても実行中として扱う（長い全件出力を二重に動かさない）。
     * プロセスを確かめられないとき（別のサーバで動いている・posix 拡張が無い・列が無い）は、時間だけで判定する。
     * CLI の書き出しと管理画面の実行ボタンで同じ基準を使うため、判定はここにまとめる。
     *
     * @param object $config cu_static_configs のエンティティ
     * @param int|null $now 判定の基準時刻（省略時は現在時刻）
     * @return bool
     */
    public function isRunning(object $config, ?int $now = null): bool
    {
        if (empty($config->status)) {
            return false;
        }
        if ($this->getProcessState($config) === 'dead') {
            return false;
        }
        $now = $now ?? time();
        $lockTimeout = (int) (Configure::read('CuStatic.lockTimeout') ?? 3600);
        $startedTs = !empty($config->started) ? $config->started->getTimestamp() : 0;
        if ($startedTs && ($now - $startedTs) < $lockTimeout) {
            return true;
        }
        $staleAfter = (int) (Configure::read('CuStatic.staleAfter') ?? 600);
        $heartbeatTs = !empty($config->heartbeat) ? $config->heartbeat->getTimestamp() : 0;
        return $staleAfter > 0 && $heartbeatTs && ($now - $heartbeatTs) < $staleAfter;
    }

    /**
     * 書き出しを始めたプロセスが、まだ動いているかどうか
     *
     * 同じサーバ（ホスト名が同じ）で、posix 拡張があるときだけ確かめる。
     * 別のユーザーのプロセスで確かめる権限が無いとき（EPERM）は、動いているとみなす。
     *
     * @param object $config cu_static_configs のエンティティ
     * @return string alive（動いている）/ dead（もう無い）/ unknown（確かめられない）
     */
    public function getProcessState(object $config): string
    {
        $pid = (int) ($config->pid ?? 0);
        $hostname = (string) ($config->hostname ?? '');
        if ($pid <= 0 || $hostname === '' || $hostname !== (string) gethostname()) {
            return 'unknown';
        }
        if (!function_exists('posix_kill')) {
            return 'unknown';
        }
        if (posix_kill($pid, 0)) {
            return 'alive';
        }
        // ESRCH（3）：そのプロセスは無い。EPERM（1）などは、あるが確かめられない
        return posix_get_last_error() === 3 ? 'dead' : 'alive';
    }

    /**
     * 実行中フラグが立ったまま止まっているかどうか（stale）
     *
     * @param object $config cu_static_configs のエンティティ
     * @param int|null $now 判定の基準時刻（省略時は現在時刻）
     * @return bool
     */
    public function isStale(object $config, ?int $now = null): bool
    {
        return !empty($config->status) && !$this->isRunning($config, $now);
    }

    /**
     * 差分出力の代わりに、全件出力をやり直すかどうか
     *
     * 最後の全件出力が途中で終わったまま（強制終了・エラー）なら、差分出力の代わりに全件出力をやり直す。
     * CLI（CuStaticService::export()）と管理画面の表示で共通に使う。
     *
     * @param object $config cu_static_configs のエンティティ
     * @return string resume（やり直す）/ gaveup（上限に達した。この回で知らせる）/ stopped（上限に達して知らせ済み）/ none（やり直さない）
     */
    public function decideResumeFull(object $config): string
    {
        if (!(Configure::read('CuStatic.resumeInterruptedFull') ?? true)) {
            return 'none';
        }
        if (!in_array($config->full_result ?? null, ['running', 'error'], true)) {
            return 'none';
        }
        $max = (int) (Configure::read('CuStatic.resumeFullMaxRuns') ?? 3);
        $attempts = (int) ($config->full_attempts ?? 0);
        if ($max > 0 && $attempts >= $max) {
            return $attempts === $max ? 'gaveup' : 'stopped';
        }
        return 'resume';
    }

}
