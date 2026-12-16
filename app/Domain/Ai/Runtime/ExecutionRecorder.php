<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionEvent;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Events\ExecutionUpdated;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Grava a execução (passos e linha do tempo) e transmite ao vivo (docs/AGENTES.md §9).
 *
 * É observabilidade, como `llm_calls`: grava na hora, fora da transação do turno, mesmo que o
 * turno seja depois descartado. Os deltas de texto e raciocínio só vão ao vivo (agrupados); o texto
 * completo fica no passo. Falha na transmissão nunca derruba a execução.
 */
final class ExecutionRecorder
{
    private const DELTA_FLUSH_MS = 200;

    private Execution $execution;

    private int $eventSeq = 0;

    private int $stepSeq = 0;

    private bool $live;

    /** @var array<string, array{type: string, text: string, at: float}> */
    private array $deltas = [];

    private float $startedAt;

    /** @param array<string, mixed> $attributes */
    public function start(array $attributes, bool $live = true): Execution
    {
        $this->live = $live;
        $this->startedAt = microtime(true);
        $this->execution = Execution::create([...$attributes, 'status' => Execution::RUNNING, 'started_at' => now()]);
        $this->event('execution.started', ['conversation_id' => $this->execution->conversation_id, 'dry_run' => $this->execution->dry_run]);

        return $this->execution;
    }

    public function execution(): Execution
    {
        return $this->execution;
    }

    /** @param array<string, mixed> $attributes */
    public function startStep(array $attributes): ExecutionStep
    {
        $step = ExecutionStep::create([
            ...$attributes,
            'execution_id' => $this->execution->id,
            'seq' => ++$this->stepSeq,
            'status' => 'running',
            'started_at' => now(),
        ]);
        $this->event('node.started', [
            'step_id' => $step->id, 'node_id' => $step->node_id, 'node_type' => $step->node_type, 'kind' => $step->kind, 'agent_id' => $step->agent_id,
        ]);

        return $step;
    }

    /** @param array<string, mixed> $attributes */
    public function finishStep(ExecutionStep $step, array $attributes): void
    {
        $this->flushDeltas(force: true);
        $step->fill([...$attributes, 'finished_at' => now()]);
        $step->status = $attributes['status'] ?? 'ok';
        $step->cost_micros = (int) $step->getAttribute('cost_micros');
        $step->latency_ms = (int) $step->getAttribute('latency_ms');
        $step->input_tokens = (int) $step->getAttribute('input_tokens');
        $step->output_tokens = (int) $step->getAttribute('output_tokens');
        $step->save();
        $this->execution->forceFill([
            'steps' => (int) $this->execution->getAttribute('steps') + 1,
            'cost_micros' => (int) $this->execution->getAttribute('cost_micros') + $step->cost_micros,
        ])->save();
        $this->event('node.finished', [
            'step_id' => $step->id,
            'node_id' => $step->node_id,
            'status' => $step->status,
            'cost_micros' => $step->cost_micros,
            'latency_ms' => $step->latency_ms,
            'error' => $step->error,
        ]);
    }

    /** Texto parcial (raciocínio ou resposta) de um passo: só ao vivo, agrupado. */
    public function delta(ExecutionStep $step, string $type, string $text): void
    {
        if (! $this->live || $text === '') {
            return;
        }
        $key = $step->id.'|'.$type;
        $this->deltas[$key] ??= ['type' => $type, 'text' => '', 'at' => microtime(true)];
        $this->deltas[$key]['text'] .= $text;
        $this->flushDeltas();
    }

    /** @param array<string, mixed> $payload */
    public function event(string $type, array $payload): void
    {
        try {
            ExecutionEvent::create(['execution_id' => $this->execution->id, 'seq' => ++$this->eventSeq, 'type' => $type, 'payload' => $payload]);
        } catch (Throwable $e) {
            Log::warning('execucao.evento_nao_gravado', ['tipo' => $type, 'erro' => $e->getMessage()]);
        }
        $this->broadcast($type, $payload, $this->eventSeq);
    }

    /** @param array<string, mixed> $attributes */
    public function finish(string $status, array $attributes = []): void
    {
        $this->flushDeltas(force: true);
        $this->execution->fill([
            ...$attributes,
            'status' => $status,
            'finished_at' => now(),
            'duration_ms' => (int) ((microtime(true) - $this->startedAt) * 1000),
        ])->save();
        $this->event('execution.finished', [
            'status' => $status,
            'etapa' => $this->execution->etapa,
            'cost_micros' => $this->execution->cost_micros,
            'duration_ms' => $this->execution->duration_ms,
            'error' => $this->execution->error,
        ]);
    }

    private function flushDeltas(bool $force = false): void
    {
        $now = microtime(true);
        foreach ($this->deltas as $key => $delta) {
            if ($force || ($now - $delta['at']) * 1000 >= self::DELTA_FLUSH_MS || mb_strlen($delta['text']) >= 400) {
                $this->broadcast($delta['type'], ['step_id' => explode('|', $key)[0], 'text' => $delta['text']], null);
                unset($this->deltas[$key]);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function broadcast(string $type, array $payload, ?int $seq): void
    {
        if (! $this->live) {
            return;
        }
        try {
            event(new ExecutionUpdated($this->execution->tenant_id, $this->execution->id, $type, $payload, $seq));
        } catch (Throwable $e) {
            // Sem tempo real até o fim desta execução: o que foi gravado continua visível no painel.
            $this->live = false;
            Log::warning('execucao.transmissao_falhou', ['execution_id' => $this->execution->id, 'erro' => $e->getMessage()]);
        }
    }
}
