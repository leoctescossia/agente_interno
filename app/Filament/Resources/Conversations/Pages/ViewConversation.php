<?php

namespace App\Filament\Resources\Conversations\Pages;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Exceptions\InvalidConversationTransition;
use App\Domain\Conversation\HandoffService;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\PanelFormat;
use App\Domain\Panel\PiiMasker;
use App\Domain\Panel\StateEditor;
use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Support\PanelUser;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * Detalhe da conversa. Dados pessoais aparecem mascarados; revelar exige `can_reveal_pii`,
 * motivo e gera auditoria, e vale só enquanto esta página estiver aberta.
 *
 * @property Conversation $record
 */
class ViewConversation extends ViewRecord
{
    protected static string $resource = ConversationResource::class;

    public bool $revealPii = false;

    public function getTitle(): string
    {
        return $this->record->conversation_key;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Resumo')->columns(4)->schema([
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (ConversationStatus $state) => $state->value)
                    ->color(fn (ConversationStatus $state) => ConversationResource::statusColor($state)),
                TextEntry::make('etapa')->state(fn () => $this->state()->etapa() ?? '—'),
                TextEntry::make('fluxo')->label('Versão do fluxo')->state(fn () => $this->flowVersion()?->label() ?? '—'),
                TextEntry::make('cost_total_micros')->label('Custo total')->formatStateUsing(fn (?int $state) => PanelFormat::cost($state)),
                TextEntry::make('last_inbound_at')->label('Última mensagem do cliente')->dateTime('d/m/Y H:i:s')->placeholder('—'),
                TextEntry::make('last_outbound_at')->label('Última resposta')->dateTime('d/m/Y H:i:s')->placeholder('—'),
                TextEntry::make('apiClient.name')->label('Cliente de API')->placeholder('—'),
                TextEntry::make('shadow')->label('Modo sombra')->formatStateUsing(fn (bool $state) => $state ? 'sim' : 'não'),
            ]),
            Grid::make(['default' => 1, 'xl' => 2])->columnSpanFull()->schema([
                Section::make('Linha do tempo')
                    ->description(fn () => $this->revealPii ? 'Dados pessoais revelados (registrado na auditoria).' : 'CPF, CNPJ, e-mail e telefone aparecem mascarados.')
                    ->schema([View::make('filament.conversations.timeline')->viewData(fn () => ['items' => $this->timeline()])]),
                Section::make('Estado')
                    ->description(fn () => 'Versão '.$this->state()->version.' do estado')
                    ->schema([View::make('filament.conversations.state')->viewData(fn () => $this->stateView())]),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->revealAction(),
            ActionGroup::make([
                $this->editFieldAction(),
                $this->removeFieldAction(),
                $this->setStepAction(),
            ])->label('Editar estado')->icon(Heroicon::OutlinedPencilSquare)->button()
                ->visible(fn () => PanelUser::get()->canOperate()),
            $this->handoffAction(),
            $this->resumeAction(),
        ];
    }

    private function revealAction(): Action
    {
        return Action::make('revealPii')
            ->label(fn () => $this->revealPii ? 'Ocultar dados pessoais' : 'Revelar dados pessoais')
            ->icon(fn () => $this->revealPii ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn () => PanelUser::get()->can_reveal_pii)
            ->schema(fn () => $this->revealPii ? [] : [
                Textarea::make('reason')->label('Motivo')->required()->maxLength(500),
            ])
            ->action(function (array $data, AuditLogger $audit) {
                if ($this->revealPii) {
                    $this->revealPii = false;

                    return;
                }
                $audit->log(AuditLogger::REVEAL_PII, $this->record, null, null, $data['reason']);
                $this->revealPii = true;
            });
    }

    private function editFieldAction(): Action
    {
        return Action::make('editField')
            ->label('Alterar campo')
            ->icon(Heroicon::OutlinedPencil)
            ->schema(fn () => [
                Select::make('campo')->options($this->fieldOptions())->required()->searchable(),
                TextInput::make('valor')->required()->maxLength(1000)
                    ->helperText('Validado pelo schema do fluxo (tipo, formato, CPF, e-mail…).'),
                Select::make('fonte')->options([Fonte::Confirmado->value => 'confirmado pelo cliente', Fonte::Externo->value => 'externo (sistema/atendente)'])
                    ->default(Fonte::Confirmado->value)->required(),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(fn (array $data, StateEditor $editor) => $this->runEdit(
                fn () => $editor->setField($this->record, $data['campo'], $data['valor'], Fonte::from($data['fonte']), $data['reason'], PanelUser::get()),
            ));
    }

    private function removeFieldAction(): Action
    {
        return Action::make('removeField')
            ->label('Apagar campo')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->schema(fn () => [
                Select::make('campo')->options(array_combine(array_keys($this->state()->dados), array_keys($this->state()->dados)) ?: [])->required(),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(fn (array $data, StateEditor $editor) => $this->runEdit(
                fn () => $editor->removeField($this->record, $data['campo'], $data['reason'], PanelUser::get()),
            ));
    }

    private function setStepAction(): Action
    {
        return Action::make('setStep')
            ->label('Mudar etapa')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->schema(fn () => [
                Select::make('etapa')->options($this->stepOptions())->default($this->state()->etapa())->required(),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(fn (array $data, StateEditor $editor) => $this->runEdit(
                fn () => $editor->setStep($this->record, $data['etapa'], $data['reason'], PanelUser::get()),
            ));
    }

    private function handoffAction(): Action
    {
        return Action::make('handoff')
            ->label('Transferir para humano')
            ->icon(Heroicon::OutlinedUser)
            ->color('warning')
            ->visible(fn () => PanelUser::get()->canOperate() && ! in_array($this->record->status, [ConversationStatus::Humano, ConversationStatus::Encerrada], true))
            ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(200)])
            ->action(function (array $data, HandoffService $handoffs, AuditLogger $audit) {
                try {
                    $handoffs->handoff($this->record, $data['reason'], PanelUser::get()->email, HandoffService::SOURCE_PANEL);
                } catch (InvalidConversationTransition $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                $audit->log(AuditLogger::HANDOFF, $this->record, null, null, $data['reason']);
                $this->record->refresh();
                Notification::make()->success()->title('Conversa com atendente humano: o bot silenciou.')->send();
            });
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Devolver ao bot')
            ->icon(Heroicon::OutlinedCpuChip)
            ->color('success')
            ->visible(fn () => PanelUser::get()->canOperate() && $this->record->status === ConversationStatus::Humano)
            ->schema([
                Toggle::make('reply_now')->label('Responder agora às mensagens recebidas durante o atendimento humano'),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(function (array $data, HandoffService $handoffs, AuditLogger $audit) {
                $handoffs->resume($this->record, (bool) $data['reply_now'], $data['reason'], HandoffService::SOURCE_PANEL);
                $audit->log(AuditLogger::RESUME, $this->record, null, ['reply_now' => (bool) $data['reply_now']], $data['reason']);
                $this->record->refresh();
                Notification::make()->success()->title('Conversa devolvida ao bot.')->send();
            });
    }

    /** @param callable(): void $edit */
    private function runEdit(callable $edit): void
    {
        try {
            $edit();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Estado não alterado')->body($e->getMessage())->send();

            return;
        }
        $this->cachedState = null;
        Notification::make()->success()->title('Estado atualizado (registrado na auditoria).')->send();
    }

    private ?ConversationState $cachedState = null;

    private function state(): ConversationState
    {
        return $this->cachedState ??= app(StateRepository::class)->load($this->record);
    }

    private function flowVersion(): ?FlowVersion
    {
        $id = $this->state()->flowVersionId ?? $this->record->flow_version_id;

        return $id !== null ? FlowVersion::query()->find($id) : null;
    }

    /** @return array<string, string> */
    private function fieldOptions(): array
    {
        $fields = $this->flowVersion()?->flow()->fields() ?? [];
        $options = [];
        foreach ($fields as $campo => $definition) {
            $options[$campo] = $campo.(isset($definition['description']) ? ' — '.$definition['description'] : '');
        }

        return $options;
    }

    /** @return array<string, string> */
    private function stepOptions(): array
    {
        $options = [];
        foreach ($this->flowVersion()?->flow()->stepTitles() ?? [] as $id => $title) {
            $options[$id] = $title !== '' ? "$id — $title" : $id;
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private function stateView(): array
    {
        $state = $this->state();
        $fields = $this->flowVersion()?->flow()->fields() ?? [];
        $rows = [];
        foreach ($state->dados as $campo => $envelope) {
            $pii = PiiMasker::isPii($fields, $campo);
            $rows[] = [
                'campo' => $campo,
                'valor' => $pii && ! $this->revealPii ? PiiMasker::value($envelope['valor'] ?? null) : PanelFormat::json($envelope['valor'] ?? null),
                'pii' => $pii,
                'fonte' => $envelope['fonte'] ?? '—',
                'confianca' => $envelope['confianca'] ?? null,
                'confirmado_em' => $envelope['confirmado_em'] ?? null,
            ];
        }

        $core = $state->core;
        if (! $this->revealPii) {
            unset($core['documentos']); // detalhes de documentos só com dados revelados
        }

        return ['rows' => $rows, 'core' => PanelFormat::json($core), 'hasDocuments' => ! $this->revealPii && isset($state->core['documentos'])];
    }

    /** @return list<array<string, mixed>> */
    private function timeline(): array
    {
        $messages = Message::query()->where('conversation_id', $this->record->id)
            ->with('attachments')
            ->orderBy('created_at')->orderBy('seq')->orderBy('part')
            ->limit(500)->get();

        $user = PanelUser::get();

        return array_values($messages->map(fn (Message $m) => [
            'direction' => $m->direction,
            'role' => $m->role,
            'text' => $this->revealPii ? (string) $m->content : PiiMasker::text((string) $m->content),
            'seq' => $m->seq,
            'status' => $m->status?->value,
            'at' => $m->created_at->format('d/m/Y H:i:s'),
            'shadow' => $m->shadow,
            'attachments' => array_values($m->attachments->map(fn (MessageAttachment $a) => [
                'id' => $a->id,
                'kind' => $a->kind,
                'mime' => $a->detected_mime ?? $a->declared_mime,
                'status' => $a->status,
                'problem' => $a->problem,
                'previewUrl' => $a->storage_path !== null && $a->status !== 'purged' ? AttachmentPreviewController::signedUrl($a, $user) : null,
            ])->all()),
        ])->all());
    }
}
