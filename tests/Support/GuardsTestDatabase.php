<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

/**
 * Trava: os testes recriam o banco (migrate:fresh) e esvaziam o Redis. Antes de qualquer um dos dois,
 * confere para onde a configuração REALMENTE aponta. Variáveis de ambiente do container vencem as do
 * phpunit.xml, e em 19/12/2026 isso apagou o banco de desenvolvimento (D-145).
 */
trait GuardsTestDatabase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        self::refuseRealDatabases($app);

        return $app;
    }

    public static function refuseRealDatabases(Application $app): void
    {
        $config = $app->make('config');
        $connection = (string) $config->get('database.default');
        $database = (string) $config->get("database.connections.$connection.database");
        $url = (string) $config->get("database.connections.$connection.url");
        $redis = [(string) $config->get('database.redis.default.database'), (string) $config->get('database.redis.cache.database')];

        // `ane_test` e os bancos do modo paralelo (`ane_test_test_1`...).
        if ($url !== '' || preg_match('/^ane_test(_|$)/', $database) !== 1) {
            throw new RuntimeException("TESTES BLOQUEADOS: apontam para o banco `$database`".($url !== '' ? ' (DB_URL definida)' : '').', não para `ane_test`. Rodar apagaria os dados. Veja docs/TESTING.md.');
        }
        if ($redis !== ['14', '15']) {
            throw new RuntimeException('TESTES BLOQUEADOS: o Redis aponta para os bancos '.implode(' e ', $redis).', não para 14 e 15. Rodar apagaria filas e sessões. Veja docs/TESTING.md.');
        }
    }
}
