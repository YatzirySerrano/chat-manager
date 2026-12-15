<?php

namespace App\Console\Commands\Policies;

use App\Support\Policies\PolicyImporter;
use Illuminate\Console\Command;

/** Imports (idempotent) the compiled official policies. `--verificar` only reports. */
class ImportPolicies extends Command
{
    protected $signature = 'politicas:importar {--verificar : Sólo informa si la base está al día}';

    protected $description = 'Importa las Políticas Generales MR LANA compiladas (resources/politicas/politicas.json) para el buscador de políticas.';

    public function handle(PolicyImporter $importer): int
    {
        $r = $importer->importar((bool) $this->option('verificar'));
        $doc = $r['documento'] ?? null;
        $nombre = $doc === null ? '' : "{$doc['titulo']} {$doc['edicion']} ({$doc['contenido_sha256']})";
        match ($r['accion']) {
            PolicyImporter::SIN_ARCHIVO => $this->error('No existe resources/politicas/politicas.json.'),
            PolicyImporter::SIN_CAMBIOS => $this->info("Al día: {$nombre}."),
            PolicyImporter::IMPORTADO => $this->info("Importado: {$nombre}."),
            default => $this->warn("Pendiente de importar: {$nombre}."),
        };

        return in_array($r['accion'], [PolicyImporter::SIN_CAMBIOS, PolicyImporter::IMPORTADO], true) ? self::SUCCESS : self::FAILURE;
    }
}
