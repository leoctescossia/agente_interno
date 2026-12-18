<?php

namespace App\Domain\Ai\Runtime;

/**
 * Monta a mensagem de entrada de um agente: o "quadro" compartilhado da conversa (etapa, dados,
 * notas, passagens de vez, o que já aconteceu neste turno) e a conversa com o cliente.
 */
final class ContextBuilder
{
    public static function forAgent(RunState $run, LoadedAgent $agent, ?string $consultFrom = null, ?string $question = null): string
    {
        $graph = $run->graph;
        $out = [];

        $etapa = $run->etapa();
        $stage = $etapa !== null ? $graph->stage($etapa) : null;
        $responsible = $run->responsible();
        $out[] = '# Situação';
        $out[] = '- Etapa atual do cliente: '.($stage !== null ? "{$stage['label']} (`{$stage['key']}`)" : 'ainda não classificada');
        $motivo = $run->ws->core('motivo_etapa');
        if (is_string($motivo) && $motivo !== '') {
            $out[] = "- Motivo: $motivo";
        }
        $out[] = '- Agente responsável pela conversa: '.($responsible !== null ? ($run->agentByKey($responsible)?->name() ?? $responsible) : 'nenhum ainda');
        $out[] = "- Você é: {$agent->name()} (`{$agent->key()}`)";

        if ($agent->guidance !== []) {
            $out[] = '';
            $out[] = '# Orientações da supervisão (siga nestes e nos próximos atendimentos)';
            foreach ($agent->guidance as $item) {
                $out[] = "- {$item['de']} ({$item['tipo']}): {$item['texto']}";
            }
        }

        if ($graph->fields() !== []) {
            $out[] = '';
            $out[] = '# Dados do cliente';
            foreach ($graph->fields() as $field) {
                $value = $run->ws->field($field['key']);
                $out[] = "- {$field['label']} (`{$field['key']}`): ".($value === null ? '—' : self::scalar($value->valor).' ['.$value->fonte->value.']');
            }
        }

        $notes = array_slice($run->notes(), -8);
        if ($notes !== []) {
            $out[] = '';
            $out[] = '# Notas dos agentes';
            foreach ($notes as $note) {
                $name = $run->agentByKey($note['agente'])?->name() ?? $note['agente'];
                $out[] = "- $name: {$note['texto']}";
            }
        }

        $handoff = $run->ws->core('resumo_passagem');
        if (is_array($handoff) && ($handoff['para'] ?? null) === $agent->key() && $consultFrom === null) {
            $from = $run->agentByKey((string) ($handoff['de'] ?? ''))?->name() ?? (string) ($handoff['de'] ?? '?');
            $out[] = '';
            $out[] = "# $from passou a vez para você";
            $out[] = (string) ($handoff['texto'] ?? '');
        }

        if ($run->timeline !== []) {
            $out[] = '';
            $out[] = '# Neste turno, entre os agentes';
            foreach ($run->timeline as $entry) {
                $name = $run->agentByKey($entry['de'])?->name() ?? $entry['de'];
                $out[] = "- $name ({$entry['tipo']}): ".mb_substr($entry['texto'], 0, 1500);
            }
        }

        if ($run->drafts !== [] && $run->draftedBy !== $agent->key()) {
            $out[] = '';
            $out[] = '# Rascunho atual da resposta ao cliente';
            foreach ($run->drafts as $draft) {
                $out[] = "- $draft";
            }
        }

        if ($run->error !== null && $consultFrom === null) {
            $out[] = '';
            $out[] = '# Você foi acionado por uma falha';
            $out[] = "O passo anterior falhou ({$run->error['reason']}): {$run->error['message']}. Resolva o atendimento a partir daqui.";
        }

        if ($run->media !== []) {
            $out[] = '';
            $out[] = '# Arquivos recebidos neste turno';
            foreach ($run->media as $media) {
                $out[] = '- '.json_encode($media, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if (in_array('falha_tecnica', array_column($run->media, 'situacao'), true)) {
                $out[] = 'Atenção: "situacao": "falha_tecnica" é um erro do NOSSO sistema ao ler o arquivo, não um problema do arquivo. '
                    .'Não diga que a foto ou o documento está ilegível, borrado ou ruim e não peça uma foto melhor. '
                    .'Diga com naturalidade que não conseguiu abrir o arquivo agora e peça para o cliente enviar o mesmo arquivo de novo.';
            }
        }

        if ($run->knowledge !== []) {
            $out[] = '';
            $out[] = '# Base de conhecimento (trechos aprovados; use só o que estiver aqui)';
            foreach ($run->knowledge as $chunk) {
                $out[] = "- [{$chunk['id']}] {$chunk['texto']}";
            }
        }

        $out[] = '';
        $out[] = '# Conversa até agora';
        if ($run->history === []) {
            $out[] = '(primeiro contato)';
        }
        foreach ($run->history as $line) {
            $who = $line['papel'] === 'ane' ? 'Você (atendimento)' : 'Cliente';
            $out[] = "$who: {$line['texto']}";
        }

        $out[] = '';
        $out[] = '# Mensagens novas do cliente';
        $out[] = $run->clientText !== '' ? $run->clientText : '(sem texto; veja os arquivos recebidos)';

        if ($consultFrom !== null) {
            $out[] = '';
            $out[] = "# Consulta de $consultFrom";
            $out[] = (string) $question;
            $out[] = '';
            $out[] = "Responda só para $consultFrom, em texto direto e curto. Não escreva para o cliente.";
        }

        return implode("\n", $out);
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (is_bool($value) ? ($value ? 'sim' : 'não') : (string) $value) : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
