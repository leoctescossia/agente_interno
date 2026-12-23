<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** D-165: o Claude Code passou a receber imagens; os modelos já sincronizados ganham a capacidade. */
return new class extends Migration
{
    public function up(): void
    {
        $this->setVision(true);
    }

    public function down(): void
    {
        $this->setVision(false);
    }

    private function setVision(bool $vision): void
    {
        $value = $vision ? 'true' : 'false';
        DB::table('provider_models')
            ->whereIn('connection_id', DB::table('provider_connections')->where('type', 'claude_code')->select('id'))
            ->where('customized', false)
            ->update(['capabilities' => DB::raw("jsonb_set(capabilities::jsonb, '{vision}', '$value')")]);
    }
};
