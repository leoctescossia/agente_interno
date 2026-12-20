<?php

namespace App\Http\Controllers\Panel;

use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Tenancy\Models\Tenant;
use Symfony\Component\HttpFoundation\Response;

/** Imagem enviada pelo fluxo ao cliente: URL assinada (sem sessão), para o integrador baixar. */
final class FlowImageController
{
    public function __invoke(string $tenant, string $file, FlowImages $images): Response
    {
        abort_unless(FlowImages::validKey($file) && Tenant::query()->whereKey($tenant)->exists(), 404);
        $path = $images->path($tenant, $file);
        abort_unless($images->disk()->exists($path), 404);

        return response((string) $images->disk()->get($path), 200, [
            'Content-Type' => FlowImages::mime($file),
            'Content-Disposition' => 'inline; filename="'.$file.'"',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
