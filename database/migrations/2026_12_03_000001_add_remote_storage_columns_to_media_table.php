<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Media stored on Cloudinary (stage 25). Additive and nullable: existing rows
 * (disk = public) keep NULL in all three and resolve exactly as before, so
 * this is safe on a populated table and needs no backfill.
 *
 * storage_path stays NOT NULL: remote rows also keep their random logical
 * path there (media/YYYY/MM/<uuid>.<ext>).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            // Cloudinary public_id, e.g. media/2026/12/<uuid> (raw files keep the extension).
            $table->string('remote_id', 255)->nullable()->after('storage_path');
            // Cloudinary version, part of every delivery URL so a replaced file is never served stale.
            $table->unsignedBigInteger('remote_version')->nullable()->after('remote_id');
            // Cloudinary resource type: image or raw.
            $table->string('resource_type', 10)->nullable()->after('remote_version');

            // A public_id is unique per resource type. NULLs never collide on
            // SQLite, MySQL or PostgreSQL, so local rows are unaffected.
            $table->unique(['resource_type', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropUnique(['resource_type', 'remote_id']);
            $table->dropColumn(['remote_id', 'remote_version', 'resource_type']);
        });
    }
};
