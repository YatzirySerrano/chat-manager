<?php

namespace App\Support\Policies;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read side of «Consultar políticas MR LANA». Read-only; every caller is already an
 * authenticated account (the module has no editing). Search is accent/case-insensitive over the
 * pre-normalized `indice` column (same normalization as the compiler in the audit project and its app's
 * SQLite), every term must appear (codes, amounts and decimals included: «2.5», «$15,000», «10:30»),
 * and exact policy numbers and titles rank first. Parameterized queries only.
 */
class PolicySearch
{
    public const POR_PAGINA = 25;

    /** @var object{id: int, titulo: string, edicion: string, paginas: int, contenido_sha256: string}|null|false */
    private $documento = false;

    public static function normalizar(string $texto): string
    {
        $t = str_replace('**', '', $texto);
        if (class_exists(\Normalizer::class)) {
            $t = (string) \Normalizer::normalize($t, \Normalizer::FORM_KC);
            $t = (string) preg_replace('/\p{M}/u', '', (string) \Normalizer::normalize($t, \Normalizer::FORM_D));
        }

        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($t)));
    }

    /** @return list<string> */
    public static function terminos(string $consulta): array
    {
        $terminos = [];
        foreach (explode(' ', self::normalizar($consulta)) as $t) {
            // Final punctuation of a typed number or word («5.8.3.», «aval,») is not part of the term.
            $t = rtrim($t, '.,;:¿?¡!"“”«»()');
            $t = ltrim($t, '¿¡"“”«»(');
            if ($t !== '' && ! in_array($t, $terminos, true)) {
                $terminos[] = $t;
            }
        }

        return array_slice($terminos, 0, 8);
    }

    /** @return object{id: int, titulo: string, edicion: string, paginas: int, contenido_sha256: string}|null */
    public function documento(): ?object
    {
        if ($this->documento === false) {
            /** @var object{id: int, titulo: string, edicion: string, paginas: int, contenido_sha256: string}|null $fila */
            $fila = DB::table('politicas_documentos')->orderByDesc('id')->first(['id', 'titulo', 'edicion', 'paginas', 'contenido_sha256']);
            $this->documento = $fila;
        }

        return $this->documento;
    }

    /** @return list<array<string, mixed>> */
    public function indice(): array
    {
        $doc = $this->documento();
        if ($doc === null) {
            return [];
        }

        return array_values(DB::table('politicas_secciones')->where('documento_id', $doc->id)->where('nivel', '<=', 3)
            ->orderBy('orden')
            ->get(['clave', 'padre_clave', 'unidad_clave', 'es_unidad', 'nivel', 'titulo', 'numero', 'producto', 'categoria', 'pagina_inicio', 'pagina_fin'])
            ->map(fn (object $s) => [
                'clave' => $s->clave, 'padre' => $s->padre_clave, 'unidad' => $s->unidad_clave, 'es_unidad' => (bool) $s->es_unidad,
                'nivel' => (int) $s->nivel, 'titulo' => $s->titulo, 'numero' => $s->numero, 'producto' => $s->producto,
                'categoria' => $s->categoria, 'pagina_inicio' => (int) $s->pagina_inicio, 'pagina_fin' => (int) $s->pagina_fin,
            ])->all());
    }

    /** @return array<string, mixed>|null */
    public function unidad(string $clave): ?array
    {
        $doc = $this->documento();
        if ($doc === null) {
            return null;
        }
        $sec = DB::table('politicas_secciones')->where('documento_id', $doc->id)->where('clave', $clave)->where('es_unidad', true)->first();
        if ($sec === null) {
            return null;
        }
        $bloques = DB::table('politicas_contenidos')->where('documento_id', $doc->id)->where('unidad_clave', $clave)
            ->orderBy('orden')->get(['clave', 'seccion_clave', 'tipo', 'nivel', 'numero', 'texto', 'datos', 'pagina_inicio', 'pagina_fin', 'origen'])
            ->map(fn (object $b) => [
                'clave' => $b->clave, 'seccion' => $b->seccion_clave, 'tipo' => $b->tipo, 'nivel' => $b->nivel === null ? null : (int) $b->nivel,
                'numero' => $b->numero, 'texto' => $b->texto, 'datos' => json_decode((string) $b->datos, true),
                'pagina_inicio' => (int) $b->pagina_inicio, 'pagina_fin' => (int) $b->pagina_fin, 'origen' => $b->origen,
            ])->values()->all();
        $unidades = DB::table('politicas_secciones')->where('documento_id', $doc->id)->where('es_unidad', true);
        $vecino = fn (string $op, bool $descendente) => (clone $unidades)->where('orden', $op, $sec->orden)->orderBy('orden', $descendente ? 'desc' : 'asc')->first(['clave', 'titulo']);
        $anterior = $vecino('<', true);
        $siguiente = $vecino('>', false);

        return [
            'clave' => $sec->clave, 'titulo' => $sec->titulo, 'nivel' => (int) $sec->nivel, 'producto' => $sec->producto,
            'categoria' => $sec->categoria, 'pagina_inicio' => (int) $sec->pagina_inicio, 'pagina_fin' => (int) $sec->pagina_fin,
            'ruta' => $this->ruta($doc->id, $sec->padre_clave),
            'bloques' => $bloques,
            'anterior' => $anterior === null ? null : ['clave' => $anterior->clave, 'titulo' => $anterior->titulo],
            'siguiente' => $siguiente === null ? null : ['clave' => $siguiente->clave, 'titulo' => $siguiente->titulo],
        ];
    }

    /**
     * @param  array{categoria?: string|null, producto?: string|null, seccion?: string|null}  $filtros
     * @return array{resultados: list<array<string, mixed>>, total: int, pagina: int, por_pagina: int, terminos: list<string>}
     */
    public function buscar(string $consulta, array $filtros = [], int $pagina = 1): array
    {
        $terminos = self::terminos($consulta);
        $vacio = ['resultados' => [], 'total' => 0, 'pagina' => $pagina, 'por_pagina' => self::POR_PAGINA, 'terminos' => $terminos];
        $doc = $this->documento();
        $sinFiltros = array_filter($filtros, fn ($v) => $v !== null && $v !== '') === [];
        if ($doc === null || ($terminos === [] && $sinFiltros)) {
            return $vacio;
        }
        $frase = implode(' ', $terminos);
        $q = DB::table('politicas_contenidos as c')->where('c.documento_id', $doc->id);
        foreach ($terminos as $t) {
            $like = '%'.addcslashes($t, '\\%_').'%';
            $q->where(fn (Builder $w) => $w->where('c.indice', 'like', $like)->orWhere('c.titulo_indice', 'like', $like));
        }
        if (! empty($filtros['categoria'])) {
            $q->where('c.categoria', $filtros['categoria']);
        }
        if (! empty($filtros['producto'])) {
            $q->where('c.producto', $filtros['producto']);
        }
        if (! empty($filtros['seccion'])) {
            $claves = $this->descendientes($doc->id, (string) $filtros['seccion']);
            $q->whereIn('c.seccion_clave', $claves === [] ? ['-'] : $claves);
        }
        $total = (clone $q)->count();
        if ($total === 0) {
            return $vacio;
        }
        $fraseLike = '%'.addcslashes($frase, '\\%_').'%';
        // Ranking: exact policy number > a heading with the phrase > the phrase in the content > all the
        // terms in the content; a block found only through its section title goes last.
        $todos = $terminos === [] ? '0' : implode(' AND ', array_fill(0, count($terminos), 'c.indice LIKE ?'));
        $q->select('c.clave', 'c.unidad_clave', 'c.seccion_clave', 'c.tipo', 'c.numero', 'c.texto', 'c.datos', 'c.pagina_inicio', 'c.pagina_fin', 'c.producto', 'c.categoria', 'c.orden')
            ->selectRaw(
                "(CASE WHEN c.numero = ? THEN 1000 ELSE 0 END) + (CASE WHEN c.tipo = 'encabezado' AND c.indice LIKE ? THEN 500 ELSE 0 END)"
                ." + (CASE WHEN c.indice LIKE ? THEN 100 ELSE 0 END) + (CASE WHEN {$todos} THEN 200 ELSE 0 END) + (CASE WHEN c.indice LIKE ? THEN 50 ELSE 0 END) AS puntaje",
                [$frase, $fraseLike, $fraseLike, ...array_map(fn ($t) => '%'.addcslashes($t, '\%_').'%', $terminos), addcslashes($frase, '\%_').'%'],
            )
            ->orderByDesc('puntaje')->orderBy('c.orden')
            ->forPage(max(1, $pagina), self::POR_PAGINA);
        $filas = $q->get();
        $secciones = DB::table('politicas_secciones')->where('documento_id', $doc->id)
            ->whereIn('clave', $filas->pluck('seccion_clave')->merge($filas->pluck('unidad_clave'))->unique()->all())
            ->get(['clave', 'titulo', 'padre_clave'])->keyBy('clave');

        $resultados = array_values($filas->map(function (object $f) use ($secciones, $doc, $terminos) {
            $datos = json_decode((string) $f->datos, true);
            $texto = (string) ($f->texto ?? '');
            if ($texto === '' && is_array($datos)) {
                $texto = implode(' · ', array_filter([
                    $datos['titulo'] ?? null, $datos['descripcion'] ?? null,
                    ...array_map('strval', $datos['items'] ?? []),
                    ...array_map(fn ($fila) => implode(' | ', array_map('strval', (array) $fila)), $datos['filas'] ?? []),
                ]));
            }

            return [
                'clave' => $f->clave, 'unidad' => $f->unidad_clave, 'tipo' => $f->tipo, 'numero' => $f->numero,
                'unidad_titulo' => $secciones[$f->unidad_clave]->titulo ?? null,
                'seccion_titulo' => $secciones[$f->seccion_clave]->titulo ?? null,
                'ruta' => $this->ruta($doc->id, $f->seccion_clave),
                'producto' => $f->producto, 'categoria' => $f->categoria,
                'pagina_inicio' => (int) $f->pagina_inicio, 'pagina_fin' => (int) $f->pagina_fin,
                'fragmento' => self::fragmento(str_replace('**', '', $texto), $terminos),
            ];
        })->all());

        return ['resultados' => $resultados, 'total' => $total, 'pagina' => $pagina, 'por_pagina' => self::POR_PAGINA, 'terminos' => $terminos];
    }

    /**
     * Literal window of the text around the first term (never rewritten; «…» marks the cut).
     *
     * @param  list<string>  $terminos
     */
    public static function fragmento(string $texto, array $terminos, int $largo = 260): string
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', $texto));
        if (mb_strlen($texto) <= $largo) {
            return $texto;
        }
        $norm = self::normalizarAlineado($texto);
        $pos = null;
        foreach ($terminos as $t) {
            $p = mb_strpos($norm, $t);
            if ($p !== false && ($pos === null || $p < $pos)) {
                $pos = $p;
            }
        }
        $inicio = max(0, ($pos ?? 0) - 80);
        $corte = mb_substr($texto, $inicio, $largo);

        return ($inicio > 0 ? '…' : '').$corte.($inicio + $largo < mb_strlen($texto) ? '…' : '');
    }

    /** Lowercase without accents keeping one character per character (positions line up with the text). */
    private static function normalizarAlineado(string $texto): string
    {
        $chars = mb_str_split($texto);

        return implode('', array_map(function (string $c) {
            $n = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($c, \Normalizer::FORM_D) : $c;
            $n = (string) preg_replace('/\p{M}/u', '', $n);

            return mb_strlen($n) === 1 ? mb_strtolower($n) : mb_strtolower($c);
        }, $chars));
    }

    /** @return list<array{clave: string, titulo: string}> */
    private function ruta(int $documento, ?string $clave): array
    {
        static $cache = [];
        $mapa = $cache[$documento] ??= DB::table('politicas_secciones')->where('documento_id', $documento)
            ->get(['clave', 'titulo', 'padre_clave', 'nivel'])->keyBy('clave')->all();
        $ruta = [];
        for ($x = $clave === null ? null : ($mapa[$clave] ?? null); $x !== null; $x = $x->padre_clave === null ? null : ($mapa[$x->padre_clave] ?? null)) {
            array_unshift($ruta, ['clave' => $x->clave, 'titulo' => $x->titulo]);
        }

        return $ruta;
    }

    /** @return list<string> */
    private function descendientes(int $documento, string $clave): array
    {
        $hijos = DB::table('politicas_secciones')->where('documento_id', $documento)->get(['clave', 'padre_clave'])
            ->groupBy('padre_clave');
        $todas = [];
        $pendientes = [$clave];
        while ($pendientes !== []) {
            $c = array_pop($pendientes);
            $todas[] = $c;
            foreach ($hijos[$c] ?? [] as $h) {
                $pendientes[] = $h->clave;
            }
        }

        return $todas;
    }
}
