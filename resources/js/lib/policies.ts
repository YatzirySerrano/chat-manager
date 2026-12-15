/**
 * «Consultar políticas MR LANA» (floating finder): pure presentation logic, same as the audit project. The content is
 * literal text from the institutional document: nothing here rewrites it. Bold marks (`**…**`) are
 * split into nodes (never HTML from the content) and the search terms are highlighted by comparing
 * WITHOUT accents and case while the original characters are shown.
 */

export type DocumentoPoliticas = {
    titulo: string;
    edicion: string;
    paginas: number;
    huella: string;
};

export type SeccionIndice = {
    clave: string;
    padre: string | null;
    unidad: string;
    es_unidad: boolean;
    nivel: number;
    titulo: string;
    numero: string | null;
    producto: string | null;
    categoria: string | null;
    pagina_inicio: number;
    pagina_fin: number;
};

export type TipoBloque =
    | 'encabezado'
    | 'parrafo'
    | 'lista'
    | 'tabla'
    | 'imagen';

export type DatosBloque = {
    items?: string[];
    ordenada?: boolean;
    titulo?: string;
    encabezados?: string[];
    filas?: string[][];
    recurso?: string;
    descripcion?: string;
} | null;

export type BloquePolitica = {
    clave: string;
    seccion: string;
    tipo: TipoBloque;
    nivel: number | null;
    numero: string | null;
    texto: string | null;
    datos: DatosBloque;
    pagina_inicio: number;
    pagina_fin: number;
    origen: string | null;
};

export type Vecino = { clave: string; titulo: string } | null;

export type UnidadPoliticas = {
    clave: string;
    titulo: string;
    nivel: number;
    producto: string | null;
    categoria: string | null;
    pagina_inicio: number;
    pagina_fin: number;
    ruta: { clave: string; titulo: string }[];
    bloques: BloquePolitica[];
    anterior: Vecino;
    siguiente: Vecino;
};

export type ResultadoBusqueda = {
    clave: string;
    unidad: string;
    tipo: TipoBloque;
    numero: string | null;
    unidad_titulo: string | null;
    seccion_titulo: string | null;
    ruta: { clave: string; titulo: string }[];
    producto: string | null;
    categoria: string | null;
    pagina_inicio: number;
    pagina_fin: number;
    fragmento: string;
};

export type RespuestaBusqueda = {
    resultados: ResultadoBusqueda[];
    total: number;
    pagina: number;
    por_pagina: number;
    terminos: string[];
};

export const CATEGORIAS: Record<string, string> = {
    introduccion: 'Introducción',
    politicas: 'Políticas de crédito',
    fichas: 'Fichas técnicas',
    anexos: 'Anexos',
    minutas: 'Minutas',
    descriptivos: 'Descriptivos de puesto',
    bso: 'Bonos (BSO)',
    glosario: 'Glosario',
};

export const ORDEN_PRODUCTOS = ['S', 'CRECE', 'COMADRES', 'PYME'];

export const etiquetaCategoria = (clave: string | null): string | null =>
    clave === null ? null : (CATEGORIAS[clave] ?? clave);

/** «Pág. 9» or «Págs. 9–11». */
export function etiquetaPaginas(inicio: number, fin?: number | null): string {
    return fin && fin > inicio ? `Págs. ${inicio}–${fin}` : `Pág. ${inicio}`;
}

/** The literal text without the bold marks. */
export const textoPlano = (texto: string | null | undefined): string =>
    (texto ?? '').replaceAll('**', '');

/** Same normalization as the server (ConsultaPoliticas::normalizar): no accents, lowercase. */
export function normalizar(texto: string): string {
    return texto
        .replaceAll('**', '')
        .normalize('NFKC')
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replace(/\s+/gu, ' ')
        .trim();
}

/**
 * Same length as the original in UTF-16 units (positions line up with the text): each character
 * loses its accent and case only if that keeps its length.
 */
function normalizarAlineado(texto: string): string {
    let salida = '';
    for (const c of texto) {
        const n = c.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
        salida += n.length === c.length ? n : c;
    }

    return salida;
}

export type Segmento = { texto: string; negrita: boolean; marca: boolean };

/** Splits `**bold**` into segments. An unbalanced mark stays as literal text. */
export function partirNegritas(
    texto: string,
): { texto: string; negrita: boolean }[] {
    const partes = texto.split('**');
    if (partes.length % 2 === 0) {
        // Odd number of marks: not balanced, shown as written.
        return texto === '' ? [] : [{ texto, negrita: false }];
    }

    return partes
        .map((p, i) => ({ texto: p, negrita: i % 2 === 1 }))
        .filter((p) => p.texto !== '');
}

