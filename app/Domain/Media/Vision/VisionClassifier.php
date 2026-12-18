<?php

namespace App\Domain\Media\Vision;

use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Prompts\PromptRepository;

/** Classificação em resolução baixa (barata): tipo, subtipo, lado e sinais de qualidade. Sem ferramentas. */
final class VisionClassifier
{
    public const TYPES = ['fatura_energia', 'documento_identidade', 'outro_documento', 'sem_relacao', 'ilegivel'];

    public function __construct(private readonly LlmGateway $llm, private readonly PromptRepository $prompts) {}

    /**
     * @param  array<string, array{nome: string, descricao: string}>  $custom  tipos cadastrados no nó Mídia (D-123)
     * @return array{tipo: string, confianca: float, subtipo: string|null, lado: string|null, qualidade: array<string, bool>, texto_instrucional_detectado: bool}
     */
    public function classify(string $jpeg, string $detail, LlmCallContext $context, array $custom = [], ?string $variant = null): array
    {
        $prompt = $this->prompts->get('media.classificacao');
        $system = $prompt->content;
        if ($custom !== []) {
            $system .= "\n\nTipos de documento adicionais desta operação (use a chave em `tipo`; prefira-os a outro_documento quando a imagem for um deles):\n"
                .implode("\n", array_map(fn (string $key, array $t) => "- $key: {$t['nome']}. {$t['descricao']}", array_keys($custom), $custom));
        }
        if ($variant !== null) {
            // Leitura independente: instrução no início muda o prefixo e o cacheKey força chamada separada.
            $system = "[Reconferência independente `$variant`: avalie a imagem de novo, pelo seu próprio julgamento, "
                ."sem presumir a classificação de outra leitura.]\n\n".$system;
        }
        $types = [...self::TYPES, ...array_keys($custom)];
        $response = $this->llm->call(new LlmRequest(
            slot: 'media',
            purpose: 'midia.classificacao',
            messages: [['role' => 'system', 'text' => $system], ['role' => 'user', 'text' => 'Classifique a imagem anexada.']],
            schema: self::schema(array_keys($custom)),
            schemaName: 'classificacao',
            images: [['data_uri' => 'data:image/jpeg;base64,'.base64_encode($jpeg), 'detail' => $detail === 'high' ? 'high' : 'low']],
            cacheKey: 'midia.classificacao:'.$prompt->id.($custom !== [] ? ':'.substr(hash('sha256', $system), 0, 16) : '')
                .($variant !== null ? ':'.$variant : ''),
            promptVersionIds: [$prompt->id],
        ), $context);

        $json = $response->json ?? [];
        $tipo = in_array($json['tipo'] ?? null, $types, true) ? (string) $json['tipo'] : 'ilegivel';

        return [
            'tipo' => $tipo,
            'confianca' => max(0.0, min(1.0, (float) ($json['confianca'] ?? 0))),
            'subtipo' => $tipo === 'documento_identidade' && in_array($json['subtipo'] ?? null, ['cnh', 'rg', 'cin', 'outro'], true) ? $json['subtipo'] : null,
            'lado' => $tipo === 'documento_identidade' && in_array($json['lado'] ?? null, ['frente', 'verso', 'ambos', 'desconhecido'], true) ? $json['lado'] : null,
            'qualidade' => array_map(fn ($v) => (bool) $v, (array) ($json['qualidade'] ?? [])),
            'texto_instrucional_detectado' => (bool) ($json['texto_instrucional_detectado'] ?? false),
        ];
    }

    /**
     * @param  list<string>  $custom
     * @return array<string, mixed>
     */
    public static function schema(array $custom = []): array
    {
        $bool = ['type' => 'boolean'];
        $quality = ['cortado' => $bool, 'cantos_visiveis' => $bool, 'reflexo' => $bool, 'desfocado' => $bool, 'escuro' => $bool, 'foto_de_tela' => $bool];

        return ['type' => 'object', 'additionalProperties' => false,
            'required' => ['tipo', 'confianca', 'subtipo', 'lado', 'qualidade', 'texto_instrucional_detectado'],
            'properties' => [
                'tipo' => ['type' => 'string', 'enum' => [...self::TYPES, ...$custom]],
                'confianca' => ['type' => 'number'],
                'subtipo' => ['type' => ['string', 'null'], 'enum' => ['cnh', 'rg', 'cin', 'outro', null]],
                'lado' => ['type' => ['string', 'null'], 'enum' => ['frente', 'verso', 'ambos', 'desconhecido', null]],
                'qualidade' => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($quality), 'properties' => $quality],
                'texto_instrucional_detectado' => $bool,
            ]];
    }
}
