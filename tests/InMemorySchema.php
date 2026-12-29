<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Membangun tabel asli (lihat tests/fixtures/schema.php) di SQLite in-memory,
 * sehingga test bisa menjalankan controller sungguhan tanpa MySQL.
 */
trait InMemorySchema
{
    protected function createInMemorySchema(array $tables = []): void
    {
        config([
            'app.key' => str_repeat('a', 32),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
            'session.driver' => 'array',
            // Jangan pernah menghubungi layanan asli dari test.
            'services.fonnte.token' => null,
            'accurate.token' => '',
            'accurate.signature_key' => '',
        ]);
        DB::purge('sqlite');

        foreach (require __DIR__ . '/fixtures/schema.php' as $table => $columns) {
            if ($tables && !in_array($table, $tables, true)) {
                continue;
            }

            Schema::create($table, function ($blueprint) use ($columns) {
                foreach ($columns as $name => list($type, $nullable, $default)) {
                    $this->addColumn($blueprint, $name, $type, $nullable, $default);
                }
            });
        }
    }

    private function addColumn($blueprint, $name, $type, $nullable, $default): void
    {
        if ($type === 'id') {
            $blueprint->bigIncrements($name);
            return;
        }

        $methods = ['int' => 'bigInteger', 'datetime' => 'dateTime', 'date' => 'date', 'time' => 'time', 'text' => 'text', 'string' => 'string'];
        $column = $type === 'num' ? $blueprint->decimal($name, 20, 2) : $blueprint->{$methods[$type]}($name);

        if ($nullable) {
            $column->nullable();
        }
        if ($default === 'CURRENT_TIMESTAMP') {
            $column->default(DB::raw('CURRENT_TIMESTAMP'));
        } elseif ($default !== null) {
            $column->default($default);
        } elseif (!$nullable) {
            // MySQL non-strict (config/database.php) mengisi nilai kosong untuk kolom NOT NULL tanpa default.
            $column->default(in_array($type, ['int', 'num'], true) ? 0 : '');
        }
    }

    protected function makeUser(array $attributes = []): \App\User
    {
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Budi',
            'username' => 'budi' . uniqid(),
            'jabatan' => 'karyawan',
            'email' => uniqid() . '@example.test',
            'password' => 'x',
        ], $attributes));

        return \App\User::find($id);
    }
}
