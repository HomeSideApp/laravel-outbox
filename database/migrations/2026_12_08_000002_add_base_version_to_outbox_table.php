<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columna aditiva para instalaciones existentes.
 *
 * `base_version` se suma a la tabla `outbox` sin rehacerla: hasColumn hace la
 * migración idempotente y sqlite-safe (un ALTER repetido falla). Las
 * instalaciones nuevas ya la reciben desde la migración de creación.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('outbox', 'base_version')) {
            return;
        }

        Schema::table('outbox', function (Blueprint $table): void {
            $table->string('base_version')->nullable()->after('entity_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('outbox', 'base_version')) {
            return;
        }

        Schema::table('outbox', function (Blueprint $table): void {
            $table->dropColumn('base_version');
        });
    }
};
