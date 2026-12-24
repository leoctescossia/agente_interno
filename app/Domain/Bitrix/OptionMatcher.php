<?php

namespace App\Domain\Bitrix;

use Illuminate\Support\Str;

/**
 * Acha a opção de uma lista do Bitrix24 que corresponde ao que o cliente disse ou a fatura traz. O campo
 * de lista só aceita o ID da opção. Na dúvida entre duas opções devolve null: melhor o campo vazio e
 * apontado à equipe do que o valor errado.
 *
 * Opções: ID → texto, como vêm de `crm.deal.fields`.
 */
final class OptionMatcher
{
    private const STATES = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    /** Razões sociais e nomes antigos → nome da lista. */
    private const DISTRIBUTORS = [
        'ELETROPAULO' => 'ENEL', 'COELCE' => 'ENEL', 'COMPANHIA ENERGETICA DO CEARA' => 'ENEL', 'AMPLA' => 'ENEL',
        'COMPANHIA ENERGETICA DO RIO GRANDE DO NORTE' => 'COSERN', 'COMPANHIA DE ELETRICIDADE DO ESTADO DA BAHIA' => 'COELBA',
        'NEOENERGIA PERNAMBUCO' => 'CELPE', 'COMPANHIA ENERGETICA DE PERNAMBUCO' => 'CELPE',
        'COMPANHIA PAULISTA DE FORCA E LUZ' => 'CPFL PAULISTA', 'COMPANHIA PIRATININGA DE FORCA E LUZ' => 'CPFL PIRATININGA',
        'RIO GRANDE ENERGIA' => 'RGE', 'ESCELSA' => 'EDP', 'ESPIRITO SANTO DISTRIBUICAO' => 'EDP', 'BANDEIRANTE' => 'EDP',
        'CELG' => 'EQUATORIAL', 'CEMAR' => 'EQUATORIAL', 'CELPA' => 'EQUATORIAL', 'CENTRAIS ELETRICAS DE SANTA CATARINA' => 'CELESC',
    ];

    /** Grupos que aparecem junto do nome da distribuidora ("Neoenergia Coelba", "CEEE Equatorial"). */
    private const HOLDINGS = ['NEOENERGIA', 'EQUATORIAL'];

    /** Formas curtas do roteiro da Allp Fit → nome da lista. */
    private const UNITS = [
        'SHOPPING VALE' => 'Ipatinga Shopping Vale do Aço - MG', 'SHOPPING DO VALE' => 'Ipatinga Shopping Vale do Aço - MG', 'VALE' => 'Ipatinga Shopping Vale do Aço - MG',
        'CEL FABRICIANO' => 'Coronel Fabriciano - MG', 'CF' => 'Coronel Fabriciano - MG',
        'IPATINGA NOBRE' => 'Ipatinga Cidade Nobre - MG', 'IPATINGA CN' => 'Ipatinga Cidade Nobre - MG',
        'CRISTIANO MACHADO' => 'BH Cristiano Machado - MG', 'BH CRISTIANO' => 'BH Cristiano Machado - MG', 'BH CM' => 'BH Cristiano Machado - MG',
        'BH CM 2' => 'BH Cristiano Machado II - MG', 'BH CM2' => 'BH Cristiano Machado II - MG',
        'UDI' => 'Uberlândia - MG', 'JF' => 'Juíz de Fora - MG', 'PA MG' => 'Pouso Alegre - MG', 'VV' => 'Vila Velha - ES', 'SM ES' => 'São Mateus - ES',
        'LDA' => 'Londrina - PR', 'SALVADOR AREIA' => 'Caminho de Areia - Salvador - BA', 'CG MS' => 'Campo Grande - MS', 'JACA' => 'Jacarepaguá - RJ',
        'GYN' => 'Goiânia - GO', 'CAPIM MACIO' => 'Natal - RN', 'LAURO FREITAS' => 'Lauro de Freitas - BA', 'LF BA' => 'Lauro de Freitas - BA',
        'RP SP' => 'Ribeirão Preto - SP', 'SJRP' => 'São José do Rio Preto - SP', 'VC BA' => 'Vitória da Conquista - BA',
    ];

    /** @param array<int|string, string> $options */
    public static function state(?string $value, array $options): ?string
    {
        $value = self::norm($value);
        foreach ($options as $id => $label) {
            [$code, $name] = array_pad(explode(' - ', $label, 2), 2, '');
            if ($value !== '' && ($value === self::norm($code) || $value === self::norm($name))) {
                return (string) $id;
            }
        }

        return null;
    }

