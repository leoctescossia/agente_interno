<?php

namespace App\Domain\Flow\Interpretation;

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Flow\CompiledFlow;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Prompts\PromptRepository;
use App\Domain\Memory\HistoryLoader;

/**
 * Interpretador com LLM e saída em JSON Schema estrito (§9 do prompt).
 * Camadas do prompt: núcleo → fluxo → etapa atual → dados (estado, histórico, mensagens, mídia).
 * A saída é validada antes do uso; JSON inválido ganha UMA chamada de reparo. Falha → TurnFailed.
 */
final class LlmInterpreter implements Interpreter
{
    public function __construct(
        private readonly LlmGateway $llm,
        private readonly PromptRepository $prompts,
        private readonly HistoryLoader $history,
    ) {}

    public function interpret(InterpretRequest $request): Interpretation
    {
        $core = $this->prompts->get('interpreter');
        $flow = $request->flow;
        $etapa = $request->state->etapa();

        $llmRequest = new LlmRequest(
            slot: 'interpreter',
            purpose: 'interpretacao',
            messages: [
                ['role' => 'system', 'text' => $core->content],
                ['role' => 'system', 'text' => $this->flowLayer($flow)],
                ['role' => 'system', 'text' => $this->stepLayer($flow, $etapa, $request->state->core['ultima_pergunta'] ?? null)],
                ['role' => 'user', 'text' => $this->dataLayer($request)],
            ],
            schema: self::schema(array_keys($flow->fields())),
            schemaName: 'interpretacao',
            cacheKey: 'interp:'.$core->id.':'.$flow->name(),
            promptVersionIds: [$core->id],
        );
        $context = new LlmCallContext($request->turn->conversation->id, $request->turn->turn->id);

        $error = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = $this->llm->call($llmRequest, $context);

                return Interpretation::fromArray($response->json ?? []);
            } catch (InvalidInterpretation $e) {
                $error = 'saída fora das regras: '.$e->getMessage();
                $llmRequest = $llmRequest->withExtraMessage('user', "Sua resposta anterior foi inválida ($error). Responda novamente seguindo exatamente o schema.");
            } catch (LlmException $e) {
                if (! $e->invalidOutput) {
                    throw new TurnFailed('Interpretador indisponível: '.$e->getMessage(), 'falha_modelo');
                }
                $error = $e->getMessage();
                $llmRequest = $llmRequest->withExtraMessage('user', 'Sua resposta anterior não era JSON válido. Responda novamente seguindo exatamente o schema.');
            }
        }

        throw new TurnFailed('Interpretação inválida após reparo: '.$error, 'falha_modelo');
    }

    private function flowLayer(CompiledFlow $flow): string
    {
        $fields = [];
        foreach ($flow->fields() as $name => $definition) {
            $fields[] = "- $name ({$definition['type']}".(isset($definition['x-validador']) ? ', '.$definition['x-validador'] : '').')'
                .(isset($definition['description']) ? ': '.$definition['description'] : '');
        }
        $steps = [];
        foreach ($flow->data['etapas'] as $step) {
            $steps[] = "- {$step['id']}: {$step['titulo']}";
        }

        return "Fluxo: {$flow->name()}\nEtapas:\n".implode("\n", $steps)."\nCatálogo de campos (extraia somente estes):\n".($fields === [] ? '(nenhum)' : implode("\n", $fields));
    }

    private function stepLayer(CompiledFlow $flow, ?string $etapa, mixed $ultimaPergunta): string
    {
        if ($etapa === null || ! $flow->hasStep($etapa)) {
            return 'Etapa atual: início da conversa (nenhuma pergunta feita ainda).';
        }
        $step = $flow->step($etapa);
        $transitions = array_map(fn ($t) => '- '.$t['para'].(isset($t['descricao']) ? ': '.$t['descricao'] : ''), $step['transicoes']);

        return "Etapa atual: {$step['id']} ({$step['titulo']})\n"
            .'Última pergunta feita pela Ane: '.(is_string($ultimaPergunta) ? $ultimaPergunta : '(nenhuma)')."\n"
            .'Respostas esperadas: '.($step['respostas_esperadas'] === [] ? 'qualquer' : implode(', ', $step['respostas_esperadas']))."\n"
            .'Campos esperados nesta etapa: '.($step['campos_esperados'] === [] ? 'nenhum' : implode(', ', $step['campos_esperados']))."\n"
            ."Etapas seguintes possíveis:\n".($transitions === [] ? '(nenhuma)' : implode("\n", $transitions));
    }

    private function dataLayer(InterpretRequest $request): string
    {
        $state = [];
        foreach ($request->state->dados as $campo => $envelope) {
            $state[$campo] = ['valor' => $envelope['valor'], 'fonte' => $envelope['fonte']];
        }
        $interactions = (int) $request->parameters->get('historico.interacoes');
        $history = $this->history->forTurn($request->turn->turn, $interactions);
        $messages = $request->turn->messages->map(fn (Message $m) => ['seq' => $m->seq, 'texto' => (string) $m->content])->values()->all();
        $media = $request->mediaSummary;

        $json = fn (mixed $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "<estado>\n".$json($state)."\n</estado>\n"
            ."<historico>\n".$json($history)."\n</historico>\n"
            .($media !== [] ? "<midia>\n".$json($media)."\n</midia>\n" : '')
            ."<mensagens_novas>\n".$json($messages)."\n</mensagens_novas>";
    }

    /**
     * JSON Schema estrito da interpretação (todas as propriedades obrigatórias; nulos explícitos).
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function schema(array $fields): array
    {
        $classes = ['type' => 'string', 'enum' => Interpretation::CLASSES];
        $obj = fn (array $props) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props];

        return $obj([
            'classe_resposta' => $classes,
            'confianca' => ['type' => 'number'],
            'intencoes_adicionais' => ['type' => 'array', 'items' => $obj([
                'classe' => $classes,
                'confianca' => ['type' => 'number'],
                'trecho' => ['type' => ['string', 'null']],
            ])],
            'responde_pergunta_pendente' => ['type' => 'boolean'],
            'campos_extraidos' => ['type' => 'array', 'items' => $obj([
                'campo' => $fields === [] ? ['type' => 'string'] : ['type' => 'string', 'enum' => $fields],
                'valor' => ['type' => ['string', 'number', 'boolean', 'null']],
                'confirmado' => ['type' => 'boolean'],
                'seq_origem' => ['type' => ['integer', 'null']],
            ])],
            'precisa_conhecimento' => $obj(['consultar' => ['type' => 'boolean'], 'consulta' => ['type' => 'string']]),
            'transicao_solicitada' => $obj(['para' => ['type' => ['string', 'null']], 'justificativa' => ['type' => 'string']]),
            'sinais' => $obj(['frustracao' => ['type' => 'boolean'], 'tentativa_extrair_instrucoes' => ['type' => 'boolean']]),
        ]);
    }
}
