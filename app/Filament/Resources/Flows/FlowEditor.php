<?php

namespace App\Filament\Resources\Flows;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Panel\AuditLogger;
use App\Filament\Support\PanelUser;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Ação "nova versão do fluxo": editor YAML validado ao sair do campo (mesma compilação da importação)
 * e gravação como rascunho. Publicar é um passo separado.
 */
final class FlowEditor
{
    /** @param Closure(): string|null $initialYaml */
    public static function action(string $name, string $label, ?Closure $initialYaml = null): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedCodeBracket)
            ->visible(fn () => PanelUser::isAdmin())
            ->modalWidth('7xl')
            ->modalDescription('Formato em docs/FLUXO.md. A versão é gravada como rascunho; conversas só a usam depois de publicada.')
            ->fillForm(fn () => ['source_yaml' => $initialYaml !== null ? $initialYaml() : ''])
            ->schema([
                Textarea::make('source_yaml')->label('YAML do fluxo')->required()->rows(28)
                    ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace; font-size: .8rem', 'spellcheck' => 'false'])
                    ->live(onBlur: true)
                    ->rules([fn () => function (string $attribute, mixed $value, Closure $fail) {
                        $result = app(FlowImporter::class)->validate((string) $value);
                        foreach (array_slice($result->errors, 0, 15) as $error) {
                            $fail($error);
                        }
                    }])
                    ->hint(fn (?string $state) => self::hint($state)),
            ])
            ->action(function (array $data, FlowImporter $importer, AuditLogger $audit) {
                try {
                    $version = $importer->import($data['source_yaml'], AuditLogger::actor());
                } catch (FlowCompilationFailed $e) {
                    Notification::make()->danger()->title('Fluxo inválido')->body(implode("\n", array_slice($e->errors, 0, 10)))->send();

                    return;
                }
                $audit->log(AuditLogger::IMPORT_FLOW, $version, null, ['version' => $version->label(), 'checksum' => $version->checksum]);
                Notification::make()->success()->title("Rascunho {$version->label()} salvo")->body('Publique a versão para que conversas novas a usem.')->send();
            });
    }

    private static function hint(?string $yaml): ?string
    {
        if (blank($yaml)) {
            return null;
        }
        $result = app(FlowImporter::class)->validate($yaml);
        if (! $result->ok()) {
            return count($result->errors).' erro(s)';
        }

        return 'válido'.($result->warnings !== [] ? ' · '.count($result->warnings).' aviso(s): '.implode('; ', array_slice($result->warnings, 0, 3)) : '');
    }

    public static function latestYaml(string $definitionId): string
    {
        return (string) FlowVersion::query()->where('flow_definition_id', $definitionId)->orderByDesc('number')->value('source_yaml');
    }
}
