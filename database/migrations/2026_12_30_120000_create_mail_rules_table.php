<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Eigene Sortier-Regeln je Firma: „Absender enthält …" oder
        // „Betreff/Text enthält …" → Kategorie. Sie gelten vor der
        // eingebauten Stichwortliste und vor der KI.
        Schema::create('mail_rules', function (Blueprint $table) {
            $table->id();
            $table->companyOwned();
            $table->string('kind', 10);
            $table->string('pattern', 100);
            $table->string('category', 30);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['company_id', 'kind', 'pattern']);
        });

        Schema::table('inbox_messages', function (Blueprint $table) {
            // Welche eigene Regel die Kategorie bestimmt hat.
            $table->foreignId('mail_rule_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mail_rule_id');
        });
        Schema::dropIfExists('mail_rules');
    }
};
