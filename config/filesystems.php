<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        // Mídia recebida (anexos). Disco local privado por enquanto (D-20); trocar por S3 é só configuração.
        'media' => [
            'driver' => 'local',
            'root' => env('ANE_MEDIA_ROOT') ?: storage_path('app/private/media'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // Mídia em S3 (ou compatível: MinIO, R2…), bucket privado com criptografia no servidor (§8.1).
        // Ative com ANE_MEDIA_DISK=media_s3. Cada anexo guarda o disco em que foi gravado (storage_disk),
        // então arquivos antigos continuam legíveis no disco local até `ane:media:move-disk`.
        'media_s3' => [
            'driver' => 's3',
            'key' => env('ANE_S3_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('ANE_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('ANE_S3_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
            'bucket' => env('ANE_S3_BUCKET', env('AWS_BUCKET')),
            'endpoint' => env('ANE_S3_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => (bool) env('ANE_S3_PATH_STYLE', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'root' => env('ANE_S3_ROOT', 'media'),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
            // SSE: AES256 (chave do provedor) ou aws:kms (com ANE_S3_KMS_KEY_ID). Vazio = desligado (MinIO sem KMS).
            'options' => array_filter([
                'ServerSideEncryption' => env('ANE_S3_SSE', 'AES256') ?: null,
                'SSEKMSKeyId' => env('ANE_S3_KMS_KEY_ID') ?: null,
            ]),
        ],

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
