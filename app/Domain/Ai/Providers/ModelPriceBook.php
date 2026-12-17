<?php

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\Providers\Models\ProviderModel;

/**
 * Preços de referência para provedores cuja listagem de modelos não informa preço (OpenAI e Anthropic;
 * o Claude Code usa os da Anthropic como referência). Em micro-USD por milhão de tokens, tarifa padrão
 * (sem batch, flex ou fast), contexto curto. Sobretaxas de contexto longo e de residência de dados não
 * entram (D-119).
 *
 * Fontes, conferidas em 17/12/2026:
 *  - https://developers.openai.com/api/docs/pricing
 *  - https://platform.claude.com/docs/en/about-claude/pricing
 * Modelos fora da página oficial (gpt-5, gpt-5-mini, gpt-5-nano, gpt-4.1-nano, codex 5.1/5.2) vêm do catálogo do
 * OpenRouter, que repassa o preço do fabricante. Se o nome não estiver aqui, a correlação procura o
 * mesmo modelo no catálogo do OpenRouter já sincronizado no tenant.
 */
final class ModelPriceBook
{
    public const CHECKED_AT = '2026-12-17';

    /** input, cached_input (leitura de cache), output em US$/MTok; cache_write só na Anthropic. */
    private const OPENAI = [
        'gpt-6.3-astra' => [8.00, 0.40, 40.00],
        'gpt-6.2-astra' => [8.00, 0.40, 40.00],
        'gpt-6.2-sol' => [2.00, 0.10, 10.00],
        'gpt-6.1-sol' => [2.00, 0.10, 10.00],
        'gpt-6.1-terra' => [1.00, 0.05, 5.00],
        'gpt-6-astra' => [10.00, 1.00, 50.00],
        'gpt-6-sol' => [2.00, 0.20, 10.00],
        'gpt-6-luna' => [0.10, 0.01, 0.50],
        'gpt-5.6-sol' => [5.00, 0.50, 30.00],
        'gpt-5.6-terra' => [2.00, 0.20, 12.00],
        'gpt-5.6-luna' => [0.20, 0.02, 1.20],
        'gpt-5.5' => [5.00, 0.50, 30.00],
        'gpt-5.5-pro' => [30.00, null, 180.00],
        'gpt-5.4' => [2.50, 0.25, 15.00],
        'gpt-5.4-mini' => [0.75, 0.075, 4.50],
        'gpt-5.4-nano' => [0.20, 0.02, 1.25],
        'gpt-5.4-pro' => [30.00, null, 180.00],
        'gpt-5.3-codex' => [1.75, 0.175, 14.00],
        'gpt-5.2' => [1.75, 0.175, 14.00],
        'gpt-5.2-codex' => [1.75, 0.175, 14.00],
        'gpt-5.2-pro' => [21.00, null, 168.00],
        'gpt-5.1' => [1.25, 0.125, 10.00],
        'gpt-5.1-codex' => [1.25, 0.13, 10.00],
        'gpt-5.1-codex-mini' => [0.25, 0.03, 2.00],
        'gpt-5' => [1.25, 0.125, 10.00],
        'gpt-5-mini' => [0.25, 0.03, 2.00],
        'gpt-5-nano' => [0.05, 0.01, 0.40],
        'gpt-4.1' => [2.00, 0.50, 8.00],
        'gpt-4.1-mini' => [0.40, 0.10, 1.60],
        'gpt-4.1-nano' => [0.10, 0.03, 0.40],
        'gpt-4o' => [2.50, 1.25, 10.00],
        'gpt-4o-mini' => [0.15, 0.075, 0.60],
    ];

