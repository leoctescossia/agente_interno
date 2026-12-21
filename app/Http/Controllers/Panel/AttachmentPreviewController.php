<?php

namespace App\Http\Controllers\Panel;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Panel\AuditLogger;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pré-visualização de anexo (§8.7): só por URL assinada de vida curta, emitida para um usuário,
 * com acesso ao tenant conferido de novo e registrado na auditoria. Serve a versão sem metadados.
 */
final class AttachmentPreviewController
{
    public static function signedUrl(MessageAttachment $attachment, User $user, bool $download = false): string
    {
        return URL::temporarySignedRoute('panel.attachment', now()->addMinutes(5), [
            'tenant' => $attachment->tenant_id,
            'attachment' => $attachment->id,
            'u' => $user->id,
            ...($download ? ['d' => 1] : []),
        ]);
    }

    public function __invoke(Request $request, string $tenant, string $attachment, TenantContext $tenants, AuditLogger $audit): Response
    {
        $user = $request->user();
        $tenantModel = Tenant::query()->find($tenant);
        abort_unless($user instanceof User && $tenantModel !== null && (int) $request->query('u') === $user->id
            && $user->active && $user->canAccessTenant($tenantModel), 403);

        $download = $request->boolean('d');

        return $tenants->runAs($tenantModel, function () use ($attachment, $audit, $user, $download): Response {
            $file = MessageAttachment::query()->findOrFail($attachment);
            abort_if($file->storage_path === null || $file->status === 'purged', 404);

            $disk = Storage::disk($file->storage_disk ?? (string) config('ane.media.disk'));
            abort_unless($disk->exists($file->storage_path), 404);

            $audit->log(AuditLogger::PREVIEW_FILE, $file, null, null, $download ? 'download' : null, $user);

            return $disk->response($file->storage_path, $download ? self::downloadName($file) : null, [
                'Content-Type' => $file->detected_mime ?? 'application/octet-stream',
                ...($download ? [] : ['Content-Disposition' => 'inline']),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            ], $download ? 'attachment' : 'inline');
        });
    }

    /** Nome do arquivo baixado: o que o cliente mandou, senão o tipo, sempre sem caracteres de caminho. */
    private static function downloadName(MessageAttachment $file): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', basename((string) ($file->filename ?? ''))));
        if ($name !== '') {
            return $name;
        }
        $extension = match ($file->detected_mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'application/pdf' => 'pdf',
            'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'video/mp4' => 'mp4', default => 'bin',
        };

        return "{$file->kind}-".substr($file->id, 0, 8).".$extension";
    }
}
