<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('section_qr_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')
                ->unique()
                ->constrained('section')
                ->cascadeOnDelete();
            $table->string('qr_token', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('section_qr_codes');
    }
};
