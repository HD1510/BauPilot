<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailboxes', function (Blueprint $table) {
            // Sortierung je Firma wählbar: mit KI (Kurzfassung) oder nur
            // nach Stichwörtern – dann verlässt kein Nachrichtentext den Server.
            $table->boolean('ai_sorting')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('mailboxes', function (Blueprint $table) {
            $table->dropColumn('ai_sorting');
        });
    }
};
