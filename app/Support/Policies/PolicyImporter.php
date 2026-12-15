<?php

namespace App\Support\Policies;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Imports the compiled official policies (resources/politicas/politicas.json, the same artifact the
 * audit project builds with scripts/politicas/compilar.mjs from the reviewed transcription; never from
 * the PDF) into the database. Idempotent: the same content hash writes nothing. A new content replaces
 * ONLY the rows of this document, inside one transaction, and leaves a line in the log.
 */
class PolicyImporter
{
    public const SIN_CAMBIOS = 'sin_cambios';

    public const IMPORTADO = 'importado';

    public const SIN_ARCHIVO = 'sin_archivo';

    public static function archivo(): string
    {
        return resource_path('politicas/politicas.json');
    }

    /** @return array{accion: string, documento?: array<string, mixed>} */
    public function importar(bool $soloVerificar = false): array
    {
        if (! is_file(self::archivo())) {
            return ['accion' => self::SIN_ARCHIVO];
        }
        /** @var array{documento: array<string, mixed>, secciones: list<array<string, mixed>>, bloques: list<array<string, mixed>>, recursos: list<array<string, mixed>>} $doc */
        $doc = json_decode((string) file_get_contents(self::archivo()), true, 512, JSON_THROW_ON_ERROR);
        $meta = $doc['documento'];
        $hash = hash('sha256', (string) json_encode(
            ['secciones' => $doc['secciones'], 'bloques' => $doc['bloques'], 'recursos' => $doc['recursos']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        ));
        if (! hash_equals((string) $meta['contenido_sha256'], $hash)) {
            throw new RuntimeException('El contenido de politicas.json no coincide con su huella: vuelve a compilarlo.');
        }
        $actual = DB::table('politicas_documentos')->where('clave', $meta['clave'])->first();
        if ($actual !== null && $actual->contenido_sha256 === $hash) {
            return ['accion' => self::SIN_CAMBIOS, 'documento' => $meta];
        }
        if ($soloVerificar) {
            return ['accion' => 'pendiente', 'documento' => $meta];
        }

        DB::transaction(function () use ($doc, $meta, $hash, $actual) {
            $ahora = now();
            $fila = [
                'titulo' => $meta['titulo'], 'edicion' => $meta['edicion'], 'paginas' => $meta['paginas'],
                'fuente_sha256' => $meta['fuente_sha256'] ?? null, 'contenido_sha256' => $hash,
                'importado_en' => $ahora, 'updated_at' => $ahora,
            ];
            if ($actual === null) {
                $id = (int) DB::table('politicas_documentos')->insertGetId(['clave' => $meta['clave'], 'created_at' => $ahora, ...$fila]);
            } else {
                $id = (int) $actual->id;
                DB::table('politicas_documentos')->where('id', $id)->lockForUpdate()->first();
                DB::table('politicas_documentos')->where('id', $id)->update($fila);
                foreach (['politicas_contenidos', 'politicas_secciones', 'politicas_recursos'] as $tabla) {
                    DB::table($tabla)->where('documento_id', $id)->delete();
                }
            }
            foreach (array_chunk($doc['secciones'], 500) as $lote) {
                DB::table('politicas_secciones')->insert(array_map(fn (array $s) => [
                    'documento_id' => $id, 'clave' => $s['clave'], 'padre_clave' => $s['padre'], 'unidad_clave' => $s['unidad'],
                    'es_unidad' => (bool) $s['es_unidad'], 'nivel' => $s['nivel'], 'titulo' => mb_substr((string) $s['titulo'], 0, 500),
                    'numero' => $s['numero'], 'producto' => $s['producto'], 'categoria' => $s['categoria'], 'orden' => $s['orden'],
                    'pagina_inicio' => $s['pagina_inicio'], 'pagina_fin' => $s['pagina_fin'],
                ], $lote));
            }
            foreach (array_chunk($doc['bloques'], 300) as $lote) {
                DB::table('politicas_contenidos')->insert(array_map(fn (array $b) => [
                    'documento_id' => $id, 'clave' => $b['clave'], 'seccion_clave' => $b['seccion'], 'unidad_clave' => $b['unidad'],
                    'tipo' => $b['tipo'], 'nivel' => $b['nivel'], 'numero' => $b['numero'], 'texto' => $b['texto'],
                    'datos' => json_encode($b['datos'], JSON_UNESCAPED_UNICODE),
                    'pagina_inicio' => $b['pagina_inicio'], 'pagina_fin' => $b['pagina_fin'], 'orden' => $b['orden'],
                    'producto' => $b['producto'], 'categoria' => $b['categoria'], 'origen' => $b['origen'],
                    'indice' => $b['indice'], 'titulo_indice' => $b['titulo_indice'],
                ], $lote));
            }
            DB::table('politicas_recursos')->insert(array_map(fn (array $r) => [
                'documento_id' => $id, 'archivo' => $r['archivo'], 'sha256' => $r['sha256'], 'bytes' => $r['bytes'],
                'ancho' => $r['ancho'], 'alto' => $r['alto'], 'pagina' => $r['pagina'],
            ], $doc['recursos']));

            Log::info('Políticas importadas', [
                'documento' => "{$meta['titulo']} {$meta['edicion']}", 'paginas' => $meta['paginas'], 'bloques' => count($doc['bloques']),
                'huella_anterior' => $actual?->contenido_sha256 === null ? null : substr((string) $actual->contenido_sha256, 0, 12),
                'huella' => substr($hash, 0, 12),
            ]);
        });

        return ['accion' => self::IMPORTADO, 'documento' => $meta];
    }
}
