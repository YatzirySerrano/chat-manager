<?php

namespace App\Reports\Definitions;

use App\Enums\ExportFormat;
use App\Http\Controllers\ControlDesk\ControlDeskController;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use App\Reports\Column;
use App\Reports\ColumnTotal;
use App\Reports\ColumnType;
use App\Reports\ControlDesk\ControlDeskFormat;
use App\Reports\Metric;
use App\Reports\Orientation;
use App\Reports\ReportContext;
use App\Reports\ReportDefinition;
use App\Reports\ReportPanel;
use App\Services\ControlDesk\ControlDeskAccess;
use App\Services\ControlDesk\ControlDeskDetail;
use App\Services\ControlDesk\ControlDeskFilters;
use App\Services\ControlDesk\ControlDeskMetrics;
use App\Services\ControlDesk\ControlDeskReach;
use App\Services\ControlDesk\RequestFeedback;
use App\Services\ControlDesk\RequestStamps;
use App\Support\ProtectedAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Exports of Mesa de Control (docs/mesa-de-control.md, section 8): the PDF
 * is the board itself on a letter landscape page (with folio, issue date,
 * findings, action plan and signatures, see pdfDocument()); the workbook is
 * the detail of the requests behind the board (DetailRow columns) with a
 * summary of the filters, the period and the universe.
 *
 * Figures, filters and reach are exactly those of the board:
 * ControlDeskMetrics and ControlDeskDetail with ControlDeskFilters and the
 * reach of the person exporting (an analyst only their own requests, the
 * management within its data scope). Exporting also needs reports.export,
 * the same permission that shows the «Exportar» menu on the boards.
 *
 * Every export gets a folio (MC-YYYYMMDD-XXXX) when its filters are
 * normalized, so a queued export keeps it and the audit log records it.
 *
 * @extends ReportDefinition<Conversation>
 */
abstract class ControlDeskReport extends ReportDefinition
{
    /**
     * Boards already computed, per context.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $boards = [];

    /**
     * Conversation ids whose timeline stamps are loaded, and the stamps.
     *
     * @var array<int, true>
     */
    private array $stampedIds = [];

    /**
     * @var array<int, mixed>
     */
    private array $stampCache = [];

    public function __construct(
        protected ControlDeskMetrics $metrics,
        protected ControlDeskDetail $detail,
        protected ControlDeskAccess $access,
        protected RequestStamps $stamps,
        protected ProtectedAccounts $accounts,
    ) {}

    /**
     * The board shown in the PDF (AnalystBoard or TeamBoard without `can`).
     *
     * @return array<string, mixed>
     */
    abstract protected function computeBoard(ReportContext $context): array;

    /**
     * The filters of the board, as the web page resolves them.
     */
    abstract protected function boardFilters(ReportContext $context): ControlDeskFilters;

    /**
     * Blade view of the PDF.
     *
     * @return view-string
     */
    abstract protected function pdfView(): string;

    /**
     * People who sign the PDF, in order.
     *
     * @return list<array{role: string, name: string|null}>
     */
    abstract protected function signatures(ReportContext $context): array;

    public function orientation(): Orientation
    {
        return Orientation::Landscape;
    }

    public function pdfPaperFormat(): string
    {
        return 'Letter';
    }

    public function rules(): array
    {
        return ControlDeskFilters::rules();
    }

    public function normalizeFilters(array $validated): array
    {
        ControlDeskController::ensureRange($validated);

        return [
            ...parent::normalizeFilters($validated),
            'folio' => self::folio(CarbonImmutable::now($this->access->timezone())),
        ];
    }

    /**
     * «MC-20261130-7KQ2»: the issue date and four random characters
     * (no 0/O or 1/I, so it can be dictated and typed back).
     */
    public static function folio(CarbonImmutable $issuedAt): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $suffix = '';

        for ($i = 0; $i < 4; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'MC-'.$issuedAt->format('Ymd').'-'.$suffix;
    }

    public function folioOf(ReportContext $context): string
    {
        $folio = $context->filter('folio');

        return is_string($folio) && $folio !== '' ? $folio : self::folio($context->generatedAt->setTimezone($context->timezone));
    }

    protected function reach(ReportContext $context): ControlDeskReach
    {
        return ControlDeskReach::forUser($context->actor);
    }

