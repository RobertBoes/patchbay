<?php

namespace RobertBoes\Patchbay\Concerns;

/**
 * Databases limit how many values one statement may bind: 65,535 for MySQL and
 * PostgreSQL, which seven columns reach at some 9,000 rows. A server holding
 * more applications than that would never record a sample.
 */
trait InsertsInChunks
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function insertInChunks(array $rows): void
    {
        foreach (array_chunk($rows, 1000) as $chunk) {
            $this->model::query()->insert($chunk);
        }
    }
}