    /** @param array<int|string, string> $options */
    public static function tariff(?string $group, ?string $class, array $options): ?string
    {
        $class = self::norm($class);
        $code = match (true) {
            preg_match('/\bA(\d|S)?\b/', self::norm($group)) === 1 => null, // alta tensão não tem opção na lista
            preg_match('/\bB\s?([123])\b/', self::norm($group), $m) === 1 => 'B'.$m[1],
            str_contains($class, 'RESIDENCIAL') => 'B1',
            str_contains($class, 'RURAL') => 'B2',
            str_contains($class, 'COMERCIA') || str_contains($class, 'INDUSTRIA') => 'B3',
            default => null,
        };

        return $code === null ? null : self::startingWith($code, $options);
    }

    /** @param array<int|string, string> $options */
    public static function distributor(?string $value, array $options): ?string
    {
        $text = ' '.self::norm($value).' ';
        $found = [];
        foreach ($options as $id => $label) {
            if (str_contains($text, ' '.self::norm($label).' ')) {
                $found[(string) $id] = self::norm($label);
            }
        }
        foreach (self::DISTRIBUTORS as $alias => $name) {
            $id = str_contains($text, " $alias ") ? self::exact($name, $options) : null;
            if ($id !== null) {
                $found[$id] = $name;
            }
        }
        // O nome da distribuidora vale mais que o do grupo dono dela.
        if (count($found) > 1) {
            $found = array_diff($found, self::HOLDINGS);
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /** @param array<int|string, string> $options */
    public static function unit(?string $value, array $options): ?string
    {
        $full = self::norm($value);
        $full = trim((string) preg_replace('/\b(ALLP ?FIT|ALL ?P ?FIT|ACADEMIA|UNIDADE)\b\s*/', '', $full));
        if ($full === '') {
            return null;
        }
        if (($id = self::exact($full, $options)) !== null) {
            return $id;
        }
        [$base, $state] = self::splitState($full);
        foreach ([$full, $base] as $form) {
            $alias = self::UNITS[$form] ?? null;
            if ($alias !== null && ($state === null || $state === self::splitState(self::norm($alias))[1])) {
                return self::exact($alias, $options);
            }
        }

        // Só unidades do estado informado; sem estado, todas.
        $bases = [];
        foreach ($options as $id => $label) {
            [$name, $uf] = self::splitState(self::norm($label));
            if ($state === null || $uf === null || $uf === $state) {
                $bases[(string) $id] = self::numerals($name);
            }
        }
        $wanted = self::numerals($base);
        $same = array_keys($bases, $wanted, true);
        if ($same !== []) {
            return count($same) === 1 ? (string) $same[0] : null;
        }

        // Nome parcial: todas as palavras ditas estão no nome da unidade.
        $words = explode(' ', $wanted);
        $partial = array_keys(array_filter($bases, fn (string $b) => array_diff($words, explode(' ', $b)) === []));
        if ($partial !== []) {
            return count($partial) === 1 && mb_strlen($wanted) >= 4 ? (string) $partial[0] : null;
        }

        // Erro de digitação: números precisam bater ("Itabuna 2" nunca vira "Itabuna").
        $limit = strlen($wanted) >= 9 ? 2 : 1;
        $digits = preg_replace('/\D/', '', $wanted);
        $near = array_keys(array_filter($bases, fn (string $b) => strlen($wanted) >= 5 && preg_replace('/\D/', '', $b) === $digits && levenshtein($wanted, $b) <= $limit));

        return count($near) === 1 ? (string) $near[0] : null;
    }

    /** @param array<int|string, string> $options */
    public static function startingWith(string $prefix, array $options): ?string
    {
        foreach ($options as $id => $label) {
            if (str_starts_with(self::norm($label), self::norm($prefix))) {
                return (string) $id;
            }
        }

        return null;
    }

    /** @param array<int|string, string> $options */
    private static function exact(string $value, array $options): ?string
    {
        foreach ($options as $id => $label) {
            if (self::norm($label) === self::norm($value)) {
                return (string) $id;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string|null} nome sem o estado no fim, e o estado */
    private static function splitState(string $name): array
    {
        if (preg_match('/^(.+) ([A-Z]{2})$/', $name, $m) === 1 && in_array($m[2], [...self::STATES, 'BH'], true)) {
            return [$m[1], $m[2] === 'BH' ? 'MG' : $m[2]];
        }

        return [$name, null];
    }

    private static function numerals(string $name): string
    {
        return (string) preg_replace(['/\bIII\b/', '/\bII\b/', '/\bI\b/'], ['3', '2', '1'], $name);
    }

    private static function norm(?string $text): string
    {
        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii((string) $text))));
    }
}