    /**
     * @return array<string, mixed>
     */
    public function board(ReportContext $context): array
    {
        return $this->boards[spl_object_id($context)] ??= $this->computeBoard($context);
    }

    public function describeFilters(ReportContext $context): array
    {
        $filters = $this->boardFilters($context);
        $described = ['Periodo: '.$filters->period->label()];

        if ($filters->analyst !== null) {
            $analyst = User::query()->find($filters->analyst);
            $described[] = 'Analista: '.($this->accounts->nameFor($analyst, $context->actor) ?? 'Usuario eliminado');
        }

        if ($filters->department !== null) {
            $described[] = 'Departamento: '.(Department::query()->whereKey($filters->department)->value('name') ?? 'Departamento eliminado');
        }

        foreach (['Sucursal' => $filters->branch, 'Producto' => $filters->product, 'Tipo' => $filters->type] as $label => $value) {
            if ($value !== null) {
                $described[] = "{$label}: {$value}";
            }
        }

        if ($filters->outcome !== null) {
            $described[] = 'Resultado: '.$filters->outcome->label();
        }

        if ($filters->quality !== null) {
            $described[] = 'Calidad: '.RequestFeedback::label($filters->quality);
        }

        $described[] = 'Folio '.$this->folioOf($context);

        return $described;
    }

    /**
     * The requests completed in the period within the filters (processed
     * and without result), newest first: the universe of the board.
     */
    public function query(ReportContext $context): Builder
    {
        $query = Conversation::query()
            ->with(['contact:id,name', 'assignee:id,name', 'closedBy:id,name'])
            ->select('conversations.*')
            ->selectRaw(RequestFeedback::sql().' AS feedback_count');
        $this->metrics->completedQuery($this->reach($context), $this->boardFilters($context), $query->getQuery());

        return $query->orderByDesc('conversations.id');
    }

    /**
     * The PDF is the board (one document), not the table of requests.
     */
    public function countFor(ReportContext $context, ExportFormat $format): int
    {
        return $format === ExportFormat::Pdf ? 1 : $this->count($context);
    }

    public function columns(): array
    {
        return [
            new Column('folio', 'Folio', ColumnType::Number, width: 9),
            new Column('client', 'Cliente', width: 24),
            new Column('branch', 'Sucursal', width: 16),
            new Column('product', 'Producto', width: 16),
            new Column('type', 'Tipo', width: 14),
            new Column('analyst', 'Analista', width: 20),
            new Column('status', 'Estado', width: 12),
            new Column('outcome', 'Resultado', width: 16, total: ColumnTotal::Count),
            new Column('amount', 'Monto autorizado', ColumnType::Currency, width: 15, total: ColumnTotal::Sum),
            new Column('received_at', 'Recepción', ColumnType::DateTime, width: 17),
            new Column('taken_at', 'Toma', ColumnType::DateTime, width: 17),
            new Column('resolved_at', 'Resolución', ColumnType::DateTime, width: 17),
            new Column('lead_minutes', 'Lead Time (min)', ColumnType::Number, width: 12, decimals: 2),
            new Column('queue_minutes', 'Tiempo en cola (min)', ColumnType::Number, width: 12, decimals: 2),
            new Column('active_minutes', 'Atención activa (min)', ColumnType::Number, width: 12, decimals: 2),
            new Column('manager', 'Gestor', width: 22),
            new Column('quality', 'Calidad', width: 20),
            new Column('reprocesses', 'Retros', ColumnType::Number, width: 10, total: ColumnTotal::Sum),
        ];
    }

    /**
     * @param  Conversation  $record
     */
    public function map(Model $record, ReportContext $context): array
    {
        $row = $this->detail->rows([$record], $context->actor, $this->stampsFor($record, $context))[0];
        $time = fn (?string $value): ?CarbonImmutable => $value === null || $value === '' ? null : CarbonImmutable::parse($value);

        return [
            'folio' => $row['id'],
            'client' => $row['client'],
            'branch' => $row['branch'],
            'product' => $row['product'],
            'type' => $row['type'],
            'analyst' => $row['analyst'],
            'status' => $row['status'],
            'outcome' => $row['outcome_label'] ?? 'Sin resultado',
            'amount' => $row['amount'],
            'received_at' => $time($row['received_at']),
            'taken_at' => $time($row['taken_at']),
            'resolved_at' => $time($row['resolved_at']),
            'lead_minutes' => $row['lead_minutes'],
            'queue_minutes' => $row['queue_minutes'],
            'active_minutes' => $row['active_minutes'],
            'manager' => $row['manager'],
            'quality' => $row['feedback_label'],
            'reprocesses' => $row['feedback'],
        ];
    }

