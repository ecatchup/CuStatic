<?php
declare(strict_types=1);

use BaserCore\Database\Migration\BcMigration;

class AddLockOwnerToCuStaticConfigs extends BcMigration
{
    /**
     * Up Method.
     *
     * 書き出しが止まったかを、開始からの時間だけでなく、実行しているプロセスと
     * 最後に進んだ時刻で判定するための列を追加する。
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('cu_static_configs')
            ->addColumn('pid', 'integer', [
                'comment' => '書き出しを実行しているプロセスのID',
                'default' => null,
                'limit' => null,
                'null' => true,
            ])
            ->addColumn('hostname', 'string', [
                'comment' => '書き出しを実行しているサーバのホスト名',
                'default' => null,
                'limit' => 255,
                'null' => true,
            ])
            ->addColumn('heartbeat', 'datetime', [
                'comment' => '書き出しが最後に進んだ日時',
                'default' => null,
                'limit' => null,
                'null' => true,
            ])
            ->update();
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('cu_static_configs')
            ->removeColumn('pid')
            ->removeColumn('hostname')
            ->removeColumn('heartbeat')
            ->update();
    }
}
