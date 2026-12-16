<?php
declare(strict_types=1);
/**
 * CuStatic Plugin
 *
 * @copyright   Copyright (c) catchup (https://catchup.co.jp/)
 * @license     MIT License
 */

namespace CuStatic\Model\Table;

use BaserCore\Model\Table\AppTable;

/**
 * CuStaticRetriesTable
 *
 * 取得に失敗したページを、次の差分出力へ持ち越すための表。
 * 全件出力で取得できなかったページを保存し、次の差分出力で取得し直す。
 * 失敗が続いたページは、設定 `CuStatic.retryMaxRuns` の回数で取り直しをやめる。
 */
class CuStaticRetriesTable extends AppTable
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
        $this->setTable('cu_static_retries');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * 取得し直すページを、書き出しのジョブの形で返す
     *
     * 出力先が今の設定と違うページ（出力先を変えた前の分）は返さない。
     *
     * @param string $exportPath 出力先（末尾に区切り文字あり）
     * @return array<string, array{url: string, path: string, publish: bool}> 出力先パス => ジョブ
     */
    public function findJobs(string $exportPath): array
    {
        $jobs = [];
        foreach ($this->find()->orderBy(['id' => 'ASC'])->all() as $row) {
            $path = (string) $row->path;
            $url = (string) $row->url;
            if ($path === '' || $url === '' || !str_starts_with($path, $exportPath)) {
                continue;
            }
            $jobs[$path] = [
                'url' => $url,
                'path' => $path,
                'publish' => (bool) $row->publish,
            ];
        }
        return $jobs;
    }

    /**
     * 書き出しの結果を記録する
     *
     * - 対象のページのうち、取得できたものは表から消す
     * - 取得に失敗したものは、失敗の回数を1つ増やして残す（無ければ足す）
     * - 失敗の回数が $maxRuns に達したものは、取り直しをやめて表から消す
     * - 全件出力（$full = true）では、対象に含まれないページ（消えたページなど）も表から消す
     *
     * @param array $jobs この回に記録の対象とするジョブ（全件出力は全ジョブ、差分出力は持ち越したジョブ）
     * @param array<int, string> $failedPaths この回に取得に失敗したページの出力先パス
     * @param int $maxRuns 失敗がこの回数に達したら取り直しをやめる
     * @param bool $full 全件出力の結果かどうか
     * @return array<int, string> 取り直しをやめたページの出力先パス
     */
    public function record(array $jobs, array $failedPaths, int $maxRuns, bool $full): array
    {
        $tracked = [];
        foreach ($jobs as $job) {
            $tracked[(string) $job['path']] = $job;
        }
        $failed = array_flip($failedPaths);

        // 今ある行を整理する（取得できたページ・全件出力の対象外になったページ・重複を消す）
        $rows = [];
        foreach ($this->find()->all() as $row) {
            $path = (string) $row->path;
            $isTracked = isset($tracked[$path]);
            if (isset($rows[$path]) || ($isTracked && !isset($failed[$path])) || (!$isTracked && $full)) {
                $this->delete($row);
                continue;
            }
            $rows[$path] = $row;
        }

        // 失敗したページの回数を数える
        $givenUp = [];
        foreach ($tracked as $path => $job) {
            if (!isset($failed[$path])) {
                continue;
            }
            $row = $rows[$path] ?? $this->newEmptyEntity();
            $row->url = (string) $job['url'];
            $row->path = $path;
            $row->publish = (bool) ($job['publish'] ?? true);
            $row->attempts = (int) $row->attempts + 1;
            if ($row->attempts >= $maxRuns) {
                if (!$row->isNew()) {
                    $this->delete($row);
                }
                $givenUp[] = $path;
                continue;
            }
            $this->saveOrFail($row);
        }
        return $givenUp;
    }

}
