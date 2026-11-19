<?php

namespace App\Filament\Resources\Flows\Pages;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\FlowMigrator;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Panel\AuditLogger;
use App\Filament\Resources\Flows\FlowEditor;
use App\Filament\Resources\Flows\FlowResource;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/** @property FlowDefinition $record */
class ViewFlow extends ViewRecord
{
    protected static string $resource = FlowResource::class;

    public function getTitle(): string
    {
        return 'Fluxo '.$this->record->name;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('name')->label('Fluxo'),
                TextEntry::make('publishedVersion.number')->label('Versão publicada')->prefix('v')->placeholder('nenhuma'),
                TextEntry::make('publishedVersion.published_by')->label('Publicada por')->placeholder('—'),
                TextEntry::make('conversas')->label('Conversas na versão publicada')
                    ->state(fn () => $this->record->published_version_id !== null
                        ? Conversation::query()->where('flow_version_id', $this->record->published_version_id)->count() : 0),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            FlowEditor::action('newVersion', 'Nova versão', fn () => FlowEditor::latestYaml($this->record->id)),
            $this->migrateAction(),
        ];
    }

    /** @return array<string, string> */
    private function versionOptions(): array
    {
        return FlowVersion::query()->where('flow_definition_id', $this->record->id)->orderByDesc('number')->get()
            ->mapWithKeys(fn (FlowVersion $v) => [$v->id => 'v'.$v->number.' ('.$v->status.') · '
                .Conversation::query()->where('flow_version_id', $v->id)->count().' conversa(s)'])->all();
    }

    private function migrateAction(): Action
    {
        return Action::make('migrate')
            ->label('Migrar conversas')
            ->icon(Heroicon::OutlinedArrowRightCircle)
            ->color('warning')
            ->visible(fn () => PanelUser::isAdmin())
            ->modalDescription('Move as conversas em andamento de uma versão para outra. Etapas sem mapeamento usam o mesmo id, se existir no destino.')
            ->schema([
                Select::make('from')->label('De')->options(fn () => $this->versionOptions())->required()->live(),
                Select::make('to')->label('Para')->options(fn () => $this->versionOptions())->required()->different('from')
                    ->default($this->record->published_version_id),
                KeyValue::make('map')->label('Mapeamento de etapas')->keyLabel('Etapa antiga')->valueLabel('Etapa nova')
                    ->helperText(fn (Get $get) => ($from = FlowVersion::query()->find($get('from'))) !== null
                        ? 'Etapas da origem: '.implode(', ', $from->compiled['ordem_etapas'] ?? []) : null),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(function (array $data, FlowMigrator $migrator, AuditLogger $audit) {
                $from = FlowVersion::query()->whereKey($data['from'])->firstOrFail();
                $to = FlowVersion::query()->whereKey($data['to'])->firstOrFail();
                /** @var array<string, string> $map */
                $map = array_filter((array) ($data['map'] ?? []), fn ($v, $k) => filled($k) && filled($v), ARRAY_FILTER_USE_BOTH);
                try {
                    $count = $migrator->migrate($from, $to, $map, AuditLogger::actor());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Migração não realizada')->body($e->getMessage())->send();

                    return;
                }
                $audit->log(AuditLogger::MIGRATE_CONVERSATIONS, $to, ['version' => $from->label()], ['version' => $to->label(), 'map' => $map, 'conversas' => $count], $data['reason']);
                Notification::make()->success()->title("$count conversa(s) migrada(s) para {$to->label()}.")->send();
            });
    }
}
