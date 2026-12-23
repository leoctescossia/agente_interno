<?php

use App\Domain\Media\Fetch\SsrfGuard;
use App\Domain\Media\FileTypeDetector;
use App\Domain\Media\Image\MetadataStripper;
use App\Domain\Media\NameMatcher;
use App\Domain\Media\Validation\DocumentValidator;
use App\Domain\Support\Parameters\ParameterSnapshot;
use App\Domain\Support\Validators\BrDates;
use App\Domain\Support\Validators\Cnpj;
use Illuminate\Support\Carbon;
use Tests\Support\SyntheticMedia as S;

it('detecta o tipo real pelos magic bytes, não pela extensão', function (string $bytes, ?string $mime) {
    expect((new FileTypeDetector)->detect($bytes))->toBe($mime);
})->with([
    'jpeg' => [fn () => S::jpeg(S::card()), 'image/jpeg'],
    'png' => [fn () => S::png(S::card()), 'image/png'],
    'webp' => ["RIFF\x00\x00\x00\x00WEBPVP8 ", 'image/webp'],
    'heic' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00", 'image/heic'],
    'pdf' => [fn () => S::textPdf([['oi']]), 'application/pdf'],
    'gif não suportado' => ['GIF89a....', null],
    'texto' => ['olá, sou um .pdf de mentira', null],
]);

it('bloqueia destinos internos (SSRF) e aceita IP público', function (string $ip, bool $public) {
    expect(SsrfGuard::isPublic($ip))->toBe($public);
})->with([
    ['8.8.8.8', true], ['2001:4860:4860::8888', true],
    ['10.0.0.5', false], ['192.168.1.1', false], ['172.16.0.1', false], ['127.0.0.1', false],
    ['169.254.169.254', false], ['100.64.0.1', false], ['0.0.0.0', false], ['224.0.0.1', false],
    ['::1', false], ['fc00::1', false], ['fe80::1', false], ['::ffff:10.0.0.1', false],
]);

it('confere nomes com normalização, nome do meio ausente e abreviação', function (string $a, string $b, string $result) {
    $params = new ParameterSnapshot(['nomes.limiar_igual' => 0.97, 'nomes.limiar_provavelmente_igual' => 0.85]);

    expect((new NameMatcher)->compare($a, $b, $params)['resultado'])->toBe($result);
})->with([
    ['Maria da Silva Souza', 'MARIA DA SILVA SOUZA', 'igual'],
    ['José dos Santos', 'Jose Santos', 'igual'],
    ['Maria Aparecida da Silva Souza', 'Maria Silva Souza', 'provavelmente_igual'],
    ['Maria A. Souza', 'Maria Aparecida Souza', 'provavelmente_igual'],
    ['Maria da Silva', 'João Pereira', 'diferente'],
    ['Maria Souza', 'Mariana Souza Lima', 'diferente'],
]);

it('valida CNPJ numérico e alfanumérico e lê datas e meses de referência', function () {
    expect(Cnpj::isValid('11.222.333/0001-81'))->toBeTrue()
        ->and(Cnpj::isValid('12.ABC.345/01DE-35'))->toBeTrue()
        ->and(Cnpj::isValid('12.ABC.345/01DE-36'))->toBeFalse()
        ->and(BrDates::month('10/2026')?->format('Y-m'))->toBe('2026-10')
        ->and(BrDates::month('OUT/2026')?->format('Y-m'))->toBe('2026-10')
        ->and(BrDates::month('outubro de 2026')?->format('Y-m'))->toBe('2026-10')
        ->and(BrDates::month('13/2026'))->toBeNull()
        ->and(BrDates::date('31/02/2026'))->toBeNull()
        ->and(BrDates::date('05/03/2030')?->toDateString())->toBe('2030-03-05');
});

it('valida campos de fatura e identidade, incluindo idade máxima quando o fluxo define', function () {
    $v = new DocumentValidator;
    $today = Carbon::parse('2026-11-16');
    $f = fn (array $values) => array_map(fn ($x) => ['valor' => $x, 'confianca' => 0.9, 'legivel' => true], $values);

    $invoice = $v->validate('fatura_energia', $f(['titular_documento' => '529.982.247-25', 'mes_referencia' => '06/2026', 'vencimento' => '10/07/2026', 'valor_total' => '245,90']), $today, 3);
    expect($invoice)->not->toHaveKey('titular_documento')
        ->and($invoice['idade_fatura']['ok'])->toBeFalse()
        ->and($invoice['coerencia_vencimento']['ok'])->toBeTrue()
        ->and($invoice['valor_total']['ok'])->toBeTrue();

    expect($v->validate('fatura_energia', $f(['mes_referencia' => '06/2026']), $today, null))->not->toHaveKey('idade_fatura');

    $identity = $v->validate('documento_identidade', $f(['cpf' => '123.456.789-00', 'validade' => '01/01/2026']), $today, null);
    expect($identity['cpf']['ok'])->toBeFalse()->and($identity['validade']['ok'])->toBeFalse();
});