/** Ranges [start, end) of the text where any term appears (accent and case insensitive). */
export function rangosCoincidencia(
    texto: string,
    terminos: string[],
): [number, number][] {
    const limpios = terminos.map((t) => normalizar(t)).filter((t) => t !== '');
    if (limpios.length === 0 || texto === '') {
        return [];
    }
    const plano = normalizarAlineado(texto);
    const rangos: [number, number][] = [];
    for (const t of limpios) {
        for (
            let p = plano.indexOf(t);
            p !== -1;
            p = plano.indexOf(t, p + t.length)
        ) {
            rangos.push([p, Math.min(p + t.length, texto.length)]);
        }
    }
    rangos.sort((a, b) => a[0] - b[0] || b[1] - a[1]);
    const unidos: [number, number][] = [];
    for (const r of rangos) {
        const ultimo = unidos.at(-1);
        if (ultimo && r[0] <= ultimo[1]) {
            ultimo[1] = Math.max(ultimo[1], r[1]);
        } else {
            unidos.push([r[0], r[1]]);
        }
    }

    return unidos;
}

/** Bold + highlight segments of a literal string, ready to render as nodes. */
export function segmentar(
    texto: string | null | undefined,
    terminos: string[] = [],
): Segmento[] {
    const salida: Segmento[] = [];
    for (const parte of partirNegritas(texto ?? '')) {
        const t = parte.texto;
        let cursor = 0;
        for (const [a, b] of rangosCoincidencia(t, terminos)) {
            if (a > cursor) {
                salida.push({
                    texto: t.slice(cursor, a),
                    negrita: parte.negrita,
                    marca: false,
                });
            }
            salida.push({
                texto: t.slice(a, b),
                negrita: parte.negrita,
                marca: true,
            });
            cursor = b;
        }
        if (cursor < t.length) {
            salida.push({
                texto: t.slice(cursor),
                negrita: parte.negrita,
                marca: false,
            });
        }
    }

    return salida;
}

/** Literal text of a block for «Copiar texto» (no bold marks). */
export function textoDeBloque(b: BloquePolitica): string {
    const d = b.datos ?? {};
    switch (b.tipo) {
        case 'lista':
            return (d.items ?? [])
                .map(
                    (it, i) =>
                        `${d.ordenada ? `${i + 1}.` : '•'} ${textoPlano(it)}`,
                )
                .join('\n');
        case 'tabla':
            return [
                d.titulo ? textoPlano(d.titulo) : null,
                d.encabezados?.length
                    ? d.encabezados.map(textoPlano).join('\t')
                    : null,
                ...(d.filas ?? []).map((f) => f.map(textoPlano).join('\t')),
            ]
                .filter((x): x is string => x !== null && x !== '')
                .join('\n');
        case 'imagen':
            return [
                d.descripcion ? textoPlano(d.descripcion) : null,
                textoPlano(b.texto),
            ]
                .filter((x): x is string => !!x)
                .join('\n');
        default:
            return textoPlano(b.texto);
    }
}

/** «Políticas Generales MR LANA 2026 · Sección I › Producto S › 2. Negocio · Pág. 9». */
export function referencia(
    documento: Pick<DocumentoPoliticas, 'titulo' | 'edicion'> | null,
    ruta: string[],
    inicio: number,
    fin?: number | null,
): string {
    const titulo = documento
        ? `${documento.titulo} ${documento.edicion}`.trim()
        : 'Políticas Generales MR LANA';

    return [
        titulo,
        ruta.filter(Boolean).join(' › '),
        etiquetaPaginas(inicio, fin),
    ]
        .filter((x) => x !== '')
        .join(' · ');
}

export type NodoIndice = SeccionIndice & { hijos: NodoIndice[] };

/** Index tree in document order (level 1 → 2 → 3); an orphan becomes a root. */
export function construirArbol(indice: SeccionIndice[]): NodoIndice[] {
    const nodos = new Map<string, NodoIndice>();
    for (const s of indice) {
        nodos.set(s.clave, { ...s, hijos: [] });
    }
    const raices: NodoIndice[] = [];
    for (const s of indice) {
        const nodo = nodos.get(s.clave)!;
        const padre = s.padre ? nodos.get(s.padre) : undefined;
        if (padre) {
            padre.hijos.push(nodo);
        } else {
            raices.push(nodo);
        }
    }

    return raices;
}

/** Keys of a section and all its ancestors (to open the branch of the active one). */
export function ancestros(
    indice: Map<string, SeccionIndice>,
    clave: string | null,
): string[] {
    const salida: string[] = [];
    for (let c = clave; c !== null && c !== undefined;) {
        const s = indice.get(c);
        if (!s || salida.includes(c)) {
            break;
        }
        salida.push(c);
        c = s.padre;
    }

    return salida;
}

/** Products that really exist in the index, in the business order. */
export function productosDelIndice(indice: SeccionIndice[]): string[] {
    const hay = new Set(
        indice.map((s) => s.producto).filter((p): p is string => !!p),
    );

    return [
        ...ORDEN_PRODUCTOS.filter((p) => hay.has(p)),
        ...[...hay].filter((p) => !ORDEN_PRODUCTOS.includes(p)).sort(),
    ];
}

/** Recent searches: last first, no duplicates (case/accent insensitive), at most `maximo`. */
export function agregarReciente(
    lista: string[],
    consulta: string,
    maximo = 5,
): string[] {
    const limpia = consulta.trim();
    if (limpia === '') {
        return lista.slice(0, maximo);
    }
    const n = normalizar(limpia);

    return [limpia, ...lista.filter((x) => normalizar(x) !== n)].slice(
        0,
        maximo,
    );
}
