<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('laravel-attachment.table', 'file-attachement');

        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (! Schema::hasColumn($tableName, 'file_hash')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('file_hash', 64)->nullable()->after('file_url')
                    ->comment('SHA-256 hash token used for view, update, delete, and download');
            });
        }

        // Backfill unique SHA-256 hashes for any existing rows without file_hash
        $rows = DB::table($tableName)
            ->where(function ($q) {
                $q->whereNull('file_hash')->orWhere('file_hash', '');
            })
            ->get(['id', 'model', 'file_name', 'file_url']);

        foreach ($rows as $row) {
            $candidate = is_string($row->file_url) && preg_match('/^[a-f0-9]{64}$/i', $row->file_url) === 1
                ? strtolower($row->file_url)
                : hash('sha256', Str::uuid()->toString() . '|' . $row->id . '|' . $row->model . '|' . $row->file_name . '|' . microtime(true) . '|' . bin2hex(random_bytes(8)));

            while (DB::table($tableName)->where('file_hash', $candidate)->exists()) {
                $candidate = hash('sha256', Str::uuid()->toString() . '|' . $row->id . '|' . bin2hex(random_bytes(16)));
            }

            DB::table($tableName)->where('id', $row->id)->update(['file_hash' => $candidate]);
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $table->string('file_url', 255)->change();
            $table->string('file_hash', 64)->nullable(false)->change();

            $hasUnique = false;
            try {
                $indexes = DB::select("SHOW INDEX FROM `{$tableName}` WHERE Column_name = 'file_hash' AND Non_unique = 0");
                $hasUnique = ! empty($indexes);
            } catch (\Throwable $e) {
                $hasUnique = false;
            }

            if (! $hasUnique) {
                $table->unique('file_hash', 'file_attachement_file_hash_unique');
            }
        });
    }

    public function down(): void
    {
        $tableName = config('laravel-attachment.table', 'file-attachement');

        if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'file_hash')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropUnique('file_attachement_file_hash_unique');
                $table->dropColumn('file_hash');
            });
        }
    }
};
