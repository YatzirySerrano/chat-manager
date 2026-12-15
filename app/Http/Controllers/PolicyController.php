<?php

namespace App\Http\Controllers;

use App\Support\Policies\PolicySearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Floating policy finder («Consultar políticas MR LANA», same engine as the audit project): a
 * read-only institutional library for any signed-in account, opened from a button on every screen.
 * Nothing is sent with the page: the index, each chapter and each search are loaded on demand, and
 * the original images are only served by this authenticated route (never a public URL).
 */
class PolicyController extends Controller
{
    public function __construct(private readonly PolicySearch $search) {}

    public function index(): JsonResponse
    {
        $doc = $this->search->documento();

        return response()->json([
            'documento' => $doc === null ? null : [
                'titulo' => $doc->titulo, 'edicion' => $doc->edicion, 'paginas' => (int) $doc->paginas,
                'huella' => substr((string) $doc->contenido_sha256, 0, 12),
            ],
            'indice' => $this->search->indice(),
        ])->header('Cache-Control', 'private, max-age=300');
    }

    public function unidad(string $clave): JsonResponse
    {
        $unidad = $this->search->unidad($clave) ?? throw new NotFoundHttpException;

        return response()->json($unidad)->header('Cache-Control', 'private, max-age=300');
    }

    public function buscar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'categoria' => ['nullable', 'string', 'max:30'],
            'producto' => ['nullable', 'string', 'max:20'],
            'seccion' => ['nullable', 'string', 'max:80'],
            'pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return response()->json($this->search->buscar(
            (string) ($datos['q'] ?? ''),
            ['categoria' => $datos['categoria'] ?? null, 'producto' => $datos['producto'] ?? null, 'seccion' => $datos['seccion'] ?? null],
            (int) ($datos['pagina'] ?? 1),
        ));
    }

    public function recurso(string $archivo): BinaryFileResponse
    {
        if (preg_match('/^[a-z0-9-]+\.webp$/', $archivo) !== 1) {
            throw new NotFoundHttpException;
        }
        $ruta = resource_path('politicas/recursos/'.$archivo);
        if (! is_file($ruta)) {
            throw new NotFoundHttpException;
        }

        return response()->file($ruta, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }
}
