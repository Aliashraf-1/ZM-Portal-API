<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('training_resources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained('training_courses')->cascadeOnDelete();
            $table->foreignId('subsection_id')->nullable()->constrained('training_subsections')->cascadeOnDelete();
            $table->string('type', 20); // video, pdf, or image
            $table->string('title');
            $table->text('url')->nullable();
            $table->string('file_path')->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'subsection_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_resources');
    }
};
