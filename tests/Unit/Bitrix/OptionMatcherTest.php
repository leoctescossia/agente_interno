<?php

use App\Domain\Bitrix\OptionMatcher;

/** Opções reais das listas do Bitrix24 (24/12/2026): ID → texto. */
function bitrixOptions(string $field): array
{
    $fields = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/bitrix_deal_fields.json'), true);

    return array_column($fields[$field]['items'], 'VALUE', 'ID');
}

it('acha a unidade da academia', function (?string $said, ?string $expected) {
    $options = bitrixOptions('UF_CRM_1761834580685');
    $id = OptionMatcher::unit($said, $options);
    expect($id === null ? null : $options[$id])->toBe($expected);
})->with([
    ['Joinville - SC', 'Joinville - SC'],
    ['joinville', 'Joinville - SC'],
    ['Allp Fit Joinvile', 'Joinville - SC'],
    ['Unidade Americana/SP', 'Americana - SP'],
    ['Tirol - BH', 'Tirol - MG'],
    ['Tirol', 'Tirol - MG'],
    ['Silveira', 'Silveira - BH'],
    ['Shopping do Vale - MG', 'Ipatinga Shopping Vale do Aço - MG'],
    ['Shopping Vale', 'Ipatinga Shopping Vale do Aço - MG'],
    ['Juiz de Fora', 'Juíz de Fora - MG'],
    ['JF MG', 'Juíz de Fora - MG'],
    ['Cel Fabriciano', 'Coronel Fabriciano - MG'],
    ['Itabuna', 'Itabuna - BA'],
    ['Itabuna 2', 'Itabuna 2 - BA'],
    ['Cidade Nova', 'Cidade Nova - MG'],
    ['Cidade Nobre', 'Ipatinga Cidade Nobre - MG'],
    ['BH Cristiano Machado - MG', 'BH Cristiano Machado - MG'],
    ['Cristiano Machado 2', 'BH Cristiano Machado II - MG'],
    ['Sorocaba 2', 'Sorocaba II - SP'],
    ['Vila Velha', 'Vila Velha - ES'],
    ['Glória', 'Glória - Vila Velha - ES'],
    ['Caminho de Areia', 'Caminho de Areia - Salvador - BA'],
    ['PA MG', 'Pouso Alegre - MG'],
    ['SJRP', 'São José do Rio Preto - SP'],
    ['Capim Macio', 'Natal - RN'],
    ['Vitoria da Conquista BA', 'Vitória da Conquista - BA'],
    // Na dúvida, nada: o campo fica vazio e a equipe é avisada.
    ['Sorocaba', null],
    ['Itaim Paulista', null],
    ['Ipatinga', null],
    ['Salvador', null],
    ['Itabuna 3', null],
    ['Goiânia - SP', null],
    ['Recife - PE', null],
    ['', null],
    [null, null],
]);

it('acha a distribuidora', function (?string $read, ?string $expected) {
    $options = bitrixOptions('UF_CRM_1747774036409');
    $id = OptionMatcher::distributor($read, $options);
    expect($id === null ? null : $options[$id])->toBe($expected);
})->with([
    ['CELESC', 'CELESC'],
    ['Celesc Distribuição S.A.', 'CELESC'],
    ['Neoenergia Cosern', 'COSERN'],
    ['NEOENERGIA COELBA', 'COELBA'],
    ['Neoenergia Pernambuco', 'CELPE'],
    ['Neoenergia Elektro', 'ELEKTRO'],
    ['Neoenergia Brasília', 'NEOENERGIA'],
    ['CEEE Equatorial', 'CEEE'],
    ['Equatorial Goiás', 'EQUATORIAL'],
    ['Enel Distribuição São Paulo', 'ENEL'],
    ['CPFL Paulista', 'CPFL PAULISTA'],
    ['CPFL Piratininga', 'CPFL PIRATININGA'],
    ['EDP Espírito Santo', 'EDP'],
    ['Energisa Paraíba', 'ENERGISA'],
    ['RGE Sul', 'RGE'],
    ['CPFL', null],
    ['CPFL Santa Cruz', null],
    ['Amazonas Energia', null],
    [null, null],
]);

it('acha o estado e o grupo tarifário', function () {
    $states = bitrixOptions('UF_CRM_1727896461865');
    expect($states[OptionMatcher::state('SC', $states)])->toBe('SC - SANTA CATARINA')
        ->and($states[OptionMatcher::state('São Paulo', $states)])->toBe('SP - SÃO PAULO')
        ->and(OptionMatcher::state('XX', $states))->toBeNull();

    $groups = bitrixOptions('UF_CRM_1727896539465');
    expect(OptionMatcher::tariff('B1', null, $groups))->toBe('66')
        ->and(OptionMatcher::tariff('Grupo B Subgrupo B3', null, $groups))->toBe('118')
        ->and(OptionMatcher::tariff('B', 'RESIDENCIAL NORMAL', $groups))->toBe('66')
        ->and(OptionMatcher::tariff(null, 'Comercial', $groups))->toBe('118')
        ->and(OptionMatcher::tariff('A4', 'Comercial', $groups))->toBeNull()
        ->and(OptionMatcher::tariff(null, null, $groups))->toBeNull();
});
