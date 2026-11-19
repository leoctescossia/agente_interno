<?php

namespace App\Filament\Pages;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\Simulator as SimulatorService;
use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Support\PanelUser;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use UnitEnum;

/**
 * Chat de teste que usa o mesmo pipeline da API (§15). Precisa do Horizon rodando (fila `turns`).
 * Conversas do simulador ficam na lista de conversas com a conta `simulador:`.
 */
class Simulator extends Page
{
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = 'Operação';

    protected static ?string $navigationLabel = 'Simulador';

    protected static ?string $title = 'Simulador';

    protected string $view = 'filament.pages.simulator';

    public string $conversationKey = '';

    public string $text = '';

    /** @var TemporaryUploadedFile|null */
    public $upload = null;

    public static function canAccess(): bool
    {
        return PanelUser::canOperate();
    }

    public function mount(): void
    {
        $this->conversationKey = SimulatorService::newConversationKey();
    }

    public function newConversation(): void
    {
        $this->conversationKey = SimulatorService::newConversationKey();
        $this->reset('text', 'upload');
    }

    public function send(SimulatorService $simulator): void
    {
        $this->validate([
            'text' => ['nullable', 'string', 'max:'.config('ane.messages.max_text_chars')],
            'upload' => ['nullable', 'file', 'max:'.(int) ceil((int) config('ane.media.max_upload_bytes') / 1024)],
        ]);
        if (blank($this->text) && $this->upload === null) {
            throw ValidationException::withMessages(['text' => 'Escreva uma mensagem ou anexe um arquivo.']);
        }

        $simulator->send($this->conversationKey, $this->text, $this->upload, PanelUser::get());
        $this->reset('text', 'upload');
    }

    public function conversation(): ?Conversation
    {
        return Conversation::query()->where('conversation_key', $this->conversationKey)->first();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $conversation = $this->conversation();
        $messages = $conversation === null ? collect() : Message::query()->where('conversation_id', $conversation->id)
            ->with('attachments')->orderBy('created_at')->orderBy('seq')->orderBy('part')->get();
        $lastTurn = $conversation === null ? null : Turn::query()->where('conversation_id', $conversation->id)
            ->where('dry_run', false)->orderByDesc('created_at')->first();

        return [
            'conversation' => $conversation,
            'messages' => $messages,
            'etapa' => $conversation !== null ? app(StateRepository::class)->load($conversation)->etapa() : null,
            'lastTurn' => $lastTurn,
            'detailUrl' => $conversation !== null ? ConversationResource::getUrl('view', ['record' => $conversation->id]) : null,
            'waiting' => $lastTurn !== null && ! $lastTurn->status->isFinal(),
        ];
    }
}
