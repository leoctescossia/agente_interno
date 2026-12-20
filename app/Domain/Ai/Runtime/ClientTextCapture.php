<?php

namespace App\Domain\Ai\Runtime;

/**
 * Captura determinística de dados que estão literalmente na mensagem do cliente (D-147). O agente às
 * vezes responde "recebi seu e-mail" sem gravá-lo em `dados` — principalmente quando o e-mail chega
 * antes de ser pedido — e sem o dado gravado o fechamento fixo do fluxo nunca sai.
 *
 * Hoje: campos do tipo `email`. Só grava quando a mensagem deste turno tem exatamente um e-mail válido,
 * o agente não informou o campo e o valor é diferente do já gravado.
 */
final class ClientTextCapture
{
    public static function apply(RunState $run, AgentOutput $output): AgentOutput
    {
        $emails = self::emails($run->clientText);
        if (count($emails) !== 1) {
            return $output;
        }
        $email = $emails[0];

        $informed = array_column($output->dados, 'campo');
        $added = [];
        foreach ($run->graph->fields() as $field) {
            if ($field['type'] !== 'email' || in_array($field['key'], $informed, true)) {
                continue;
            }
            $current = $run->ws->field($field['key'])?->valor;
            if (is_string($current) && mb_strtolower(trim($current)) === $email) {
                continue;
            }
            $added[] = ['campo' => $field['key'], 'valor' => $email, 'confirmado' => true];
        }
        if ($added === []) {
            return $output;
        }

        $run->recorder->event('dados.capturado_da_mensagem', ['campos' => array_column($added, 'campo')]);

        return new AgentOutput(
            etapa: $output->etapa,
            motivoEtapa: $output->motivoEtapa,
            acao: $output->acao,
            transferirPara: $output->transferirPara,
            resumo: $output->resumo,
            mensagens: $output->mensagens,
            dados: [...$output->dados, ...$added],
            notas: $output->notas,
            confianca: $output->confianca,
        );
    }

    /** @return list<string> e-mails válidos distintos, em minúsculas */
    public static function emails(string $text): array
    {
        preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u', $text, $m);
        $valid = array_filter(array_map(fn (string $e) => mb_strtolower(rtrim($e, '.')), $m[0]), fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false);

        return array_values(array_unique($valid));
    }
}
