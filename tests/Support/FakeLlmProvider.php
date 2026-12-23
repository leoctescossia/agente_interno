<?php

namespace Tests\Support;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\EmbeddingResponse;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\LlmResponse;
use App\Domain\Llm\TranscriptionResponse;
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

    /** @var list<array{texts: list<string>, model: string}> */
    public array $embeddings = [];

    public ?Throwable $embedFailure = null;

    /**
     * Embeddings determinísticos: "saco de palavras" com hash, normalizado. Textos com palavras
     * em comum ficam próximos (similaridade de cosseno), o que basta para testar a busca.
     */
    public function embed(array $texts, string $model, int $dimensions): EmbeddingResponse
    {
        $this->embeddings[] = ['texts' => $texts, 'model' => $model];
        if ($this->embedFailure !== null) {
            throw $this->embedFailure;
        }

        $vectors = [];
        foreach ($texts as $text) {
            $vector = array_fill(0, $dimensions, 0.0);
            $ascii = strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text));
            foreach (preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if (strlen($word) > 2) {
                    $vector[crc32($word) % $dimensions] += 1.0;
                }
            }
            $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector))) ?: 1.0;
            $vectors[] = array_map(fn ($v) => $v / $norm, $vector);
        }

        return new EmbeddingResponse($vectors, $model, array_sum(array_map(fn ($t) => (int) ceil(strlen($t) / 4), $texts)));
    }

    /** Próximas transcrições (texto ou falha); sem roteiro, "ok". @var list<string|Throwable> */
    public array $transcripts = [];

    /** @var list<string> nomes dos áudios recebidos */
    public array $audios = [];

    public function transcribe(string $audio, string $filename, string $model, ?ProviderConnection $connection = null): TranscriptionResponse
    {
        $this->audios[] = $filename;
        $next = array_shift($this->transcripts) ?? 'ok';
        if ($next instanceof Throwable) {
            throw $next;
        }

        return new TranscriptionResponse($next, $model, 20.0);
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

            // reescrita devolve o texto-base; resposta com base usa o primeiro trecho e o cita
            return ['itens' => array_values(array_map(fn ($i) => $i['acao'] === 'responder_com_base'
                ? ['item_id' => $i['item_id'], 'texto' => 'Segundo nossa base: '.mb_substr(explode("\n\n", $i['trechos'][0]['texto'], 2)[1] ?? $i['trechos'][0]['texto'], 0, 200), 'fontes' => [$i['trechos'][0]['id']]]
                : ['item_id' => $i['item_id'], 'texto' => $i['texto_base'], 'fontes' => []],
                array_filter($plan, fn ($i) => in_array($i['acao'], ['reescrever', 'responder_com_base'], true))))];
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
