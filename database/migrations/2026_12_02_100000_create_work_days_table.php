<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Arbeitszeitaufzeichnung: je Mitarbeiter und Tag eine Zeile mit
        // Beginn, Ende, Pause und Abwesenheiten in Stunden.
        Schema::create('work_days', function (Blueprint $table) {
            $table->id();
            $table->companyOwned();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->decimal('break_hours', 4, 2)->default(0);
            $table->decimal('holiday_hours', 4, 2)->default(0);
            $table->decimal('vacation_hours', 4, 2)->default(0);
            $table->decimal('sick_hours', 4, 2)->default(0);
            $table->decimal('other_hours', 4, 2)->default(0);
            $table->string('note')->nullable();
            $table->unique(['company_id', 'employee_id', 'work_date']);
            $table->businessMeta();
        });

        Schema::table('employees', function (Blueprint $table) {
            // Sollstunden je Wochentag (Mo–So) und üblicher Arbeitsbeginn.
            // Leer = Vorgabe (Mo–Do je 10 h).
            $table->json('target_hours')->nullable();
            $table->time('work_start')->default('07:00:00');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['target_hours', 'work_start']);
        });
        Schema::dropIfExists('work_days');
    }
};
