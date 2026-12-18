<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Media\DocumentImpediments;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Fonte;

/**
 * Guarda determinística de impedimentos documentais. O modelo interpreta e redige; aqui o backend
 * garante que:
 *  - um impedimento lido de uma fatura (baixa renda/desconto social, energia injetada, créditos de
 *    geração) nunca seja apagado por uma negativa do cliente nem avance para oferta/passagem de vez;
 *  - os campos de impedimento com fonte `documento` não sejam sobrescritos por `confirmado`/inferido;
 *  - quando há impedimento, a resposta é uma única mensagem de encerramento e a conversa termina.
 */
final class ImpedimentGuard
{
    public function __construct() {}

    /**
     * Motivos de impedimento ativos no turno (estado com fonte documento + análises deste turno).
     *
     * @return list<string>
     */
    public function active(RunState $run): array
    {
        $motivos = [];
        foreach (DocumentImpediments::CAMPOS as $campo) {
            $value = $run->ws->field($campo);
            if ($value !== null) {
                $motivos = [...$motivos, ...DocumentImpediments::fromFields([$campo => $value->valor], true)];
            }
        }

        foreach ($run->mediaDetails as $media) {
            if (($media['status'] ?? null) !== MediaAnalysis::ANALYZED || ($media['tipo'] ?? null) !== 'fatura_energia') {
                continue;
            }
            if (($media['sinais']['parte_de'] ?? null) !== null) {
                continue;
            }
            $declared = $media['sinais']['impedimentos'] ?? null;
            if (is_array($declared) && $declared !== []) {
                $motivos = [...$motivos, ...array_values(array_filter($declared, 'is_string'))];

                continue;
            }
            $motivos = [...$motivos, ...DocumentImpediments::fromFields((array) ($media['campos'] ?? []), true)];
        }

        return DocumentImpediments::order($motivos);
    }

    /**
     * Aplica a guarda à saída do agente: remove tentativas de sobrescrever impedimento documental
     * e, havendo impedimento ativo, força encerramento com a mensagem padrão (sem oferta/transferência).
     */
    public function guard(RunState $run, AgentOutput $output): AgentOutput
    {
        $motivos = $this->active($run);
        $dados = [];
        $bloqueados = [];
        foreach ($output->dados as $item) {
            if (in_array($item['campo'], DocumentImpediments::CAMPOS, true)) {
                $current = $run->ws->field($item['campo']);
                if ($current !== null && $current->fonte === Fonte::Documento) {
                    $bloqueados[] = $item['campo'];

                    continue;
                }
            }
            $dados[] = $item;
        }
        if ($bloqueados !== []) {
            $run->recorder->event('impedimento.dado_recusado', ['campos' => array_values(array_unique($bloqueados))]);
        }

        if ($motivos === []) {
            return $dados === $output->dados ? $output : new AgentOutput(
                etapa: $output->etapa,
                motivoEtapa: $output->motivoEtapa,
                acao: $output->acao,
                transferirPara: $output->transferirPara,
                resumo: $output->resumo,
                mensagens: $output->mensagens,
                dados: $dados,
                notas: $output->notas,
                confianca: $output->confianca,
            );
        }

        $run->recorder->event('impedimento.documental', [
            'motivos' => $motivos,
            'acao_original' => $output->acao,
            'transferir_para' => $output->transferirPara,
        ]);
        $nota = trim($output->notas."\nImpedimento documental: ".implode(', ', $motivos));

        return new AgentOutput(
            etapa: $output->etapa,
            motivoEtapa: $output->motivoEtapa,
            acao: AgentOutput::FINISH,
            transferirPara: null,
            resumo: $output->resumo,
            mensagens: [DocumentImpediments::message($motivos, $this->holderName($run))],
            dados: [],
            notas: mb_substr($nota, 0, 2000),
            confianca: $output->confianca,
        );
    }

    private function holderName(RunState $run): ?string
    {
        foreach (['titular_nome', 'nome_cliente'] as $campo) {
            $value = $run->ws->field($campo)?->valor;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
