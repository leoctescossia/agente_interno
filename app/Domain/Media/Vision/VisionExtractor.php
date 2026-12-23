<?php

namespace App\Domain\Media\Vision;

use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Prompts\PromptRepository;
use App\Domain\Media\DocumentImpediments;

/**
 * Extração estruturada em resolução alta, com schema ESTRITO por tipo e SÓ os campos pedidos
 * (minimização de dados). Sem ferramentas; a saída é revalidada depois.
 */
final class VisionExtractor
{
    private const LOW_INCOME_RULE = ' Preencha só com o que mostra o benefício ATIVO nesta conta (classe ou subclasse Baixa Renda, ou item de desconto no faturamento). '
        .'Propaganda, banner e aviso sobre quem pode ter o desconto NÃO contam: nesse caso, devolva null.';

    public function __construct(
        private readonly LlmGateway $llm,
        private readonly PromptRepository $prompts,
        private readonly ExtractionSchemaRepository $schemas,
    ) {}

    /**
     * @param  list<string>  $jpegs  páginas/imagens do mesmo documento
     * @param  list<string>|null  $only  campos pedidos (null = todos do schema)
     * @param  array{nome: string, campos: array<string, array{descricao: string, tipo: string}>}|null  $custom  tipo cadastrado no nó Mídia (D-123)
     * @return array{campos: array<string, array{valor: string|null, confianca: float, legivel: bool}>, schema_version: int}
     */
    public function extract(string $type, array $jpegs, ?array $only, LlmCallContext $context, ?string $focus = null, ?array $custom = null, ?string $variant = null): array
    {
        $schema = $custom === null ? $this->schemas->get($type) : null;
        $available = $custom['campos'] ?? $schema->definition['campos'] ?? [];
        $fields = $only === null ? array_keys($available) : array_values(array_intersect(array_keys($available), $only));

        // D-166: vale mesmo com a descrição do campo editada no nó Mídia.
        $descriptions = implode("\n", array_map(fn ($f) => "- $f: {$available[$f]['descricao']}".($f === DocumentImpediments::BAIXA_RENDA ? self::LOW_INCOME_RULE : ''), $fields));
        $prompt = $this->prompts->get('media.extracao');
        $system = $prompt->content;
        if ($variant !== null) {
            // Leitura independente: instrução no início muda o prefixo e o cacheKey força chamada separada.
            $system = "[Reconferência independente `$variant`: transcreva a imagem de novo, conferindo cada "
                ."campo pelo que está visível, sem presumir a leitura anterior.]\n\n".$system;
        }

        $response = $this->llm->call(new LlmRequest(
            slot: 'media',
            purpose: 'midia.extracao',
            messages: [
                ['role' => 'system', 'text' => $system],
                ['role' => 'system', 'text' => 'Documento: '.($custom !== null ? "{$custom['nome']} ($type)" : $type)."\nCampos a transcrever:\n$descriptions"],
                ['role' => 'user', 'text' => $focus ?? 'Transcreva os campos das imagens anexadas.'],
            ],
            schema: self::schema($fields),
            schemaName: 'extracao',
            images: array_map(fn (string $jpeg) => ['data_uri' => 'data:image/jpeg;base64,'.base64_encode($jpeg), 'detail' => 'high'], $jpegs),
            cacheKey: 'midia.extracao:'.$prompt->id.':'.$type.($variant !== null ? ':'.$variant : ''),
            promptVersionIds: [$prompt->id],
        ), $context);

        $out = [];
        foreach ($fields as $field) {
            $value = $response->json[$field] ?? null;
            $raw = is_array($value) ? ($value['valor'] ?? null) : null;
            $out[$field] = [
                'valor' => is_scalar($raw) && trim((string) $raw) !== '' ? trim((string) $raw) : null,
                'confianca' => is_array($value) ? max(0.0, min(1.0, (float) ($value['confianca'] ?? 0))) : 0.0,
                'legivel' => is_array($value) && (bool) ($value['legivel'] ?? false),
            ];
        }

        return ['campos' => $out, 'schema_version' => $schema !== null ? $schema->version : 0];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function schema(array $fields): array
    {
        $field = ['type' => 'object', 'additionalProperties' => false, 'required' => ['valor', 'confianca', 'legivel'], 'properties' => [
            'valor' => ['type' => ['string', 'null']], 'confianca' => ['type' => 'number'], 'legivel' => ['type' => 'boolean'],
        ]];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => $fields, 'properties' => array_fill_keys($fields, $field)];
    }
}
