import { router, usePage } from '@inertiajs/react';
import { FileSearch } from 'lucide-react';
import { useState } from 'react';
import { Button, Field, Input, Select } from '@/components/ui';

export interface Readers {
    imageModelId: string | null;
    imageDefault: string;
    imageModels: { id: string; label: string }[];
    audioConnectionId: string | null;
    audioModel: string | null;
    audioDefault: string;
    audioConnections: { id: string; label: string }[];
}

const AUDIO_SUGGESTIONS = ['gpt-transcribe', 'gpt-4o-transcribe', 'gpt-4o-mini-transcribe', 'whisper-1'];

/** Quem lê as imagens, os PDFs e os áudios que o cliente envia (D-165). */
export function ReaderModels({ readers }: { readers: Readers }) {
    const { tenant, errors } = usePage().props;
    const [saving, setSaving] = useState(false);
    const [connection, setConnection] = useState(readers.audioConnectionId ?? '');
    const [model, setModel] = useState(readers.audioModel ?? readers.audioDefault);

    const save = (data: Record<string, string | null>) => {
        setSaving(true);
        router.put(`/painel/${tenant?.slug}/configuracoes`, { readers: data }, { preserveScroll: true, onFinish: () => setSaving(false) });
    };

    const audioChanged = connection !== (readers.audioConnectionId ?? '') || (connection !== '' && model !== (readers.audioModel ?? ''));
    const missingImage = readers.imageModelId !== null && !readers.imageModels.some((m) => m.id === readers.imageModelId);

    return (
        <section className="rounded-3xl border border-line bg-surface p-5">
            <header className="mb-4 flex items-center gap-2">
                <FileSearch className="size-4 text-muted" />
                <h2 className="text-sm font-semibold">Leitura de imagens, arquivos e áudios</h2>
            </header>
            <div className="space-y-5">
                <Field
                    label="Imagens e PDFs enviados pelo cliente"
                    error={errors['readers.image_model_id']}
                    hint="Para ler pelo seu plano do Claude, habilite um modelo “(plano)” em Provedores e modelos e escolha-o aqui. No plano não há cobrança por token, mas cada leitura gasta o limite de uso e roda uma de cada vez."
                >
                    <Select value={readers.imageModelId ?? ''} disabled={saving} onChange={(e) => save({ image_model_id: e.target.value || null })}>
                        <option value="">Padrão do servidor ({readers.imageDefault}, OpenAI)</option>
                        {missingImage ? (
                            <option value={readers.imageModelId ?? ''} disabled>
                                Modelo indisponível: escolha outro
                            </option>
                        ) : null}
                        {readers.imageModels.map((m) => (
                            <option key={m.id} value={m.id}>
                                {m.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field
                    label="Transcrição dos áudios"
                    error={errors['readers.audio_connection_id']}
                    hint="Os modelos Claude não recebem áudio, então o plano não transcreve. Dá para usar a OpenAI ou um serviço compatível (ex.: um Whisper no seu servidor), cadastrado em Provedores e modelos."
                >
                    <Select value={connection} disabled={saving} onChange={(e) => setConnection(e.target.value)}>
                        <option value="">Padrão do servidor ({readers.audioDefault}, OpenAI)</option>
                        {readers.audioConnections.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                {connection !== '' ? (
                    <Field label="Modelo de transcrição" error={errors['readers.audio_model']}>
                        <Input list="audio-models" value={model} maxLength={120} onChange={(e) => setModel(e.target.value)} />
                        <datalist id="audio-models">
                            {AUDIO_SUGGESTIONS.map((s) => (
                                <option key={s} value={s} />
                            ))}
                        </datalist>
                    </Field>
                ) : null}
                {audioChanged ? (
                    <Button
                        type="button"
                        size="sm"
                        disabled={saving || (connection !== '' && model.trim() === '')}
                        onClick={() => save({ audio_connection_id: connection || null, audio_model: connection ? model.trim() : null })}
                    >
                        Salvar transcrição
                    </Button>
                ) : null}
            </div>
        </section>
    );
}
