<?php

namespace App\Domain\Bitrix;

use App\Domain\Bitrix\Models\BitrixSettings;

/**
 * Dados do cliente → campos do contato e do deal no Bitrix24. Preenche só os campos combinados (D-170) e
 * lista o que ficou sem valor, para a equipe completar no card.
 */
final class DealMapper
{
    public const FILE_INVOICE = 'ufCrm_1726227856577';

    public const FILE_DOCUMENT = 'ufCrm_68D53BCC3F685';

    private const INVOICE_VALUE = 'UF_CRM_1727792650758';

    private const CLIENT_TYPE = 'UF_CRM_1727792809416';

    private const TARIFF = 'UF_CRM_1727896539465';

    private const DISTRIBUTOR = 'UF_CRM_1747774036409';

    private const STATE = 'UF_CRM_1727896461865';

    private const CLIENT_CODE = 'UF_CRM_1759944598254';

    private const CPF = 'UF_CRM_1753823473272';

    private const UNIT = 'UF_CRM_1761834580685';

    private const CONTACT_CPF = 'UF_CRM_1725471224920';

    private const CONTACT_RG = 'UF_CRM_CONTACT_1730469211989';

    /** Dados que o fluxo precisa ter para o nó funcionar. */
    public const REQUIRED_FIELDS = ['titular_nome', 'titular_documento', 'email', 'valor_total', 'distribuidora', 'uf', 'grupo_subgrupo', 'unidade_consumidora', 'unidade_academia', 'cpf'];

