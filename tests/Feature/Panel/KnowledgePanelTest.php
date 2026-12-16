<?php

use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Filament\Resources\Knowledge\Pages\ListKnowledge;
use App\Filament\Resources\Knowledge\Pages\ViewKnowledge;
use App\Filament\Resources\Knowledge\RelationManagers\VersionsRelationManager as KnowledgeVersions;
use App\Jobs\IndexKnowledgeVersionJob;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Panel;

use function Pest\Livewire\livewire;

beforeEach(function () {
    ['tenant' => $this->tenant, 'client' => $this->client] = $this->makeClient();
    $this->actingAs($this->admin = Panel::user(Role::Admin));
    Panel::enter($this->tenant);
});

it('cadastra documento, indexa, aprova e aposenta pelo painel', function () {
    livewire(ListKnowledge::class)
        ->callAction('newDocument', ['title' => 'FAQ', 'category' => 'faq', 'content' => "# Pagamento\n\nBoleto ou Pix."])
        ->assertHasNoActionErrors();
    Queue::assertPushed(IndexKnowledgeVersionJob::class);

    $version = KnowledgeDocumentVersion::query()->sole();
    app(KnowledgeIndexer::class)->index($version);
    $document = KnowledgeDocument::query()->sole();
    $rm = fn () => livewire(KnowledgeVersions::class, ['ownerRecord' => $document, 'pageClass' => ViewKnowledge::class]);

    $rm()->callAction(TestAction::make('approve')->table($version->fresh()));
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::APPROVED)
        ->and($version->fresh()->approved_by)->toBe('painel:'.$this->admin->email);

    $rm()->callAction(TestAction::make('retire')->table($version->fresh()));
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::RETIRED)
        ->and(AuditLog::query()->where('action', 'knowledge')->count())->toBe(3);
});
