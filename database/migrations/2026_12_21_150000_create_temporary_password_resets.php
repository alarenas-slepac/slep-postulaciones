<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('temporary_password_resets')) {
            return;
        }

        // Una fila por cuenta. MySQL incluye la primaria en el mismo CREATE TABLE.
        Schema::create('temporary_password_resets', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->primary('user_id', 'tpr_user_pk');
            $table->char('token_hash', 64);
            $table->string('password_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temporary_password_resets');
    }
};
