<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if(Schema::hasTable('training_assessment_translations'))return;
        Schema::create('training_assessment_translations',function(Blueprint $table):void{
            $table->id();
            $table->foreignId('test_id')->constrained('training_tests')->cascadeOnDelete();
            $table->string('language',2);
            $table->string('fingerprint',64);
            $table->json('payload')->nullable();
            $table->string('status',24)->default('ready');
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('revision')->default(0);
            $table->string('lease',36)->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['test_id','language','fingerprint'],'assessment_language_version_unique');
        });
    }
    public function down():void{throw new RuntimeException('Assessment translations are preserved during code rollback.');}
};
