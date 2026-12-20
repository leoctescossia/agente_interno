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

        return DocumentImpediments::order([...$motivos, ...$this->turnMotivos($run)]);
    }

    /**
     * Impedimentos das faturas analisadas NESTE turno.
     *
     * @return list<string>
     */
    public function turnMotivos(RunState $run): array
    {
        $motivos = [];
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
     * A mensagem padrão do impedimento sai NESTE turno? (fatura nova com impedimento ou cliente ainda
     * não avisado). Nesse caso o texto do agente é descartado e não pode derrubar o turno (D-153).
     */
    public function noticeDue(RunState $run): bool
    {
        $motivos = $this->active($run);

        return $motivos !== [] && ($this->turnMotivos($run) !== [] || ! $this->alreadyNotified($run, $this->notice($run, $motivos)));
    }

    /** Saída usada quando o agente falha num turno em que a mensagem padrão já ia responder por ele. */
    public function fallback(RunState $run): AgentOutput
    {
        return new AgentOutput(
            etapa: $run->etapa() ?? $run->graph->stageKeys()[0] ?? '',
            motivoEtapa: '',
            acao: AgentOutput::FINISH,
            transferirPara: null,
            resumo: '',
            mensagens: [],
            dados: [],
            notas: '',
            confianca: null,
        );
    }

    /** @param list<string> $motivos */
    private function notice(RunState $run, array $motivos): string
    {
        return DocumentImpediments::message($motivos, $this->field($run, 'nome_cliente'), $this->field($run, 'titular_nome'));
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

        $message = $this->notice($run, $motivos);

        // D-147: a mensagem padrão sai uma vez. Depois do aviso, e sem fatura nova com impedimento neste
        // turno, o agente responde normalmente (o contexto diz que a conta foi recusada e o cliente já
        // sabe), mas sem passar a vez e sem sobrescrever os dados do impedimento.
        if (! $this->noticeDue($run)) {
            $run->recorder->event('impedimento.ja_avisado', ['motivos' => $motivos, 'acao_original' => $output->acao]);

            return new AgentOutput(
                etapa: $output->etapa,
                motivoEtapa: $output->motivoEtapa,
                acao: $output->acao === AgentOutput::TRANSFER ? AgentOutput::RESPOND : $output->acao,
                transferirPara: null,
                resumo: $output->resumo,
                mensagens: $output->mensagens,
                dados: $dados,
                notas: $output->notas,
                confianca: $output->confianca,
            );
        }

        $run->impediment = true;
        $run->recorder->event('impedimento.documental', [
            'motivos' => $motivos,
            'acao_original' => $output->acao,
            'transferir_para' => $output->transferirPara,
        ]);
        // O motivo e as notas do agente descreviam o que ELE ia fazer (ex.: pedir reenvio), não o que foi
        // enviado: ficam só os do impedimento, para o registro bater com a mensagem.
        $motivo = 'Impedimento documental ('.implode(', ', $motivos).'): conta sem direito ao desconto; oferecida a análise de outra conta da família.';
        $nota = $motivo;

        return new AgentOutput(
            etapa: $output->etapa,
            motivoEtapa: $motivo,
            acao: AgentOutput::FINISH,
            transferirPara: null,
            resumo: $output->resumo,
            mensagens: [$message],
            dados: [],
            notas: mb_substr($nota, 0, 2000),
            confianca: $output->confianca,
        );
    }

    /** A mensagem padrão (com estes motivos e nomes) já foi enviada antes nesta conversa? */
    private function alreadyNotified(RunState $run, string $message): bool
    {
        foreach ($run->history as $line) {
            if ($line['papel'] === 'ane' && trim($line['texto']) === trim($message)) {
                return true;
            }
        }

        return false;
    }

    private function field(RunState $run, string $campo): ?string
    {
        $value = $run->ws->field($campo)?->valor;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
