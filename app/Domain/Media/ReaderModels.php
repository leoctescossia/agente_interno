<?php

namespace App\Domain\Media;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use App\Domain\Tenancy\TenantContext;

/**
 * Modelos escolhidos pela empresa em Configurações para ler o que o cliente envia (D-165).
 * Sem escolha, vale o padrão do servidor (OpenAI, config ane.llm.slots.media e ane.media.audio).
 * Uma escolha que deixou de valer é erro: cair no padrão gastaria API sem a pessoa saber.
 */
final class ReaderModels
{
    public const IMAGE = 'midia.modelo_imagem';

    public const AUDIO = 'midia.modelo_audio';

    /** Serviços com o endpoint /audio/transcriptions. Os modelos Claude não recebem áudio. */
    public const AUDIO_TYPES = [ProviderType::OpenAi, ProviderType::OpenAiCompatible];

    public function __construct(private readonly TenantContext $tenants) {}

    /** @throws LlmException */
    public function image(): ?ProviderModel
    {
        $id = $this->tenants->current()?->setting(self::IMAGE);
        if (! is_string($id) || $id === '') {
            return null;
        }
        $model = ProviderModel::query()->with('connection')->where('enabled', true)->find($id);
        if ($model === null || ! $model->caps()->vision) {
            throw new LlmException('O modelo escolhido para ler imagens não está mais disponível. Escolha outro em Configurações.', retryable: false);
        }

        return $model;
    }

    /**
     * @return array{connection: ProviderConnection, model: string}|null
     *
     * @throws LlmException
     */
    public function audio(): ?array
    {
        $choice = $this->tenants->current()?->setting(self::AUDIO);
        if (! is_array($choice)) {
            return null;
        }
        $connection = ProviderConnection::query()->find((string) ($choice['conexao'] ?? ''));
        if ($connection === null || ! in_array($connection->type, self::AUDIO_TYPES, true)) {
            throw new LlmException('A conexão escolhida para transcrever áudios não existe mais. Escolha outra em Configurações.', retryable: false);
        }

        return ['connection' => $connection, 'model' => (string) ($choice['modelo'] ?? '')];
    }
}
