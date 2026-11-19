<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Panel\DryRunner;
use App\Domain\Panel\PanelFormat;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Turnos da conversa: interpretação, decisão, parâmetros, custo e erro. Origem do dry-run. */
class TurnsRelationManager extends RelationManager
{
    protected static string $relationship = 'turns';

    protected static ?string $title = 'Turnos';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->poll(fn () => Turn::query()->where('conversation_id', $this->getOwnerRecord()->getKey())
                ->where('dry_run', true)->whereNull('finished_at')->where('created_at', '>', now()->subMinutes(5))->exists() ? '3s' : null)
            ->columns([
                TextColumn::make('created_at')->label('Quando')->dateTime('d/m/Y H:i:s'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (TurnStatus $state, Turn $record) => $record->dry_run ? ($record->finished_at === null ? 'dry-run em execução' : 'dry-run') : $state->value)
                    ->color(fn (TurnStatus $state, Turn $record) => $record->dry_run ? 'info' : match ($state) {
                        TurnStatus::Committed => 'success',
                        TurnStatus::Superseded, TurnStatus::Discarded => 'gray',
                        default => 'warning',
                    }),
                TextColumn::make('mensagens')->label('Mensagens')->state(fn (Turn $r) => $r->input_from_seq === $r->input_to_seq ? "#{$r->input_from_seq}" : "#{$r->input_from_seq}–#{$r->input_to_seq}"),
                TextColumn::make('classe')->label('Interpretação')->state(fn (Turn $r) => isset($r->interpretation['classe_resposta'])
                    ? $r->interpretation['classe_resposta'].' ('.number_format((float) ($r->interpretation['confianca'] ?? 0), 2, ',', '').')' : '—'),
                TextColumn::make('etapa')->label('Etapa final')->state(fn (Turn $r) => $r->decision['etapa'] ?? '—'),
                TextColumn::make('cost_micros')->label('Custo')->formatStateUsing(fn (?int $state) => PanelFormat::cost($state)),
                TextColumn::make('latency_ms')->label('Latência')->formatStateUsing(fn (?int $state) => $state !== null ? number_format($state / 1000, 1, ',', '').' s' : '—'),
                IconColumn::make('error')->label('Erro')->boolean()->state(fn (Turn $r) => $r->error !== null)
                    ->trueColor('danger')->falseColor('gray')->trueIcon(Heroicon::OutlinedExclamationTriangle)->falseIcon(Heroicon::OutlinedMinus),
            ])
            ->filters([
                TernaryFilter::make('dry_run')->label('Dry-run'),
                TernaryFilter::make('com_erro')->label('Com erro')
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('error'), false: fn (Builder $q) => $q->whereNull('error')),
            ])
            ->recordActions([
                Action::make('details')->label('Detalhes')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalHeading(fn (Turn $record) => ($record->dry_run ? 'Dry-run' : 'Turno').' de '.$record->created_at->format('d/m/Y H:i:s'))
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (Turn $record) => view('filament.json-blocks', ['blocks' => self::blocks($record)])),
                Action::make('dryRun')->label('Dry-run')->icon(Heroicon::OutlinedBeaker)->color('info')
                    ->visible(fn (Turn $record) => ! $record->dry_run && $record->status === TurnStatus::Committed && PanelUser::get()->canOperate())
                    ->modalDescription('Reexecuta o turno com as mesmas mensagens contra o estado ATUAL da conversa e a versão de fluxo escolhida, com prompts e parâmetros atuais. Nada é gravado no estado nem entregue; as chamadas ao modelo são reais e têm custo.')
                    ->schema(fn () => [
                        Select::make('flow_version_id')->label('Versão do fluxo')->options($this->versionOptions())
                            ->default($this->conversation()->flow_version_id)->required(),
                    ])
                    ->action(function (Turn $record, array $data, DryRunner $runner) {
                        $runner->start($record, FlowVersion::query()->whereKey($data['flow_version_id'])->firstOrFail(), PanelUser::get());
                        Notification::make()->info()->title('Dry-run iniciado')->body('O resultado aparece nesta lista em alguns segundos.')->send();
                    }),
            ]);
    }

    private function conversation(): Conversation
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof Conversation);

        return $owner;
    }

    /** @return array<string, string> */
    private function versionOptions(): array
    {
        $options = [];
        foreach (FlowDefinition::query()->get() as $definition) {
            foreach (FlowVersion::query()->where('flow_definition_id', $definition->id)->orderByDesc('number')->get() as $version) {
                $options[$version->id] = $version->label().' ('.$version->status.')';
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    private static function blocks(Turn $turn): array
    {
        $blocks = [];
        if ($turn->dry_run && $turn->dry_run_of !== null && ($original = Turn::query()->find($turn->dry_run_of)) !== null) {
            $blocks['Original: decisão'] = PanelFormat::json($original->decision);
            $blocks['Dry-run: decisão'] = $turn->finished_at === null ? 'em execução…' : PanelFormat::json($turn->decision);
            $blocks['Original: interpretação'] = PanelFormat::json($original->interpretation);
            $blocks['Dry-run: interpretação'] = PanelFormat::json($turn->interpretation);
        } else {
            $blocks['Interpretação'] = PanelFormat::json($turn->interpretation);
            $blocks['Decisão'] = PanelFormat::json($turn->decision);
        }
        if ($turn->error !== null) {
            $blocks['Erro'] = $turn->error;
        }
        $blocks['Parâmetros'] = PanelFormat::json($turn->parameters_snapshot);

        return $blocks;
    }
}
