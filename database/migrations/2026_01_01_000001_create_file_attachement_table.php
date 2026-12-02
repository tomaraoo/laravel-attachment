<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('laravel-attachment.table', 'file-attachement');

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('model')->comment('Fully qualified model class name, e.g. App\\Models\\Senior');
                $table->unsignedBigInteger('model_id')->nullable()->comment('Target model record ID');
                $table->string('file_name')->comment('Original uploaded file name');
                $table->string('file_url', 255)->unique()->comment('Relative storage path inside private storage');
                $table->string('file_hash', 64)->unique()->comment('SHA-256 hash token used for view, update, delete, and download');
                $table->unsignedBigInteger('user_id')->nullable()->index()->comment('Authenticated user ID who uploaded the attachment');
                $table->timestamp('created_at')->useCurrent();

                $table->index(['model', 'model_id'], 'file_attachement_model_index');
            });
        }
    }

    public function down(): void
    {
        $tableName = config('laravel-attachment.table', 'file-attachement');
        Schema::dropIfExists($tableName);
    }
};
