<?php

use App\Support\Policies\PolicyImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * The official policies ship with the code and are imported on deploy (idempotent: same content
 * hash → nothing is written). Only rows of this document are replaced; nothing else is touched.
 * `php artisan politicas:importar` does the same by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PolicyImporter::class)->importar();
    }

    public function down(): void {}
};
