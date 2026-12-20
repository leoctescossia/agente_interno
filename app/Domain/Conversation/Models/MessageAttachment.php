<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Anexo de uma mensagem. Na Fase 1 só é registrado (URL) ou guardado (multipart);
 * download, identificação e análise entram na Fase 5.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string $message_id
 * @property string $external_id
 * @property string $kind
 * @property string|null $declared_mime
 * @property string|null $detected_mime
 * @property string|null $filename
 * @property int|null $declared_size
 * @property int|null $size
 * @property string|null $sha256
 * @property string|null $storage_disk
 * @property string|null $storage_path
 * @property string|null $source_url
 * @property string|null $fallback_url
 * @property string|null $source_host
 * @property Carbon|null $source_expires_at
 * @property string $status
 * @property string|null $problem
 * @property string|null $duplicate_of
 * @property int $attempts
 * @property Carbon|null $stored_at
 * @property Carbon|null $purge_after
 */
class MessageAttachment extends DomainModel
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_STORED = 'stored';

    /** Estados em que a análise ainda não terminou. */
    public const IN_PROGRESS = ['pending', 'stored', 'processing'];

    protected $fillable = [
        'tenant_id', 'conversation_id', 'message_id', 'external_id', 'kind', 'declared_mime', 'detected_mime', 'filename',
        'declared_size', 'size', 'sha256', 'storage_disk', 'storage_path', 'source_url', 'fallback_url', 'source_host', 'source_expires_at',
        'status', 'problem', 'purge_after', 'duplicate_of', 'attempts', 'error', 'stored_at',
    ];

    protected function casts(): array
    {
        return [
            'source_url' => 'encrypted',
            'fallback_url' => 'encrypted',
            'source_expires_at' => 'datetime',
            'purge_after' => 'datetime',
            'stored_at' => 'datetime',
            'attempts' => 'integer',
            'declared_size' => 'integer',
            'size' => 'integer',
        ];
    }
}
