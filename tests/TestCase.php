<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Red de seguridad: los tests solo corren contra SQLite en memoria o contra
        // una base de test explícita (MariaDB, nombre terminado en _test). Nunca contra la base real.
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        $isSqlite = $connection === 'sqlite' && $database === ':memory:';
        $isMariaDbTest = $connection === 'mysql' && substr($database, -5) === '_test';

        if (! $isSqlite && ! $isMariaDbTest) {
            throw new RuntimeException('Los tests solo pueden correr contra la base de test (sqlite :memory: o una base *_test).');
        }

        if ($isMariaDbTest) {
            // Cada test arma su propio esquema, como con SQLite :memory:: partir de una base vacía.
            Schema::dropAllTables();
        }
    }
}
