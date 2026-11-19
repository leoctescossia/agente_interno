<?php

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Panel\Role;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia as S;

/*
 * Armazenamento de mídia num S3 de verdade (SeaweedFS do compose). Fora da suíte padrão:
 *   podman compose up -d s3
 *   ANE_TEST_S3_ENDPOINT=http://127.0.0.1:58333 ./vendor/bin/pest tests/Feature/Storage
 * Contra AWS de verdade, use também ANE_TEST_S3_KEY/SECRET e ANE_TEST_S3_SSE=AES256.
 */
beforeEach(function () {
    $endpoint = getenv('ANE_TEST_S3_ENDPOINT') ?: null;
    if ($endpoint === null) {
        $this->markTestSkipped('Defina ANE_TEST_S3_ENDPOINT (ex.: http://127.0.0.1:58333) com o serviço s3 do compose rodando.');
    }

    $bucket = 'ane-test-'.Str::lower(Str::random(8));
    config([
        'filesystems.disks.media_s3' => [
            ...config('filesystems.disks.media_s3'),
            'key' => getenv('ANE_TEST_S3_KEY') ?: 'ane',
            'secret' => getenv('ANE_TEST_S3_SECRET') ?: 'ane-s3-dev-secret',
            'region' => 'us-east-1',
            'bucket' => $bucket,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'root' => 'media',
            // SeaweedFS 3.97 devolve o objeto ainda cifrado quando gravado com SSE-S3: nos testes, SSE só se pedida.
            'options' => array_filter(['ServerSideEncryption' => getenv('ANE_TEST_S3_SSE') ?: null]),
        ],
        'ane.media.disk' => 'media_s3',
    ]);
    Storage::forgetDisk('media_s3');

    $this->s3 = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => $endpoint, 'use_path_style_endpoint' => true,
        'credentials' => ['key' => config('filesystems.disks.media_s3.key'), 'secret' => config('filesystems.disks.media_s3.secret')]]);
    $this->s3->createBucket(['Bucket' => $bucket]);
    $this->bucket = $bucket;

    $this->s = MediaScenario::make($this, $this->makeClient());
});

afterEach(function () {
    if (isset($this->bucket)) {
        foreach ($this->s3->listObjectsV2(['Bucket' => $this->bucket])['Contents'] ?? [] as $object) {
            $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $object['Key']]);
        }
        $this->s3->deleteBucket(['Bucket' => $this->bucket]);
    }
});

it('anexo recebido vai para o S3, é analisado, sai sem EXIF e abre na pré-visualização', function () {
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.96, 'rg', 'frente'));
    $this->llm->push('midia.extracao', Fake::extraction(['tipo' => ['RG', 0.95], 'lado' => ['frente', 0.95], 'nome' => ['MARIA DE TESTE', 0.93],
        'cpf' => ['529.982.247-25', 0.92], 'numero_documento' => ['1234567', 0.9], 'validade' => [null, 0.0]]));

    [, $attachment] = $this->s->upload(S::jpegWithOrientation(S::card(), 6));
    expect($attachment->storage_disk)->toBe('media_s3');

    $attachment = $this->s->analyze($attachment);
    expect($attachment->status)->toBe('analyzed');

    $object = $this->s3->headObject(['Bucket' => $this->bucket, 'Key' => 'media/'.$attachment->storage_path]);
    $stored = (string) Storage::disk('media_s3')->get((string) $attachment->storage_path);
    expect($object['ContentLength'])->toBe(strlen($stored))
        ->and(@exif_read_data('data://image/jpeg;base64,'.base64_encode($stored)) ?: [])->not->toHaveKey('Orientation');

    $user = Panel::user(Role::Leitura, tenant: $this->s->tenant);
    $this->actingAs($user)->get(AttachmentPreviewController::signedUrl($attachment, $user))
        ->assertOk()->assertStreamedContent($stored);
});

it('move arquivos do disco local para o S3 e o expurgo apaga no S3', function () {
    config(['ane.media.disk' => 'media']); // anexo antigo, gravado no disco local
    [, $attachment] = $this->s->upload(S::jpeg(S::card()));
    expect($attachment->storage_disk)->toBe('media');
    $bytes = (string) Storage::disk('media')->get((string) $attachment->storage_path);

    $this->artisan('ane:media:move-disk', ['--to' => 'media_s3', '--delete-source' => true])->assertSuccessful();

    $attachment = $this->s->as(fn () => $attachment->fresh());
    expect($attachment->storage_disk)->toBe('media_s3')
        ->and(Storage::disk('media_s3')->get((string) $attachment->storage_path))->toBe($bytes)
        ->and(Storage::disk('media')->exists((string) $attachment->storage_path))->toBeFalse();

    // Rodar de novo não faz nada (idempotente).
    $this->artisan('ane:media:move-disk', ['--to' => 'media_s3'])->expectsOutputToContain('Movidos: 0')->assertSuccessful();

    $path = (string) $attachment->storage_path;
    $this->s->as(fn () => MessageAttachment::query()->whereKey($attachment->id)->update(['purge_after' => now()->subDay()]));
    $this->artisan('ane:purge-media')->assertSuccessful();
    expect(Storage::disk('media_s3')->exists($path))->toBeFalse();
});
