<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Media\Audio\VoiceMessage;
use App\Domain\Media\DocumentImpediments;
use Illuminate\Support\Carbon;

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
        $return = self::returning($run->history);
        if ($return !== null) {
            $out[] = $return;
        }
        $guard = new ImpedimentGuard;
        $refused = $guard->active($run);
        if ($refused !== []) {
            $why = implode(' e ', array_map(fn (string $m) => $m === DocumentImpediments::BAIXA_RENDA ? 'Tarifa Social (Baixa Renda) ativa' : 'energia injetada (geração própria)', $refused));
            $out[] = "- Conta recusada: a fatura recebida tem $why e não pode receber o desconto. ".($guard->noticeDue($run)
                ? 'O cliente ainda NÃO foi avisado: neste turno o sistema envia a mensagem padrão no lugar do que você escrever em `mensagens`. '
                    .'Classifique a etapa de acordo com essa recusa e não peça nada para seguir o cadastro com essa conta.'
                : 'O cliente JÁ foi avisado disso: não repita o aviso inteiro e não peça nada para seguir o cadastro com essa conta (explicação, e-mail, documento). '
                .'Responda o que o cliente disser com cordialidade e, se ele quiser, analise outra conta de luz da família (pais, filhos, irmãos ou cônjuge).');
        }

        $pending = array_filter((array) $run->ws->core('fatura_a_confirmar', []), fn ($f) => is_string($f) && $run->ws->field($f) === null);
        if ($refused === [] && $pending !== []) {
            $out[] = '- Falta da fatura já aceita: '.implode(', ', array_map(fn (string $f) => ($graph->field($f)['label'] ?? $f)." (`$f`)", $pending))
                .'. O sistema não conseguiu ler. Se o cliente informou ou confirmou agora, grave em `dados`; o que ainda faltar, pergunte antes de seguir para o próximo passo, sem pedir outra fatura.';
        }

        foreach ($run->fileNotes as $note) {
            $out[] = "- $note";
        }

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

        // Notas mais antigas que a memória saem junto com as mensagens.
        $recent = array_filter($run->notes(), fn (array $n) => $run->memorySince === null || Carbon::parse($n['em'])->gte($run->memorySince));
        $notes = array_slice(array_values($recent), -8);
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

        if ($refused === [] && in_array('leitura_parcial', array_column($run->media, 'situacao'), true)) {
            $out[] = 'Atenção: "situacao": "leitura_parcial" quer dizer que a fatura é boa e foi aceita; o NOSSO sistema é que não conseguiu ler com certeza o que está em `perguntar_ao_cliente`. '
                .'Não diga que a fatura está incompleta, cortada ou ilegível e não peça outro arquivo. Agradeça e pergunte só esses dados, TODOS na mesma mensagem, curta '
                .'(ex.: "Recebi sua fatura! Só não consegui ler o nome do titular. Pode me dizer qual é?" ou "Só não consegui ler o nome do titular e o endereço. Pode me dizer quais são?"). Se houver `leitura_incerta`, mostre o que foi lido e peça para confirmar; sem ela, pergunte aberto, sem sugerir nenhum valor. '
                .'Não avance para o próximo passo antes da resposta; registre em `motivo_etapa` o que falta e, quando o cliente responder, grave em `dados` com o nome do campo.';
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
        if ($run->forgotMessages) {
            $out[] = '(Há mensagens mais antigas que não aparecem aqui. Não é o primeiro contato: a etapa e os dados do cliente acima continuam valendo. '
                .'Não se apresente de novo nem peça o que já está nos dados; se o cliente citar algo que você não vê, peça com naturalidade para ele relembrar.)';
        } elseif ($run->history === []) {
            $out[] = '(primeiro contato)';
        }
        $previous = null;
        foreach ($run->history as $line) {
            // Pausa longa na conversa: marca a data em que ela foi retomada.
            if ($previous !== null && ($days = self::daysBetween($previous, $line['em'])) >= 1) {
                $out[] = '(… '.self::days($days).' depois, em '.self::date($line['em']).' …)';
            }
            $previous = $line['em'];
            $who = $line['papel'] === 'ane' ? 'Você (atendimento)' : 'Cliente';
            $out[] = "$who: {$line['texto']}";
        }

        $out[] = '';
        $out[] = '# Mensagens novas do cliente';
        $out[] = $run->clientText !== '' ? $run->clientText : '(sem texto; veja os arquivos recebidos)';
        foreach (VoiceMessage::guidance($run->clientText) as $line) {
            $out[] = '';
            $out[] = "Atenção: $line";
        }

        if ($consultFrom !== null) {
            $out[] = '';
            $out[] = "# Consulta de $consultFrom";
            $out[] = (string) $question;
            $out[] = '';
            $out[] = "Responda só para $consultFrom, em texto direto e curto. Não escreva para o cliente.";
        }

        return implode("\n", $out);
    }

    /**
     * Cliente voltando depois de pelo menos um dia sem mensagens: avisa o agente para retomar de onde
     * parou, com a etapa, os dados e as notas salvos.
     *
     * @param  list<array{papel: string, texto: string, seq: int|null, em: string}>  $history
     */
    private static function returning(array $history): ?string
    {
        $last = $history === [] ? null : $history[array_key_last($history)]['em'];
        if ($last === null || ($days = self::daysBetween($last, now()->toIso8601String())) < 1) {
            return null;
        }

        return '- Última mensagem da conversa antes de agora: '.self::date($last).' (há '.self::days($days).'). O cliente está voltando: '
            .'retome de onde parou, pela etapa, pelos dados e pelas notas, sem recomeçar o atendimento nem pedir de novo o que já foi informado.';
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) floor(abs(Carbon::parse($to)->diffInHours(Carbon::parse($from))) / 24);
    }

    private static function days(int $days): string
    {
        return $days === 1 ? '1 dia' : "$days dias";
    }

    private static function date(string $iso): string
    {
        return Carbon::parse($iso)->timezone('America/Sao_Paulo')->format('d/m/Y');
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (is_bool($value) ? ($value ? 'sim' : 'não') : (string) $value) : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