    /**
     * Timeline stamps of the record, loaded for the next chunk of the
     * export at once (rows are read newest first, by id).
     *
     * @return array<int, mixed>
     */
    private function stampsFor(Conversation $record, ReportContext $context): array
    {
        if (! isset($this->stampedIds[$record->id])) {
            $ids = $this->query($context)->toBase()
                ->reorder()
                ->where('conversations.id', '<=', $record->id)
                ->orderByDesc('conversations.id')
                ->limit($this->chunkSize())
                ->pluck('conversations.id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
            $ids = array_values(array_unique([$record->id, ...$ids]));

            $this->stampCache = $this->stamps->load($ids);
            $this->stampedIds = array_fill_keys($ids, true);
        }

        return $this->stampCache;
    }

    public function panels(ReportContext $context): array
    {
        $period = $this->boardFilters($context)->period;

        return [
            new ReportPanel('Periodo y universo', [
                'Folio' => $this->folioOf($context),
                'Periodo' => $period->label(),
                'Del' => ControlDeskFormat::shortDate($period->from->toDateString()),
                'Al' => ControlDeskFormat::shortDate($period->lastDay()->toDateString()),
                'Universo' => 'Solicitudes completadas en el periodo dentro de los filtros: procesadas (autorizadas, rechazadas y canceladas) y sin resultado por clasificar. Cada una cuenta una sola vez, en el periodo de su último cierre.',
                'Alcance' => $this->scopeLabel($context),
                'Zona horaria' => $period->timezone,
            ], $period->open() ? 'Periodo en curso: avance al momento de la emisión.' : null),
        ];
    }

    public function metrics(ReportContext $context): array
    {
        $board = $this->board($context);
        /** @var array<string, mixed> $results */
        $results = $board['results'];
        /** @var array<string, mixed> $goal */
        $goal = $board['goal'];

        return [
            new Metric('Solicitudes procesadas', (int) $results['processed'], 'Autorizadas + rechazadas + canceladas'),
            new Metric('Autorizadas', (int) $results['approved'], ControlDeskFormat::metric($results['approved_pct'], 'percent').' de las procesadas'),
            new Metric('Rechazadas', (int) $results['rejected'], ControlDeskFormat::metric($results['rejected_pct'], 'percent').' de las procesadas'),
            new Metric('Canceladas', (int) $results['cancelled'], ControlDeskFormat::metric($results['cancelled_pct'], 'percent').' de las procesadas'),
            new Metric('Sin resultado (por clasificar)', (int) $results['without_outcome'], 'Completadas sin resultado: no cuentan como producción'),
            new Metric('Monto autorizado', (float) $results['authorized_amount'], null, ColumnType::Currency),
            new Metric('Meta del periodo', (int) $goal['goal'], 'Suma de las metas diarias'),
            new Metric('Cumplimiento', ControlDeskFormat::metric($goal['compliance'], 'percent'), 'Procesadas ÷ meta'),
        ];
    }

    /**
     * Who the export reaches, in words.
     */
    protected function scopeLabel(ReportContext $context): string
    {
        return $this->access->canViewTeam($context->actor)
            ? 'Analistas y departamentos dentro de tu alcance'
            : 'Solo tus propias solicitudes';
    }

    public function pdfDocument(ReportContext $context): ?array
    {
        $board = $this->board($context);
        $issuedAt = $context->generatedAt->setTimezone($context->timezone);

        return [
            'view' => $this->pdfView(),
            'data' => [
                'board' => $board,
                'folio' => $this->folioOf($context),
                'issuedAt' => $issuedAt->format('d/m/Y H:i'),
                'filters' => array_values(array_filter(
                    $this->describeFilters($context),
                    fn (string $filter): bool => ! str_starts_with($filter, 'Periodo: ') && ! str_starts_with($filter, 'Folio '),
                )),
                'signatures' => $this->signatures($context),
                'fmt' => new ControlDeskFormat,
            ],
        ];
    }
}
