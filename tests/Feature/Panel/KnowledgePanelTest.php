<?php

use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Jobs\IndexKnowledgeVersionJob;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Panel;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    Queue::fake();
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->admin = Panel::user(Role::Admin);
    $this->base = '/painel/'.$this->tenant->slug.'/conhecimento';
});

it('cadastra documento, indexa, aprova, cria nova versão e aposenta pelo painel', function () {
    $this->actingAs($this->admin)->post($this->base, ['title' => 'FAQ', 'category' => 'faq', 'content' => "# Pagamento\n\nBoleto ou Pix."])->assertRedirect();
    Queue::assertPushed(IndexKnowledgeVersionJob::class);

    [$document, $version] = $this->asTenant($this->tenant, fn () => [KnowledgeDocument::query()->sole(), KnowledgeDocumentVersion::query()->sole()]);
    $this->asTenant($this->tenant, fn () => app(KnowledgeIndexer::class)->index($version));

    $this->get("{$this->base}/{$document->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Knowledge/Index')
        ->has('documents', 1)
        ->where('selected.versions.0.status', KnowledgeDocumentVersion::INDEXED));

    $this->post("{$this->base}/versoes/{$version->id}/aprovar")->assertSessionHas('status');
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::APPROVED)
        ->and($version->fresh()->approved_by)->toBe('painel:'.$this->admin->email);

    $this->post($this->base, ['document_id' => $document->id, 'title' => 'FAQ', 'category' => 'faq', 'content' => "# Pagamento\n\nBoleto, Pix ou cartão."]);
    expect($this->asTenant($this->tenant, fn () => KnowledgeDocumentVersion::query()->count()))->toBe(2);

    $this->post("{$this->base}/versoes/{$version->id}/aposentar")->assertSessionHas('status');
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::RETIRED)
        ->and(AuditLog::query()->where('action', 'knowledge')->count())->toBe(4);

    $this->post($this->base, ['title' => 'X', 'category' => 'Categoria Ruim', 'content' => 'x'])->assertSessionHasErrors('category');
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant))->post($this->base, ['title' => 'X', 'category' => 'faq', 'content' => 'x'])->assertForbidden();
});
