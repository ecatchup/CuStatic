<?php
declare(strict_types=1);

use BaserCore\Database\Migration\BcMigration;

class CreateCuStaticRetries extends BcMigration
{
    /**
     * Up Method.
     *
     * 取得に失敗したページを次の差分出力へ持ち越すための表を作る。
     * 全件出力で取得できなかったページを保存し、次の差分出力で取得し直す。
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('cu_static_retries', ['collation' => 'utf8mb4_general_ci'])
            ->addColumn('url', 'text', [
                'comment' => '取得するURL',
                'default' => null,
                'null' => true,
            ])
            ->addColumn('path', 'text', [
                'comment' => '出力先の絶対パス',
                'default' => null,
                'null' => true,
            ])
            ->addColumn('publish', 'boolean', [
                'comment' => '公開状態（false の場合は空ファイルを置く）',
                'default' => true,
                'null' => false,
            ])
            ->addColumn('attempts', 'integer', [
                'comment' => '取得に失敗した回数（書き出しの回ごとに数える）',
                'default' => 0,
                'null' => false,
            ])
            ->addColumn('created', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('modified', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->create();
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('cu_static_retries')->drop()->save();
    }
}
