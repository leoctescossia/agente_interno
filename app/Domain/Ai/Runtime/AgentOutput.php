<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\Graph;
use Illuminate\Support\Str;

/** Saída de um agente, já conferida com o contrato (docs/AGENTES.md §6). */
final readonly class AgentOutput
{
    public const RESPOND = 'responder';

    public const TRANSFER = 'transferir';

    public const FINISH = 'concluir';

    /**
     * @param  list<string>  $mensagens
     * @param  list<array{campo: string, valor: string, confirmado: bool}>  $dados
     */
    public function __construct(
        public string $etapa,
        public string $motivoEtapa,
        public string $acao,
        public ?string $transferirPara,
        public string $resumo,
        public array $mensagens,
        public array $dados,
        public string $notas,
        public ?float $confianca,
    ) {}

    /**
     * @param  array<string, mixed>  $json
     * @param  list<string>  $transferTargets  chaves dos agentes para quem pode passar a vez
     * @return self|string a saída ou a explicação do que está errado (para o agente corrigir)
     */
    public static function parse(array $json, Graph $graph, array $transferTargets): self|string
    {
        $received = is_string($json['etapa'] ?? null) ? $json['etapa'] : '';
        // "Concluído" ou "Grupo A" são a mesma etapa que `concluido` e `grupo_a`.
        $etapa = in_array($received, $graph->stageKeys(), true) ? $received : Str::slug($received, '_');
        if (! in_array($etapa, $graph->stageKeys(), true)) {
            return '`etapa` precisa ser uma de: '.implode(', ', $graph->stageKeys()).'. Recebido: '
                .($received === '' ? '(vazio)' : '"'.Str::limit($received, 60).'"').'.';
        }

        $acao = $json['acao'] ?? null;
        $allowed = [self::RESPOND, self::FINISH, ...($transferTargets !== [] ? [self::TRANSFER] : [])];
        if (! is_string($acao) || ! in_array($acao, $allowed, true)) {
            return '`acao` precisa ser uma de: '.implode(', ', $allowed).'.';
        }

        $mensagens = [];
        foreach ((array) ($json['mensagens'] ?? []) as $message) {
            if (is_string($message) && trim($message) !== '') {
                $mensagens[] = trim($message);
            }
        }
        if ($acao !== self::TRANSFER && $mensagens === []) {
            return "Com `acao` = $acao, escreva ao menos uma mensagem para o cliente em `mensagens`.";
        }

        $target = $json['transferir_para'] ?? null;
        if ($acao === self::TRANSFER) {
            if (! is_string($target) || ! in_array($target, $transferTargets, true)) {
                return '`transferir_para` precisa ser um de: '.implode(', ', $transferTargets).'.';
            }
        } else {
            $target = null;
        }

        $dados = [];
        foreach ((array) ($json['dados'] ?? []) as $item) {
            if (is_array($item) && is_string($item['campo'] ?? null) && $graph->field($item['campo']) !== null && is_scalar($item['valor'] ?? null)) {
                $dados[] = ['campo' => $item['campo'], 'valor' => (string) $item['valor'], 'confirmado' => (bool) ($item['confirmado_pelo_cliente'] ?? false)];
            }
        }

        $confianca = is_numeric($json['confianca'] ?? null) ? max(0.0, min(1.0, (float) $json['confianca'])) : null;

        return new self(
            $etapa,
            mb_substr((string) ($json['motivo_etapa'] ?? ''), 0, 500),
            $acao,
            $target,
            mb_substr((string) ($json['resumo_para_proximo'] ?? ''), 0, 4000),
            $mensagens,
            $dados,
            mb_substr((string) ($json['notas'] ?? ''), 0, 2000),
            $confianca,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'etapa' => $this->etapa,
            'motivo_etapa' => $this->motivoEtapa,
            'acao' => $this->acao,
            'transferir_para' => $this->transferirPara,
            'resumo_para_proximo' => $this->resumo,
            'mensagens' => $this->mensagens,
            'dados' => $this->dados,
            'notas' => $this->notas,
            'confianca' => $this->confianca,
        ];
    }
}
