<?php

namespace App\Domain\Ai\Agents;

/**
 * Ferramentas que um agente pode receber (docs/AGENTES.md §4, D-102). A passagem de vez entre
 * agentes não é ferramenta: vem das conexões do fluxo. A execução das ferramentas chega na fase D.
 */
final class AgentTools
{
    public const CATALOG = [
        'base_conhecimento' => [
            'label' => 'Base de conhecimento',
            'description' => 'Busca trechos aprovados da base da empresa para responder dúvidas com fonte.',
        ],
        'dados_cliente' => [
            'label' => 'Dados do cliente',
            'description' => 'Lê e grava os dados estruturados do cliente (nome, documentos, consumo...), validados pelo fluxo.',
        ],
        'consultar_agente' => [
            'label' => 'Consultar outro agente',
            'description' => 'Faz uma pergunta a um agente conectado no fluxo e continua com a resposta.',
        ],
        'analise_midia' => [
            'label' => 'Resultado de mídia',
            'description' => 'Consulta o resultado da análise de faturas e documentos enviados pelo cliente.',
        ],
    ];

    /** Ferramentas que fazem sentido para um agente de supervisão (D-120). */
    public const SUPERVISION = ['base_conhecimento'];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CATALOG);
    }
}
