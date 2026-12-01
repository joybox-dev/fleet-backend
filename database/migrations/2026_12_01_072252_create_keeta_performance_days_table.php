<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeta's daily report per courier, as the client prints it from Keeta's partner site: one row per
 * courier per day — shifts and online time, orders accepted, delivered, rejected (by him or timed
 * out), cancelled, late, and the on-time rate (client, 2026-11-22: «نرفع الإكسل… كم واحد رفض، كم
 * واحد تأخر»). It is read to be SEEN: nothing here feeds the daily log, pay or revenue.
 *
 * A courier is ours when his Keeta id is the courier id on one of our drivers' contract
 * assignments; that link is made when the page is read, so a driver linked later finds his past.
 * The file also carries couriers of other 3PL partners (`partner` = its «Supervisor» column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keeta_performance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('courier_id', 40);
            $table->date('work_date');
            $table->string('courier_name')->nullable();
            $table->string('partner')->nullable();
            $table->string('vehicle_type', 40)->nullable();
            $table->boolean('on_shift')->nullable();
            $table->boolean('valid_day')->nullable();
            $table->decimal('online_minutes', 7, 2)->nullable();
            $table->decimal('valid_online_minutes', 7, 2)->nullable();
            $table->unsignedSmallInteger('accepted')->default(0);
            $table->unsignedSmallInteger('arrived')->default(0);
            $table->unsignedSmallInteger('delivered')->default(0);
            $table->unsignedSmallInteger('large_delivered')->default(0);
            $table->unsignedSmallInteger('cancelled')->default(0);
            $table->unsignedSmallInteger('cancelled_by_courier')->default(0);
            $table->unsignedSmallInteger('rejected')->default(0);
            $table->unsignedSmallInteger('rejected_by_courier')->default(0);
            $table->unsignedSmallInteger('rejected_auto')->default(0);
            $table->decimal('delivered_rate', 6, 4)->nullable();
            $table->decimal('on_time_rate', 6, 4)->nullable();
            $table->decimal('avg_delivery_minutes', 7, 2)->nullable();
            $table->decimal('over_55_rate', 6, 4)->nullable();
            $table->unsignedSmallInteger('overdue')->default(0);
            $table->unsignedSmallInteger('severely_overdue')->default(0);
            // Each scheduled shift of the day: [{from, to, minutes, on_shift, online_minutes, qualified}].
            $table->json('shifts')->nullable();
            $table->unsignedTinyInteger('shifts_scheduled')->default(0);
            $table->unsignedTinyInteger('shifts_missed')->default(0);   // scheduled, and Keeta did not count it
            $table->decimal('short_minutes', 7, 2)->default(0);         // scheduled minutes he was not online
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'courier_id', 'work_date']);
            $table->index(['company_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keeta_performance_days');
    }
};
