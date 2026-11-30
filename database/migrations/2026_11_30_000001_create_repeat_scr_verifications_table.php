<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repeat_scr_verifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('pharmacist_user_id');
            $table->string('pharmacist_name');
            $table->dateTime('verified_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repeat_scr_verifications');
    }
};
