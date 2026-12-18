<?php

namespace App\Domain\Memory;

use App\Domain\Media\DocumentImpediments;

/**
 * Regras de sobrescrita dos campos do estado (ARCHITECTURE §10, §7 do prompt):
 *
 *   novo \ atual | vazio | inferido            | documento           | externo             | confirmado
 *   inferido     | grava | grava se + confiante| recusa              | recusa              | recusa (nunca)
 *   documento    | grava | grava               | grava               | grava               | recusa + divergencia
 *   externo      | grava | grava               | recusa + divergencia| grava               | recusa + divergencia
 *   confirmado   | grava | grava               | grava + divergencia | grava               | só com correção; senão recusa + divergencia
 *
 * Mesmo valor: só "promove" a fonte se a nova for mais forte (ex.: inferido → confirmado).
 */
final class StateMutator
{
    public const EVENT_DIVERGENCIA = 'divergencia';

    private const RANK = ['inferido' => 1, 'externo' => 2, 'documento' => 3, 'confirmado' => 4];

    /**
     * Aplica (ou recusa) o valor proposto. Devolve o evento gerado, se houver.
     */
    public function propose(StateWorkspace $ws, string $campo, FieldValue $new, bool $isCorrection, string $origin): ?string
    {
        $current = $ws->field($campo);

        if ($current === null || $current->valor === null) {
            $ws->setField($campo, $new, $origin, 'novo_valor');

            return null;
        }

        // Impedimento lido da fatura prevalece mesmo que o cliente negue (pode ter o benefício sem saber).
        if (in_array($campo, DocumentImpediments::CAMPOS, true) && $current->fonte === Fonte::Documento && $new->fonte !== Fonte::Documento) {
            $ws->reject($campo, $new, $origin, 'recusada:impedimento_documental_prevalece');

            return self::EVENT_DIVERGENCIA;
        }

        if ($current->sameValueAs($new)) {
            if (self::RANK[$new->fonte->value] > self::RANK[$current->fonte->value]) {
                $ws->setField($campo, $new, $origin, 'fonte_promovida');
            }

            return null;
        }

        [$apply, $event, $reason] = $this->rule($current, $new, $isCorrection);

        if ($apply) {
            $ws->setField($campo, $new, $origin, $reason);
        } else {
            $ws->reject($campo, $new, $origin, $reason);
        }

        return $event;
    }

    /**
     * @return array{0: bool, 1: string|null, 2: string}
     */
    private function rule(FieldValue $current, FieldValue $new, bool $isCorrection): array
    {
        return match ($new->fonte) {
            Fonte::Inferido => match ($current->fonte) {
                Fonte::Inferido => ($new->confianca ?? 0) > ($current->confianca ?? 0)
                    ? [true, null, 'inferido_mais_confiante']
                    : [false, null, 'recusada:inferido_menos_confiante'],
                Fonte::Confirmado => [false, null, 'recusada:inferido_nao_sobrescreve_confirmado'],
                default => [false, null, 'recusada:inferido_nao_sobrescreve_'.$current->fonte->value],
            },
            Fonte::Documento => $current->fonte === Fonte::Confirmado
                ? [false, self::EVENT_DIVERGENCIA, 'recusada:documento_diverge_do_confirmado']
                : [true, null, 'documento'],
            Fonte::Externo => match ($current->fonte) {
                Fonte::Inferido, Fonte::Externo => [true, null, 'externo'],
                default => [false, self::EVENT_DIVERGENCIA, 'recusada:externo_diverge_de_'.$current->fonte->value],
            },
            Fonte::Confirmado => match ($current->fonte) {
                Fonte::Inferido, Fonte::Externo => [true, null, 'confirmado_pelo_cliente'],
                Fonte::Documento => [true, self::EVENT_DIVERGENCIA, 'confirmado_diverge_do_documento'],
                Fonte::Confirmado => $isCorrection
                    ? [true, null, 'correcao_do_cliente']
                    : [false, self::EVENT_DIVERGENCIA, 'recusada:confirmado_sem_correcao_explicita'],
            },
        };
    }
}
