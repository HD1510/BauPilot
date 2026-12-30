<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lieferanten bekommen wie Kunden eine E-Mail-Adresse – daran
        // werden eingehende E-Mails erkannt.
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('email')->nullable();
        });

        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            // Woran die Zuordnung erkannt wurde: address, domain, name, manual.
            $table->string('partner_source', 10)->nullable();
        });

        // Von Hand zugeordnete Absender: BauPilot merkt sich die Adresse
        // und ordnet künftige E-Mails von dort selbst zu.
        Schema::create('mail_partner_links', function (Blueprint $table) {
            $table->id();
            $table->companyOwned();
            $table->string('address');
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestampsTz();
            $table->unique(['company_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_partner_links');

        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn('partner_source');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('email');
        });
    }
};
