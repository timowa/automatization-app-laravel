<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publication_task_cancellations', function (Blueprint $table): void {
            // Отдельно от result: отмена не является подтверждением соцсети.
            $table->unsignedBigInteger('task_id')->primary();
            $table->unsignedBigInteger('publication_id');
            $table->unsignedBigInteger('offer_id');
            $table->string('type');
            $table->unsignedBigInteger('dependent_task_id')->nullable();
            $table->string('previous_status');
            $table->text('previous_error')->nullable();
            $table->dateTime('previous_updated_at');
            $table->string('reason');
            $table->string('review');
            $table->char('preview_hash', 64);
            $table->dateTime('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publication_task_cancellations');
    }
};
