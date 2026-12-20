<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-141: um admin pode editar o que a supervisão produziu (revisão, retorno, ajuste no prompt);
 * fica registrado quem editou e quando.
 */
return new class extends Migration
{
    private const TABLES = ['supervision_reviews', 'agent_feedbacks', 'supervision_prompt_edits'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('edited_by', 200)->nullable();
                $table->timestampTz('edited_at', 3)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['edited_by', 'edited_at']));
        }
    }
};