    /**
     * @param  array<string, mixed>  $data  valores dos dados do cliente
     * @param  array<string, mixed>  $fields  resposta de `crm.deal.fields` (as opções das listas saem daqui)
     * @return array{name: string, phone: string|null, email: string|null, contact: array<string, mixed>, deal: array<string, mixed>, summary: array<string, string>, pending: list<string>}
     */
    public function map(array $data, ?string $waContact, array $fields, BitrixSettings $settings): array
    {
        $text = function (string $key) use ($data): ?string {
            $value = $data[$key] ?? null;

            return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        };
        $pending = [];
        $need = function (?string $value, string $label, ?string $read = null) use (&$pending): ?string {
            if ($value === null) {
                $pending[] = $read !== null ? "$label (lido: ".mb_substr($read, 0, 80).')' : $label;
            }

            return $value;
        };

        // O nome do documento e o da fatura são completos; o informado na conversa costuma ser só o primeiro.
        $name = mb_strtoupper($text('documento_nome') ?? $text('titular_nome') ?? $text('nome_cliente') ?? 'CLIENTE SEM NOME', 'UTF-8');
        $digits = preg_replace('/\D/', '', (string) $waContact);
        $phone = $need(strlen((string) $digits) >= 10 ? '+'.$digits : null, 'Telefone');
        $email = $need($text('email'), 'E-mail');

        $holder = (string) $text('titular_documento');
        $holderDigits = (string) preg_replace('/\D/', '', $holder);
        $company = strlen($holderDigits) === 14 || preg_match('#/\d{4}#', $holder) === 1;
        $cpf = (string) preg_replace('/\D/', '', $text('cpf') ?? (strlen($holderDigits) === 11 ? $holderDigits : ''));
        $cpf = strlen($cpf) === 11 ? vsprintf('%s%s%s.%s%s%s.%s%s%s-%s%s', str_split($cpf)) : null;
        $rg = preg_match('/\b(rg|cin)\b/i', (string) $text('documento_tipo')) === 1 ? $text('numero_documento') : null;

        $common = array_filter(['SOURCE_ID' => $settings->source_id, 'ASSIGNED_BY_ID' => $settings->responsible_id], fn ($v) => $v !== null && $v !== '');
        $address = implode(' - ', array_filter([$text('endereco'), $text('uf'), $text('cep') !== null ? 'CEP '.$text('cep') : null]));
        $contact = [
            'NAME' => $name,
            'PHONE' => $phone !== null ? [['VALUE' => $phone, 'VALUE_TYPE' => 'WORK']] : null,
            'EMAIL' => $email !== null ? [['VALUE' => $email, 'VALUE_TYPE' => 'WORK']] : null,
            'ADDRESS' => $address !== '' ? $address : null,
            self::CONTACT_CPF => $cpf,
            self::CONTACT_RG => $rg,
            ...$common,
        ];

        $value = is_numeric($data['valor_total'] ?? null) ? (float) $data['valor_total'] : null;
        $need($value !== null ? 'ok' : null, 'Valor da Fatura do Cliente');
        $code = (string) preg_replace('/\D/', '', (string) $text('unidade_consumidora'));
        // O campo é número de ponto flutuante: acima de 15 dígitos o Bitrix arredondaria o código.
        $code = $code !== '' && strlen(ltrim($code, '0')) <= 15 ? $code : null;

        $options = fn (string $field): array => self::options($fields, $field);
        $deal = [
            'TITLE' => ($settings->title_prefix !== '' ? $settings->title_prefix.' - ' : '').$name,
            'CATEGORY_ID' => $settings->category_id,
            'STAGE_ID' => $settings->stage_id !== '' ? $settings->stage_id : null,
            ...$common,
            'CURRENCY_ID' => 'BRL',
            'OPPORTUNITY' => $value,
            'IS_MANUAL_OPPORTUNITY' => $value !== null ? 'Y' : null,
            self::INVOICE_VALUE => $value !== null ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'|BRL' : null,
            self::CLIENT_TYPE => $need($company || $cpf !== null ? OptionMatcher::startingWith($company ? 'Pessoa Jurídica' : 'Pessoa Física', $options(self::CLIENT_TYPE)) : null, 'Tipo de Cliente'),
            self::TARIFF => $need(OptionMatcher::tariff($text('grupo_subgrupo'), $text('classe'), $options(self::TARIFF)), 'Grupo Tarifário', $text('grupo_subgrupo')),
            self::DISTRIBUTOR => $need(OptionMatcher::distributor($text('distribuidora'), $options(self::DISTRIBUTOR)), 'Distribuidora', $text('distribuidora')),
            self::STATE => $need(OptionMatcher::state($text('uf'), $options(self::STATE)), 'Estado', $text('uf')),
            self::CLIENT_CODE => $need($code, 'Código do cliente', $text('unidade_consumidora')),
            self::CPF => $company ? $cpf : $need($cpf, 'CPF'),
            self::UNIT => $need(OptionMatcher::unit($text('unidade_academia'), $options(self::UNIT)), 'Academia Allp Fit', $text('unidade_academia')),
        ];

        $filled = fn (array $values): array => array_filter($values, fn ($v) => $v !== null);

        // Para o histórico: o que foi enviado, com o texto da opção no lugar do ID.
        $option = fn (string $field): ?string => isset($deal[$field]) ? ($options($field)[(string) $deal[$field]] ?? null) : null;
        $summary = [
            'Nome do deal' => $deal['TITLE'], 'Contato' => $name, 'Telefone' => $phone, 'E-mail' => $email, 'Endereço' => $contact['ADDRESS'], 'CPF' => $cpf, 'RG' => $rg,
            'Pipeline' => (string) $settings->category_id, 'Fase' => $settings->stage_id, 'Fonte' => $settings->source_id, 'Responsável' => $settings->responsible_id !== null ? (string) $settings->responsible_id : null,
            'Valor da fatura' => $value !== null ? 'R$ '.number_format($value, 2, ',', '.') : null, 'Tipo de Cliente' => $option(self::CLIENT_TYPE), 'Grupo Tarifário' => $option(self::TARIFF),
            'Distribuidora' => $option(self::DISTRIBUTOR), 'Estado' => $option(self::STATE), 'Código do cliente' => $code, 'Academia Allp Fit' => $option(self::UNIT),
        ];

        return ['name' => $name, 'phone' => $phone, 'email' => $email, 'contact' => $filled($contact), 'deal' => $filled($deal),
            'summary' => array_filter($summary, fn ($v) => $v !== null && $v !== ''), 'pending' => $pending];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<int|string, string>
     */
    private static function options(array $fields, string $field): array
    {
        $options = [];
        foreach ((array) ($fields[$field]['items'] ?? []) as $item) {
            $options[(string) $item['ID']] = (string) $item['VALUE'];
        }

        return $options;
    }
}
