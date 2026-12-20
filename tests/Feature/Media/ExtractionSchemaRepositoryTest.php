<?php

use App\Domain\Media\Models\ExtractionSchema;
use App\Domain\Media\Vision\ExtractionSchemaRepository;
use Tests\Support\MediaScenario;

it('o schema do núcleo acompanha o arquivo: versão antiga gravada vira inativa e a nova vale', function () {
    $s = MediaScenario::make($this, $this->makeClient());
    $s->as(function () {
        ExtractionSchema::create(['tenant_id' => null, 'document_type' => 'fatura_energia', 'version' => 1,
            'definition' => ['campos' => ['titular_nome' => ['descricao' => 'antigo']]], 'sha256' => 'antigo', 'active' => true]);

        $schema = app(ExtractionSchemaRepository::class)->get('fatura_energia');

        expect($schema->version)->toBe(2)
            ->and($schema->definition['campos'])->toHaveKeys(['baixa_renda', 'historico_consumo', 'cep'])
            ->and(ExtractionSchema::query()->where('version', 1)->value('active'))->toBeFalse()
            ->and(app(ExtractionSchemaRepository::class)->get('fatura_energia')->id)->toBe($schema->id); // sem mudança, sem versão nova
    });
});

it('o schema próprio do tenant tem prioridade sobre o do núcleo', function () {
    $s = MediaScenario::make($this, $this->makeClient());
    $s->as(function () use ($s) {
        $own = ExtractionSchema::create(['tenant_id' => $s->tenant->id, 'document_type' => 'fatura_energia', 'version' => 1,
            'definition' => ['campos' => ['titular_nome' => ['descricao' => 'do tenant']]], 'sha256' => 'tenant', 'active' => true]);

        expect(app(ExtractionSchemaRepository::class)->get('fatura_energia')->id)->toBe($own->id);
    });
});