    /** input, cache_write (5 min), cache_read, output em US$/MTok. */
    private const ANTHROPIC = [
        'claude-fable-5-2' => [8.00, 10.00, 0.20, 40.00],
        'claude-fable-5-1' => [10.00, 12.50, 0.25, 50.00],
        'claude-fable-5' => [10.00, 12.50, 1.00, 50.00],
        'claude-opus-5-5' => [4.00, 5.00, 0.20, 20.00],
        'claude-opus-5' => [5.00, 6.25, 0.50, 25.00],
        'claude-opus-4-8' => [5.00, 6.25, 0.50, 25.00],
        'claude-opus-4-7' => [5.00, 6.25, 0.50, 25.00],
        'claude-opus-4-6' => [5.00, 6.25, 0.50, 25.00],
        'claude-opus-4-5' => [5.00, 6.25, 0.50, 25.00],
        'claude-opus-4-1' => [15.00, 18.75, 1.50, 75.00],
        'claude-opus-4' => [15.00, 18.75, 1.50, 75.00],
        'claude-sonnet-5-5' => [2.00, 2.50, 0.10, 10.00],
        'claude-sonnet-5' => [2.00, 2.50, 0.20, 10.00],
        'claude-sonnet-4-6' => [3.00, 3.75, 0.30, 15.00],
        'claude-sonnet-4-5' => [3.00, 3.75, 0.30, 15.00],
        'claude-sonnet-4' => [3.00, 3.75, 0.30, 15.00],
        'claude-haiku-5-5' => [0.10, 0.125, 0.01, 0.50],
        'claude-haiku-4-5' => [1.00, 1.25, 0.10, 5.00],
    ];

    /** Apelidos do Claude Code → modelo atual da família. */
    private const CLAUDE_CODE_ALIASES = [
        'sonnet' => 'claude-sonnet-5-5',
        'opus' => 'claude-opus-5-5',
        'haiku' => 'claude-haiku-5-5',
        'fable' => 'claude-fable-5-2',
    ];

    /**
     * Preços (micro-USD/MTok, chaves input, cached_input, cache_write, output) ou [] se não houver.
     *
     * @return array<string, int>
     */
    public function lookup(ProviderType $type, string $model, ?string $tenantId = null): array
    {
        $canonical = self::canonical($type, $model);
        $row = match ($type) {
            ProviderType::OpenAi => self::OPENAI[$canonical] ?? null,
            ProviderType::Anthropic, ProviderType::ClaudeCode => self::ANTHROPIC[$canonical] ?? null,
            default => null,
        };
        if ($row !== null) {
            return $type === ProviderType::OpenAi
                ? self::micros(['input' => $row[0], 'cached_input' => $row[1], 'output' => $row[2]])
                : self::micros(['input' => $row[0], 'cache_write' => $row[1], 'cached_input' => $row[2], 'output' => $row[3]]);
        }

        return $this->fromOpenRouter($type, $canonical, $tenantId);
    }

    /**
     * Nome de referência: sem data no final, sem a variante "-healthcare" (mesmo preço na página),
     * e com os apelidos do Claude Code resolvidos.
     */
    public static function canonical(ProviderType $type, string $model): string
    {
        $id = strtolower(trim($model));
        if ($type === ProviderType::ClaudeCode) {
            $id = self::CLAUDE_CODE_ALIASES[$id] ?? $id;
        }
        $id = (string) preg_replace('/-(\d{4}-\d{2}-\d{2}|\d{8})$/', '', $id);

        return (string) preg_replace('/-healthcare$/', '', $id);
    }

    /**
     * Correlação com o catálogo do OpenRouter do tenant: openai/<id> e anthropic/<id com pontos>.
     *
     * @return array<string, int>
     */
    private function fromOpenRouter(ProviderType $type, string $canonical, ?string $tenantId): array
    {
        $candidates = match ($type) {
            ProviderType::OpenAi => ['openai/'.$canonical],
            ProviderType::Anthropic, ProviderType::ClaudeCode => [
                'anthropic/'.$canonical,
                'anthropic/'.(string) preg_replace('/(\d)-(\d)$/', '$1.$2', $canonical),
            ],
            default => [],
        };
        if ($candidates === []) {
            return [];
        }
        $model = ProviderModel::query()
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereIn('model', $candidates)
            ->whereNotNull('input_per_mtok_micros')
            ->whereHas('connection', fn ($q) => $q->where('type', ProviderType::OpenRouter))
            ->first();
        if ($model === null) {
            return [];
        }

        return array_filter([
            'input' => $model->input_per_mtok_micros,
            'cached_input' => $model->cached_input_per_mtok_micros,
            'cache_write' => $model->cache_write_per_mtok_micros,
            'output' => $model->output_per_mtok_micros,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  array<string, float|null>  $usd
     * @return array<string, int>
     */
    private static function micros(array $usd): array
    {
        return array_map(fn (float $v) => (int) round($v * 1_000_000), array_filter($usd, fn ($v) => $v !== null));
    }
}
