<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection as Base;

/**
 * Di PHP 8.3 transaksi SQLite selalu dimulai sebagai pembaca, lalu gagal "database is locked" begitu dua kasir menulis bersamaan.
 * Tulisan kosong di awal membuat transaksi langsung memegang kunci tulis, jadi yang lain menunggu giliran dan tidak gagal.
 */
class SqliteConnection extends Base
{
    protected function executeBeginTransactionStatement()
    {
        parent::executeBeginTransactionStatement();
        if (PHP_VERSION_ID < 80400) {
            try {
                $this->getPdo()->exec('UPDATE migrations SET batch = batch WHERE id = -1');
            } catch (\PDOException $e) {
                if (! str_contains($e->getMessage(), 'no such table')) {
                    $this->getPdo()->rollBack();
                    throw $e;
                }
            }
        }
    }
}
