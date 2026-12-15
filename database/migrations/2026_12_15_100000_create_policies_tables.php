<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Consultar políticas MR LANA» (floating policy finder), institutional read-only library built from the official
 * document (Políticas Generales MR LANA 2026). Additive tables; nothing else changes. Content is
 * imported (idempotent) from resources/politicas/politicas.json by `politicas:importar`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_documentos', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 80)->unique();
            $table->string('titulo', 200);
            $table->string('edicion', 20);
            $table->unsignedSmallInteger('paginas');
            $table->char('fuente_sha256', 64)->nullable();
            $table->char('contenido_sha256', 64);
            $table->timestamp('importado_en');
            $table->timestamps();
        });

        Schema::create('politicas_secciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('politicas_documentos')->cascadeOnDelete();
            $table->string('clave', 80);
            $table->string('padre_clave', 80)->nullable();
            $table->string('unidad_clave', 80);
            $table->boolean('es_unidad')->default(false);
            $table->unsignedTinyInteger('nivel');
            $table->string('titulo', 500);
            $table->string('numero', 30)->nullable();
            $table->string('producto', 20)->nullable();
            $table->string('categoria', 30);
            $table->unsignedInteger('orden');
            $table->unsignedSmallInteger('pagina_inicio');
            $table->unsignedSmallInteger('pagina_fin');
            $table->unique(['documento_id', 'clave']);
            $table->index(['documento_id', 'orden']);
        });

        Schema::create('politicas_contenidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('politicas_documentos')->cascadeOnDelete();
            $table->string('clave', 40);
            $table->string('seccion_clave', 80);
            $table->string('unidad_clave', 80);
            $table->string('tipo', 20);
            $table->unsignedTinyInteger('nivel')->nullable();
            $table->string('numero', 30)->nullable();
            $table->mediumText('texto')->nullable();
            $table->json('datos');
            $table->unsignedSmallInteger('pagina_inicio');
            $table->unsignedSmallInteger('pagina_fin');
            $table->unsignedInteger('orden');
            $table->string('producto', 20)->nullable();
            $table->string('categoria', 30);
            $table->string('origen', 10);
            $table->mediumText('indice');
            $table->text('titulo_indice');
            $table->unique(['documento_id', 'clave']);
            $table->index(['documento_id', 'unidad_clave', 'orden'], 'politicas_contenidos_unidad');
            $table->index(['documento_id', 'categoria', 'producto'], 'politicas_contenidos_filtros');
            $table->index(['documento_id', 'numero'], 'politicas_contenidos_numero');
        });
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('politicas_contenidos', fn (Blueprint $t) => $t->fullText('indice', 'politicas_contenidos_indice_ft'));
        }

        Schema::create('politicas_recursos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('politicas_documentos')->cascadeOnDelete();
            $table->string('archivo', 120);
            $table->char('sha256', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedSmallInteger('ancho')->nullable();
            $table->unsignedSmallInteger('alto')->nullable();
            $table->unsignedSmallInteger('pagina');
            $table->unique(['documento_id', 'archivo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('politicas_recursos');
        Schema::dropIfExists('politicas_contenidos');
        Schema::dropIfExists('politicas_secciones');
        Schema::dropIfExists('politicas_documentos');
    }
};
