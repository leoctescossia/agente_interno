<?php

namespace App\Domain\Knowledge\Tools;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Opis\JsonSchema\Validator;
use Throwable;

/**
 * Executa ferramentas: valida a entrada, aplica o limite por turno (`ferramentas.max_por_turno`),
 * usa cache enquanto a revisão dos dados não muda e registra TODA chamada em tool_calls.
 * Falha de ferramenta nunca derruba o turno: devolve ToolResult(ok: false).
 */
final class ToolRunner
{
    public function __construct(private readonly ToolRegistry $registry, private readonly TenantContext $tenants) {}

    /** @param array<string, mixed> $input */
    public function run(string $name, array $input, ToolContext $context): ToolResult
    {
        $started = hrtime(true);
        $tool = $this->registry->get($name);
        if ($tool === null) {
            return $this->record($name, $input, $context, $started, new ToolResult(false, error: 'ferramenta_desconhecida'), 'error');
        }

        if ($context->calls >= (int) $context->params->get('ferramentas.max_por_turno')) {
            return $this->record($name, $input, $context, $started, new ToolResult(false, error: 'limite_por_turno'), 'limit');
        }
        $context->calls++;

        $validation = (new Validator)->validate(json_decode((string) json_encode($input ?: new \stdClass)), json_decode((string) json_encode($tool->inputSchema())));
        if (! $validation->isValid()) {
            return $this->record($name, $input, $context, $started, new ToolResult(false, error: 'entrada_invalida'), 'error');
        }

        $key = null;
        try {
            $key = 'ane:tool:'.$this->tenants->id().':'.$name.':'.hash('xxh128', (string) json_encode($input)).':'.$tool->cacheRevision();
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $this->record($name, $input, $context, $started, new ToolResult(true, $cached, cacheHit: true), 'ok');
            }
        } catch (Throwable $e) {
            Log::debug('ferramenta.cache_indisponivel', ['erro' => $e->getMessage()]);
        }

        try {
            $output = $tool->handle($input, $context);
        } catch (Throwable $e) {
            Log::warning('ferramenta.falhou', ['ferramenta' => $name, 'erro' => $e->getMessage()]);

            return $this->record($name, $input, $context, $started, new ToolResult(false, error: mb_substr($e->getMessage(), 0, 500)), 'error');
        }

        try {
            if ($key !== null) {
                Cache::put($key, $output, now()->addHour());
            }
        } catch (Throwable) {
        }

        return $this->record($name, $input, $context, $started, new ToolResult(true, $output), 'ok');
    }

    /** @param array<string, mixed> $input */
    private function record(string $name, array $input, ToolContext $context, int|float $started, ToolResult $result, string $status): ToolResult
    {
        ToolCall::create([
            'conversation_id' => $context->conversationId,
            'turn_id' => $context->turnId,
            'tool' => $name,
            'input' => $input,
            'output' => $result->ok ? $result->output : null,
            'cache_hit' => $result->cacheHit,
            'status' => $status,
            'error' => $result->error,
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);

        return $result;
    }
}
