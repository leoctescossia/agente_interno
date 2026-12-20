<?php

namespace Tests\Concurrency;

use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\GuardsTestDatabase;

/**
 * Concorrência real: processos PHP separados (tests/Concurrency/worker.php) disputando o mesmo banco
 * e o mesmo Redis. Sem transação por teste (os filhos precisam ver os dados): tabelas truncadas depois.
 */
abstract class ConcurrencyTestCase extends BaseTestCase
{
    use DatabaseTruncation;
    use GuardsTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('default')->flushdb();
        Redis::connection('cache')->flushdb();
    }

    /** @return array{tenant: Tenant, client: ApiClient} */
    protected function makeClient(): array
    {
        $tenant = Tenant::create(['slug' => 'c-'.Str::lower(Str::random(8)), 'name' => 'Concorrência']);

        return ['tenant' => $tenant, 'client' => app(ApiKeys::class)->issue($tenant, 'chamador', null)['client']];
    }

    /**
     * Roda os comandos em paralelo, todos largando no mesmo instante, e devolve a saída JSON de cada um.
     *
     * @param  list<list<string>>  $commands  argumentos do worker
     * @return list<array<string, mixed>>
     */
    protected function parallel(array $commands): array
    {
        $env = [...getenv(), 'ANE_BARRIER' => (string) (microtime(true) + 2.0)];
        $processes = [];
        foreach ($commands as $args) {
            $cmd = [PHP_BINARY, base_path('tests/Concurrency/worker.php'), ...$args];
            $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            if (! is_resource($process)) {
                throw new RuntimeException('falha ao iniciar processo');
            }
            $processes[] = [$process, $pipes];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($process);
            $decoded = json_decode($out, true);
            if (! is_array($decoded)) {
                throw new RuntimeException("saída inválida do worker: $out $err");
            }
            $results[] = $decoded;
        }

        return $results;
    }
}
