<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Verbundenes Firmenpostfach (Microsoft 365). Die Zugangs-Tokens
        // liegen verschlüsselt in der Datenbank, nie im Klartext.
        Schema::create('mailboxes', function (Blueprint $table) {
            $table->id();
            $table->companyOwned();
            $table->string('provider', 30)->default('microsoft');
            // Angemeldetes Konto und – falls abweichend – das geteilte
            // Postfach, das dieses Konto mitliest.
            $table->string('address');
            $table->string('shared_address')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestampTz('token_expires_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique('company_id');
        });

        // Abgerufene E-Mails: nur Absender, Betreff, Kurzfassung und
        // Kategorie – die Nachricht selbst bleibt im Postfach.
        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->companyOwned();
            $table->string('message_key', 64);
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->string('subject')->nullable();
            $table->text('preview')->nullable();
            // Nachrichtentext nur bis zur KI-Sortierung, danach geleert.
            $table->text('body')->nullable();
            $table->text('summary')->nullable();
            $table->string('category', 30)->default('other');
            $table->string('sorted_by', 10)->default('rules');
            $table->boolean('needs_action')->default(false);
            $table->boolean('has_attachments')->default(false);
            $table->text('web_link')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['company_id', 'message_key']);
            $table->index(['company_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('mailboxes');
    }
};