it('cruza com o texto do PDF: confirma o que está no texto e rebaixa o que diverge', function () {
    $fields = ['unidade_consumidora' => ['valor' => '123.456.789', 'confianca' => 0.9, 'legivel' => true], 'titular_nome' => ['valor' => 'Fulano Diferente', 'confianca' => 0.8, 'legivel' => true]];
    $defs = ['unidade_consumidora' => ['descricao' => '', 'tipo' => 'codigo'], 'titular_nome' => ['descricao' => '', 'tipo' => 'nome']];

    $out = (new DocumentValidator)->crossCheck($fields, $defs, "Titular: MARIA DE TESTE\nUnidade consumidora 123456789", 0.5);

    expect($out['unidade_consumidora']['confirmado_por_texto'])->toBeTrue()
        ->and($out['unidade_consumidora']['confianca'])->toBe(0.9)
        ->and($out['titular_nome']['divergente_do_texto'])->toBeTrue()
        ->and($out['titular_nome']['confianca'])->toBe(0.4);
});

it('confirma campo multilinha/multicoluna quando cada trecho aparece no texto do PDF', function () {
    $fields = [
        'endereco' => ['valor' => "EST MUN JOSE CANDIDO PEREIRA 300\nLOTEAMENTO RESIDENCIAL ANDRADE /\nPINDAMONHANGABA - SP\nCEP: 12400-000", 'confianca' => 0.99, 'legivel' => true],
        'indicacao_debito' => ['valor' => 'REAVISO DE DÉBITO; Multa Ref.: Set/26; Juros de Mora Ref.: Set/26', 'confianca' => 0.99, 'legivel' => true],
    ];
    $defs = ['endereco' => ['descricao' => '', 'tipo' => 'texto'], 'indicacao_debito' => ['descricao' => '', 'tipo' => 'texto']];
    $text = "ALESSANDRA TEBERGA PIORINO\nEST MUN JOSÉ CANDIDO PEREIRA 300\n0.000.642.324.004-87\nLOTEAMENTO RESIDENCIAL ANDRADE /\nPINDAMONHANGABA - SP\nCEP: 12400-000\nREAVISO DE DÉBITO\nMulta Ref.: Set/26\nJuros de Mora Ref.: Set/26";

    $out = (new DocumentValidator)->crossCheck($fields, $defs, $text, 0.5);

    expect($out['endereco']['confirmado_por_texto'])->toBeTrue()
        ->and($out['endereco']['confianca'])->toBe(0.99)
        ->and($out['indicacao_debito']['confirmado_por_texto'])->toBeTrue()
        ->and($out['indicacao_debito']['confianca'])->toBe(0.99);
});

it('confirma o endereço que o modelo juntou com vírgulas, sem aceitar número diferente (D-168)', function () {
    $text = "RUA DAS FLORES 40\nVILA NOVA / MOGI DAS CRUZES - SP      0.000.111.222.333-44\nCEP: 08000-000";
    $check = fn (string $value) => (new DocumentValidator)->crossCheck(['endereco' => ['valor' => $value, 'confianca' => 0.94]], ['endereco' => ['tipo' => 'texto']], $text, 0.5)['endereco'];

    expect($check('RUA DAS FLORES, 40, VILA NOVA, MOGI DAS CRUZES')['confianca'])->toBe(0.94)
        ->and($check('RUA DAS FLORES 4, VILA NOVA, MOGI DAS CRUZES')['confianca'])->toBe(0.47)
        ->and($check('RUA DAS PEDRAS, 40, VILA NOVA')['confianca'])->toBe(0.47);
});

it('total sem ponto de milhar confere com o PDF (D-169)', function () {
    $out = (new DocumentValidator)->crossCheck(['valor_total' => ['valor' => '1132,53', 'confianca' => 0.9]], ['valor_total' => ['tipo' => 'valor']], 'TOTAL A PAGAR R$ 1.132,53', 0.5);

    expect($out['valor_total']['confianca'])->toBe(0.9);
});

it('campo `resumo` (montado pelo modelo) não é conferido nem penalizado pelo texto do PDF', function () {
    $fields = ['historico_consumo' => ['valor' => 'NOV26: 318 (33); OUT26: 342 (30)', 'confianca' => 0.93, 'legivel' => true]];
    $defs = ['historico_consumo' => ['descricao' => '', 'tipo' => 'resumo']];

    $out = (new DocumentValidator)->crossCheck($fields, $defs, "HISTÓRICO DE CONSUMO\nNOV/26 318 33\nOUT/26 342 30", 0.5);

    expect($out['historico_consumo']['confianca'])->toBe(0.93)
        ->and($out['historico_consumo'])->not->toHaveKey('divergente_do_texto');
});

it('remove metadados sem perda (JPEG EXIF/GPS e PNG tEXt)', function () {
    $jpeg = S::jpegWithOrientation(S::card(), 6);
    $png = S::png(S::card(), ['GPS' => '-5.79,-35.20']);
    $stripper = new MetadataStripper;

    expect($jpeg)->toContain('GPS-FICTICIO')
        ->and($stripper->strip($jpeg, 'image/jpeg'))->not->toContain('Exif')->not->toContain('GPS-FICTICIO')
        ->and(imagecreatefromstring($stripper->strip($jpeg, 'image/jpeg')))->toBeInstanceOf(GdImage::class)
        ->and($stripper->strip($png, 'image/png'))->not->toContain('-5.79')
        ->and(imagecreatefromstring($stripper->strip($png, 'image/png')))->toBeInstanceOf(GdImage::class);
});
