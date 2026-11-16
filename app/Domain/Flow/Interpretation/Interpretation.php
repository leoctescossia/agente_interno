<?php

namespace App\Domain\Flow\Interpretation;

/**
 * Saída do interpretador (LLM), JÁ VALIDADA. O motor de fluxo só confia nela depois da validação:
 * classes conhecidas, confiança em [0,1], campos como lista.
 */
final readonly class Interpretation
{
    public const CLASSES = ['afirmativa', 'negativa', 'neutra', 'duvida', 'objecao', 'dado_fornecido', 'correcao', 'fora_de_contexto', 'pedido_humano'];

    public const DOUBT_CLASSES = ['duvida', 'objecao', 'fora_de_contexto'];

    /**
     * @param  list<array{classe: string, confianca: float, trecho?: string|null}>  $intencoesAdicionais
     * @param  list<array{campo: string, valor: mixed, confirmado: bool, seq_origem?: int|null}>  $camposExtraidos
     * @param  array<string, bool>  $sinais
     */
    public function __construct(
        public string $classe,
        public float $confianca,
        public array $intencoesAdicionais = [],
        public bool $respondePerguntaPendente = false,
        public array $camposExtraidos = [],
        public ?string $consultaConhecimento = null,
        public ?string $transicaoSolicitada = null,
        public array $sinais = [],
    ) {
        if (! in_array($classe, self::CLASSES, true)) {
            throw new InvalidInterpretation("Classe desconhecida: $classe");
        }
        if ($confianca < 0 || $confianca > 1) {
            throw new InvalidInterpretation('Confiança fora de [0,1].');
        }
        foreach ($intencoesAdicionais as $intent) {
            if (! in_array($intent['classe'], self::CLASSES, true)) {
                throw new InvalidInterpretation("Classe adicional desconhecida: {$intent['classe']}");
            }
        }
    }

    /**
     * Constrói a partir do JSON do interpretador (schema do §9 do prompt, estendido em RESPOSTAS_E_ANALISES §A.3).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! isset($data['classe_resposta'], $data['confianca'])) {
            throw new InvalidInterpretation('classe_resposta e confianca são obrigatórios.');
        }

        $campos = [];
        foreach ((array) ($data['campos_extraidos'] ?? []) as $campo) {
            if (! is_array($campo) || ! isset($campo['campo']) || ! is_string($campo['campo'])) {
                throw new InvalidInterpretation('campos_extraidos malformado.');
            }
            $campos[] = [
                'campo' => $campo['campo'],
                'valor' => $campo['valor'] ?? null,
                'confirmado' => (bool) ($campo['confirmado'] ?? false),
                'seq_origem' => isset($campo['seq_origem']) ? (int) $campo['seq_origem'] : null,
            ];
        }

        $intencoes = [];
        foreach ((array) ($data['intencoes_adicionais'] ?? []) as $intent) {
            if (! is_array($intent) || ! isset($intent['classe'])) {
                throw new InvalidInterpretation('intencoes_adicionais malformado.');
            }
            $intencoes[] = ['classe' => (string) $intent['classe'], 'confianca' => (float) ($intent['confianca'] ?? 0), 'trecho' => $intent['trecho'] ?? null];
        }

        $consulta = $data['precisa_conhecimento']['consulta'] ?? null;
        $para = $data['transicao_solicitada']['para'] ?? null;

        return new self(
            (string) $data['classe_resposta'],
            (float) $data['confianca'],
            $intencoes,
            (bool) ($data['responde_pergunta_pendente'] ?? false),
            $campos,
            is_string($consulta) && $consulta !== '' ? $consulta : null,
            is_string($para) && $para !== '' ? $para : null,
            array_map(fn ($v) => (bool) $v, (array) ($data['sinais'] ?? [])),
        );
    }

    public function hasAdditional(string ...$classes): bool
    {
        foreach ($this->intencoesAdicionais as $intent) {
            if (in_array($intent['classe'], $classes, true)) {
                return true;
            }
        }

        return false;
    }

    public function isCorrection(): bool
    {
        return $this->classe === 'correcao' || $this->hasAdditional('correcao');
    }

    /** Trecho da dúvida adicional, se houver (para a consulta ao conhecimento). */
    public function additionalDoubt(): ?string
    {
        foreach ($this->intencoesAdicionais as $intent) {
            if (in_array($intent['classe'], ['duvida', 'objecao'], true)) {
                return $intent['trecho'] ?? null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'classe_resposta' => $this->classe,
            'confianca' => $this->confianca,
            'intencoes_adicionais' => $this->intencoesAdicionais,
            'responde_pergunta_pendente' => $this->respondePerguntaPendente,
            'campos_extraidos' => $this->camposExtraidos,
            'precisa_conhecimento' => ['consultar' => $this->consultaConhecimento !== null, 'consulta' => $this->consultaConhecimento ?? ''],
            'transicao_solicitada' => ['para' => $this->transicaoSolicitada ?? ''],
            'sinais' => $this->sinais,
        ];
    }
}
