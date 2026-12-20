<?php

namespace App\Domain\Media;

use RuntimeException;

/**
 * Problema padronizado da mídia (§8.6 do prompt). Lançado quando a etapa não pode continuar.
 */
final class MediaProblem extends RuntimeException
{
    public const ILEGIVEL = 'ilegivel';

    public const CORTADO = 'cortado';

    public const DESFOCADO = 'desfocado';

    public const REFLEXO = 'reflexo';

    public const ESCURO = 'escuro';

    public const INCOMPLETO = 'incompleto';

    public const LADO_FALTANDO = 'lado_faltando';

    public const TIPO_INESPERADO = 'tipo_inesperado';

    public const CORROMPIDO = 'arquivo_corrompido';

    public const SENHA = 'protegido_por_senha';

    public const FORMATO = 'formato_nao_suportado';

    public const GRANDE = 'muito_grande';

    public const DUPLICADO = 'duplicado';

    public const BAIXA_CONFIANCA = 'baixa_confianca';

    /** Fatura boa em que faltou ler só o que o cliente sabe dizer: pergunta-se, sem pedir outro arquivo (D-159). */
    public const LEITURA_PARCIAL = 'leitura_parcial';

    /** Problemas que impedem usar o arquivo (o fluxo deve pedir outro). */
    public const BLOCKING = [self::ILEGIVEL, self::CORTADO, self::DESFOCADO, self::REFLEXO, self::ESCURO, self::INCOMPLETO,
        self::CORROMPIDO, self::SENHA, self::FORMATO, self::GRANDE, self::BAIXA_CONFIANCA];

    /** Texto para o cliente (variável `problema` dos templates de orientação). */
    public const LABELS = [
        self::ILEGIVEL => 'não consegui ler o arquivo',
        self::CORTADO => 'a imagem ficou cortada',
        self::DESFOCADO => 'a foto ficou desfocada',
        self::REFLEXO => 'tem um reflexo cobrindo as informações',
        self::ESCURO => 'a foto ficou escura',
        self::INCOMPLETO => 'faltam informações no documento',
        self::LADO_FALTANDO => 'falta um dos lados do documento',
        self::TIPO_INESPERADO => 'não é o documento que eu precisava',
        self::CORROMPIDO => 'o arquivo não abriu',
        self::SENHA => 'o PDF está protegido por senha',
        self::FORMATO => 'esse formato de arquivo não é aceito',
        self::GRANDE => 'o arquivo é grande demais',
        self::DUPLICADO => 'esse arquivo já tinha sido enviado',
        self::LEITURA_PARCIAL => 'não consegui ler um dos dados da conta',
        self::BAIXA_CONFIANCA => 'algumas informações não ficaram nítidas',
    ];

    public function __construct(public readonly string $problem, string $detail = '')
    {
        parent::__construct($detail !== '' ? "$problem: $detail" : $problem);
    }
}
