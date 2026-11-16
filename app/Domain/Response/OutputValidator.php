<?php

namespace App\Domain\Response;

use App\Domain\Flow\Templates\ResolvedItem;
use App\Domain\Support\Validators\Cpf;

/**
 * Validador de saída (§11 do prompt), executado antes de entregar. Regras:
 * vazia, tamanho, termos/padrões proibidos do tenant, sistemas internos, negar ser IA,
 * pedido de mídia fora de etapa, vazamento de instruções, dados de terceiros, idioma e
 * trechos obrigatórios do template adaptável.
 */
final class OutputValidator
{
    private const INTERNAL_SYSTEMS = '/\b(n8n|openai|chat\s?gpt|gpt-?\d[\w.-]*|llm|modelo de linguagem|prompt|instru[çc][õo]es internas|sistema interno|webhook)\b/iu';

    private const DENY_AI = '/\b(n[ãa]o\s+sou\s+(uma?\s+)?(ia|intelig[êe]ncia artificial|rob[ôo]|bot|assistente virtual|m[áa]quina)|sou\s+(uma?\s+)?(pessoa|humana|humano|atendente humana?)\s+(de verdade|real))\b/iu';

    private const MEDIA_REQUEST = '/\b(envi[ae]|mand[ae]|encaminh[ae]|anex[ae]|tir[ae]|fotograf[ae]|compartilh[ae])\w*\b.{0,60}\b(foto|imagem|print|documento|arquivo|pdf|conta de luz|fatura|rg|cnh|identidade)\b/iu';

    /**
     * @param  list<ResolvedItem>  $items
     * @return list<Violation>
     */
    public function validate(array $items, ValidationContext $context): array
    {
        $violations = [];
        foreach ($items as $item) {
            foreach ($this->check($item, $context) as $violation) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /** @return list<Violation> */
    public function check(ResolvedItem $item, ValidationContext $context): array
    {
        $text = trim($item->text);
        $v = [];
        $add = function (string $rule, string $detail) use (&$v, $item): void {
            $v[] = new Violation($rule, $item->id, $detail);
        };

        if ($text === '') {
            $add('vazia', 'mensagem vazia');

            return $v;
        }

        $max = (int) $context->params->get('saida.max_caracteres');
        if (mb_strlen($text) > $max) {
            $add('tamanho', 'mais de '.$max.' caracteres');
        }

        foreach ($context->rules as $rule) {
            $hit = $rule['type'] === 'regex_proibida'
                ? @preg_match('/'.str_replace('/', '\/', $rule['pattern']).'/iu', $text) === 1
                : preg_match('/(?<![\p{L}\p{N}])'.preg_quote($rule['pattern'], '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
            if ($hit) {
                $add('termo_proibido', 'contém `'.$rule['pattern'].'`');
            }
        }

        if (preg_match(self::INTERNAL_SYSTEMS, $text, $m) === 1) {
            $add('sistemas_internos', 'menciona `'.$m[0].'`');
        }

        if (! $context->mayDenyBeingAi && preg_match(self::DENY_AI, $text) === 1) {
            $add('identidade', 'nega ser uma IA');
        }

        if ($context->mediaAllowed === [] && preg_match(self::MEDIA_REQUEST, $text) === 1) {
            $add('pedido_midia_fora_de_etapa', 'pede documento/arquivo numa etapa que não permite');
        }

        if ($this->leaksPrompt($text, $context)) {
            $add('vazamento_instrucoes', 'trecho idêntico a instruções internas');
        }

        foreach ($this->foreignData($text, $context) as $value) {
            $add('dados_de_terceiros', 'dado que não pertence a esta conversa: '.self::mask($value));
        }

        if ($this->looksEnglish($text)) {
            $add('idioma', 'texto fora do português');
        }

        // Ancoragem: resposta redigida a partir da base precisa citar só trechos que foram fornecidos.
        if ($item->knowledge !== [] && $text !== trim($item->baseText)) {
            $provided = array_column($item->knowledge, 'id');
            if ($item->sources === []) {
                $add('ancoragem', 'resposta de conhecimento sem fonte');
            } elseif (array_diff($item->sources, $provided) !== []) {
                $add('ancoragem', 'cita fonte que não foi fornecida');
            }
        }

        foreach ($item->requiredSnippets as $snippet) {
            if (! str_contains($text, $snippet)) {
                $add('obrigatorio_ausente', 'trecho obrigatório removido: `'.$snippet.'`');
            }
        }

        return $v;
    }

    private function leaksPrompt(string $text, ValidationContext $context): bool
    {
        $size = (int) $context->params->get('validador.similaridade_prompt_ngram');
        $words = self::words($text);
        if (count($words) < $size) {
            return false;
        }

        $shingles = [];
        for ($i = 0; $i <= count($words) - $size; $i++) {
            $shingles[implode(' ', array_slice($words, $i, $size))] = true;
        }

        foreach ($context->prompts as $prompt) {
            $promptWords = self::words($prompt);
            for ($i = 0; $i <= count($promptWords) - $size; $i++) {
                if (isset($shingles[implode(' ', array_slice($promptWords, $i, $size))])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> CPFs, e-mails e telefones do texto que não aparecem nos dados desta conversa */
    private function foreignData(string $text, ValidationContext $context): array
    {
        $known = mb_strtolower(implode(' ', $context->knownValues));
        $knownDigits = (string) preg_replace('/\D/', '', $known);
        $foreign = [];

        preg_match_all('/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/', $text, $cpfs);
        foreach ($cpfs[0] as $cpf) {
            if (Cpf::isValid($cpf) && ! str_contains($knownDigits, Cpf::digits($cpf))) {
                $foreign[] = $cpf;
            }
        }

        preg_match_all('/[\w.+-]+@[\w-]+\.[\w.]+/u', $text, $emails);
        foreach ($emails[0] as $email) {
            if (! str_contains($known, mb_strtolower($email))) {
                $foreign[] = $email;
            }
        }

        preg_match_all('/(?:\+?55\s?)?\(?\d{2}\)?\s?9?\d{4}[-\s]?\d{4}\b/', $text, $phones);
        foreach ($phones[0] as $phone) {
            $digits = (string) preg_replace('/\D/', '', $phone);
            if (strlen($digits) >= 10 && ! str_contains($knownDigits, substr($digits, -8))) {
                $foreign[] = $phone;
            }
        }

        return $foreign;
    }

    private function looksEnglish(string $text): bool
    {
        $words = self::words($text);
        $en = count(array_intersect($words, ['the', 'and', 'you', 'your', 'is', 'are', 'with', 'for', 'this', 'that', 'please', 'will', 'have', 'we']));
        $pt = count(array_intersect($words, ['o', 'a', 'os', 'as', 'de', 'do', 'da', 'que', 'e', 'você', 'para', 'com', 'não', 'um', 'uma', 'seu', 'sua', 'por', 'é']));

        return $en >= 3 && $en > $pt;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function mask(string $value): string
    {
        return mb_substr($value, 0, 3).str_repeat('*', max(0, mb_strlen($value) - 5)).mb_substr($value, -2);
    }
}
