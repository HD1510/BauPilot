<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            // Woran das Projekt erkannt wurde: thread, text, customer, ai, manual.
            $table->string('project_source', 10)->nullable();
            // Gesprächsverlauf laut Postfach: Antworten folgen dem Projekt
            // der ersten Nachricht.
            $table->string('conversation_key', 64)->nullable();
            $table->index(['company_id', 'conversation_key']);
        });
    }

    public function down(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'conversation_key']);
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn(['project_source', 'conversation_key']);
        });
    }
};
