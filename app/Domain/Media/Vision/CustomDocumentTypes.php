<?php

namespace App\Domain\Media\Vision;

/**
 * Tipos de documento cadastrados no nó Mídia do fluxo (D-123), além dos dois do núcleo (fatura de
 * energia e documento de identidade). Cada um diz como reconhecer o documento e quais campos extrair.
 *
 * Configuração do nó: `documentos.personalizados = [{chave, nome, descricao, campos: [{chave, descricao, tipo?, obrigatorio?}]}]`.
 */
final class CustomDocumentTypes
{
    public const BUILT_IN = ['fatura_energia', 'documento_identidade', 'identidade', 'outro_documento', 'sem_relacao', 'ilegivel'];

    public const FIELD_TYPES = ['texto', 'nome', 'numero', 'valor', 'data', 'documento', 'codigo'];

    public const MAX_TYPES = 10;

    public const MAX_FIELDS = 30;

    private const KEY = '/^[a-z][a-z0-9_]{1,39}$/';

    /**
     * Tipos válidos da configuração `documentos` do nó Mídia, normalizados e por chave.
     *
     * @param  array<string, mixed>  $documents
     * @return array<string, array{nome: string, descricao: string, campos: array<string, array{descricao: string, tipo: string}>, obrigatorios: list<string>}>
     */
    public static function from(array $documents): array
    {
        $out = [];
        foreach (array_slice(is_array($documents['personalizados'] ?? null) ? $documents['personalizados'] : [], 0, self::MAX_TYPES) as $item) {
            if (! is_array($item) || self::problems($item) !== []) {
                continue;
            }
            $fields = [];
            $required = [];
            foreach (array_slice($item['campos'], 0, self::MAX_FIELDS) as $field) {
                $fields[$field['chave']] = ['descricao' => trim((string) $field['descricao']), 'tipo' => in_array($field['tipo'] ?? null, self::FIELD_TYPES, true) ? $field['tipo'] : 'texto'];
                if ((bool) ($field['obrigatorio'] ?? false)) {
                    $required[] = $field['chave'];
                }
            }
            $out[$item['chave']] = ['nome' => trim((string) $item['nome']), 'descricao' => trim((string) $item['descricao']), 'campos' => $fields, 'obrigatorios' => $required];
        }

        return $out;
    }

    /**
     * Problemas de um tipo cadastrado (para o validador do fluxo e para ignorar itens inválidos).
     *
     * @param  array<mixed>  $item
     * @return list<string>
     */
    public static function problems(array $item): array
    {
        $problems = [];
        $key = $item['chave'] ?? null;
        if (! is_string($key) || preg_match(self::KEY, $key) !== 1) {
            $problems[] = 'chave do documento inválida (minúsculas, números e _, ex.: comprovante_residencia)';
        } elseif (in_array($key, self::BUILT_IN, true)) {
            $problems[] = "a chave `$key` é reservada";
        }
        if (trim((string) ($item['nome'] ?? '')) === '' || trim((string) ($item['descricao'] ?? '')) === '') {
            $problems[] = 'documento sem nome ou sem descrição de como reconhecê-lo';
        }
        $fields = $item['campos'] ?? null;
        if (! is_array($fields) || $fields === [] || count($fields) > self::MAX_FIELDS) {
            $problems[] = 'o documento precisa de 1 a '.self::MAX_FIELDS.' campos';

            return $problems;
        }
        $seen = [];
        foreach ($fields as $field) {
            $fieldKey = is_array($field) ? ($field['chave'] ?? null) : null;
            if (! is_string($fieldKey) || preg_match(self::KEY, $fieldKey) !== 1 || trim((string) ($field['descricao'] ?? '')) === '') {
                $problems[] = 'campo com chave inválida ou sem descrição';
            } elseif (isset($seen[$fieldKey])) {
                $problems[] = "campo `$fieldKey` repetido";
            }
            if (is_string($fieldKey)) {
                $seen[$fieldKey] = true;
            }
        }

        return array_values(array_unique($problems));
    }
}
