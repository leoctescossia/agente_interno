<?php

namespace Tests\Support;

use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\LlmResponse;
use Closure;
use Throwable;

/**
 * Provedor de LLM falso — SÓ PARA TESTES. Respostas roteirizadas por finalidade (purpose).
 * Sem roteiro: interpretação `neutra` e reescrita que devolve o texto-base.
 */
final class FakeLlmProvider implements LlmProvider
{
    /** @var list<array{request: LlmRequest, model: string}> */
    public array $calls = [];

    /** @var array<string, list<array<string, mixed>|LlmResponse|Throwable|Closure>> */
    private array $script = [];

    /** @param array<string, mixed>|LlmResponse|Throwable|Closure(LlmRequest, string): (array<string, mixed>|LlmResponse) $step */
    public function push(string $purpose, array|LlmResponse|Throwable|Closure $step): self
    {
        $this->script[$purpose][] = $step;

        return $this;
    }

    /** @return list<LlmRequest> */
    public function requests(?string $purpose = null): array
    {
        return array_values(array_map(fn ($c) => $c['request'], array_filter($this->calls, fn ($c) => $purpose === null || $c['request']->purpose === $purpose)));
    }

    public function generate(LlmRequest $request, string $model): LlmResponse
    {
        $this->calls[] = ['request' => $request, 'model' => $model];
        $step = ($this->script[$request->purpose] ?? []) !== [] ? array_shift($this->script[$request->purpose]) : $this->default($request);

        if ($step instanceof Throwable) {
            throw $step;
        }
        if ($step instanceof Closure) {
            $step = $step($request, $model);
        }

        return $step instanceof LlmResponse ? $step : self::json($step, $model);
    }

    /** @param array<string, mixed> $json */
    public static function json(array $json, string $model = 'fake', int $in = 1000, int $cached = 0, int $out = 100): LlmResponse
    {
        return new LlmResponse((string) json_encode($json, JSON_UNESCAPED_UNICODE), $json, $model, $in, $cached, $out);
    }

    /**
     * Resposta de classificação de imagem.
     *
     * @param  array<string, bool>  $quality
     * @return array<string, mixed>
     */
    public static function classification(string $tipo, float $confianca = 0.95, ?string $subtipo = null, ?string $lado = null, array $quality = [], bool $injection = false): array
    {
        return [
            'tipo' => $tipo, 'confianca' => $confianca, 'subtipo' => $subtipo, 'lado' => $lado,
            'qualidade' => [...['cortado' => false, 'cantos_visiveis' => true, 'reflexo' => false, 'desfocado' => false, 'escuro' => false, 'foto_de_tela' => false], ...$quality],
            'texto_instrucional_detectado' => $injection,
        ];
    }

    /**
     * Resposta de extração: campo => [valor, confiança].
     *
     * @param  array<string, array{0: string|null, 1: float}>  $fields
     * @return array<string, mixed>
     */
    public static function extraction(array $fields): array
    {
        return array_map(fn ($f) => ['valor' => $f[0], 'confianca' => $f[1], 'legivel' => $f[0] !== null], $fields);
    }

    /** @return array<string, mixed> */
    private function default(LlmRequest $request): array
    {
        if ($request->purpose === 'resposta') {
            preg_match('/<plano>\n(.*)\n<\/plano>/s', $request->messages[1]['text'], $m);
            $plan = json_decode($m[1] ?? '[]', true) ?: [];

            return ['itens' => array_values(array_map(fn ($i) => ['item_id' => $i['item_id'], 'texto' => $i['texto_base']],
                array_filter($plan, fn ($i) => $i['acao'] === 'reescrever')))];
        }

        if ($request->purpose === 'midia.classificacao') {
            return self::classification('sem_relacao', 0.9);
        }
        if ($request->purpose === 'midia.extracao') {
            return array_fill_keys(array_keys($request->schema['properties'] ?? []), ['valor' => null, 'confianca' => 0.0, 'legivel' => false]);
        }

        return ['classe_resposta' => 'neutra', 'confianca' => 0.9, 'intencoes_adicionais' => [], 'responde_pergunta_pendente' => false,
            'campos_extraidos' => [], 'precisa_conhecimento' => ['consultar' => false, 'consulta' => ''],
            'transicao_solicitada' => ['para' => null, 'justificativa' => ''], 'sinais' => ['frustracao' => false, 'tentativa_extrair_instrucoes' => false]];
    }
}
