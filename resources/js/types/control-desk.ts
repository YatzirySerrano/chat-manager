/**
 * «Mesa de Control»: the contract of docs/mesa-de-control.md (section 7).
 * Every figure is computed on the server with full precision; the
 * interface only rounds to present it. A null value always carries its
 * reason («No aplica» / «No disponible»), never a fake zero.
 */

export type ControlDeskValue = number | null;
export type ControlDeskReason = 'not_applicable' | 'not_available' | null;
export type ControlDeskMetric = {
    value: ControlDeskValue;
    reason: ControlDeskReason;
};

export type ControlDeskPeriodType = 'day' | 'week' | 'month' | 'range';

export type ControlDeskPeriod = {
    type: ControlDeskPeriodType;
    from: string;
    to: string;
    label: string;
    open: boolean;
    generated_at: string;
    timezone: string;
};

export type ControlDeskResults = {
    processed: number;
    approved: number;
    rejected: number;
    cancelled: number;
    approved_pct: ControlDeskMetric;
    rejected_pct: ControlDeskMetric;
    cancelled_pct: ControlDeskMetric;
    without_outcome: number;
    administrative: number;
    authorized_amount: number;
    average_ticket: ControlDeskMetric;
    net_hours: ControlDeskMetric;
    productivity: ControlDeskMetric;
    minutes_per_request: ControlDeskMetric;
};

export type ControlDeskGoal = {
    processed: number;
    goal: number;
    compliance: ControlDeskMetric;
    gap: number | null;
};

export type ControlDeskDayRow = {
    date: string;
    label: string;
    worked: boolean;
    processed: number;
    goal: number;
    compliance: ControlDeskMetric;
    approved: number;
    rejected: number;
    cancelled: number;
};

export type ControlDeskTimes = {
    lead_time: ControlDeskMetric;
    lead_time_stddev: ControlDeskMetric;
    /** Percentile 90 of the Lead Time (nearest rank). */
    lead_time_p90: ControlDeskMetric;
    active_attention: ControlDeskMetric;
    queue_time: ControlDeskMetric;
    sla_closures: ControlDeskMetric;
    sla_minutes: number;
    evaluable: number;
};

/** Retroalimentación: calidad a la primera, con retro, 1, 2, 3 o más. */
export type ControlDeskFeedbackKey =
    | 'first_pass'
    | 'feedback'
    | 'feedback_1'
    | 'feedback_2'
    | 'feedback_3_plus';

export type ControlDeskQuality = {
    /** Calidad a la primera: procesadas sin retro ÷ procesadas. */
    fpy: ControlDeskMetric;
    first_pass: number;
    with_feedback: number;
    feedback_pct: ControlDeskMetric;
    feedback_total: number;
    feedback_distribution: {
        key: ControlDeskFeedbackKey;
        label: string;
        count: number;
    }[];
    /** Former name of feedback_pct. */
    reprocess_pct: ControlDeskMetric;
    reprocess_by_cause: { cause: string; label: string; count: number }[];
};

export type ControlDeskFlow = {
    initial: number;
    received: number;
    processed: number;
    without_outcome: number;
    administrative: number;
    final_pending: number;
    unreconciled: number;
    out_of_sla_pending: number;
};

export type ControlDeskFinding = {
    id: number;
    finding: string;
    action: string | null;
    responsible: string | null;
    due_date: string | null;
    author: string;
    updated_at: string;
};

export type AnalystBoard = {
    analyst: { id: number; name: string };
    period: ControlDeskPeriod;
    results: ControlDeskResults;
    goal: ControlDeskGoal;
    days: ControlDeskDayRow[];
    times: ControlDeskTimes;
    quality: ControlDeskQuality;
    flow: ControlDeskFlow;
    findings: ControlDeskFinding[];
    can: { edit_findings: boolean; export: boolean };
};

export type ControlDeskAnalystRow = {
    id: number;
    name: string;
    processed: number;
    goal: number;
    compliance: ControlDeskMetric;
    gap: number | null;
    productivity: ControlDeskMetric;
    sla_closures: ControlDeskMetric;
    fpy: ControlDeskMetric;
    with_feedback: number;
    net_hours: ControlDeskMetric;
    meets_goal: boolean | null;
};

export type ParetoItem = {
    key: string;
    label: string;
    value: number;
    share: number;
    cumulative: number;
    in_group: boolean;
    position: number;
};

export type ParetoGroup = {
    count: number;
    categories_pct: number;
    value: number;
    value_pct: number;
};

export type Pareto = {
    no_base: boolean;
    total: number;
    items: ParetoItem[];
    cut_position: number | null;
    group: ParetoGroup;
    rest: ParetoGroup;
    reading: string;
    losses: ParetoItem[];
    reconciliation: {
        positive: number;
        negative: number;
        net: number;
        zero_count: number;
    };
};

export type TeamBoard = {
    period: ControlDeskPeriod;
    results: ControlDeskResults;
    goal: ControlDeskGoal;
    capacity: {
        analysts_in_goal: number;
        analysts_evaluable: number;
        demand: number;
        available_hours: ControlDeskMetric;
        takt_minutes: ControlDeskMetric;
    };
    analysts: ControlDeskAnalystRow[];
    team_row: ControlDeskAnalystRow;
    pareto: Pareto;
    days: ControlDeskDayRow[];
    times: ControlDeskTimes;
    quality: ControlDeskQuality;
    flow: ControlDeskFlow;
    findings: ControlDeskFinding[];
    can: { edit_findings: boolean; export: boolean; configure: boolean };
};

export type ControlDeskDetailRow = {
    id: number;
    folio: string;
    client: string | null;
    branch: string | null;
    product: string | null;
    type: string | null;
    analyst: string | null;
    status: string;
    outcome: string | null;
    outcome_label: string | null;
    amount: number | null;
    received_at: string;
    taken_at: string | null;
    resolved_at: string | null;
    lead_minutes: number | null;
    queue_minutes: number | null;
    active_minutes: number | null;
    /** Times it went back to the field manager (retroalimentación). */
    feedback: number;
    feedback_label: string;
    /** Former name of feedback. */
    reprocesses: number;
    /** The field manager who sent it (the WhatsApp contact). */
    manager: string | null;
    url: string;
};

/** Filters as they travel in the query string (web, API and exports). */
export type ControlDeskFilters = {
    period: ControlDeskPeriodType;
    date: string | null;
    from: string | null;
    to: string | null;
    analyst: number | null;
    department: number | null;
    branch: string | null;
    product: string | null;
    type: string | null;
    outcome: string | null;
    quality: ControlDeskFeedbackKey | null;
};

export type ControlDeskFilterOptions = {
    analysts: { id: number; name: string }[];
    departments: { id: number; name: string; color: string | null }[];
    branches: string[];
    products: string[];
    types: string[];
    outcomes: { value: string; label: string }[];
    qualities: { value: ControlDeskFeedbackKey; label: string }[];
};

/** Drill-down: which list of requests sits behind a figure. */
export type ControlDeskDetailMetric =
    | 'processed'
    | 'approved'
    | 'rejected'
    | 'cancelled'
    | 'without_outcome'
    | 'administrative'
    | 'received'
    | 'final_pending'
    | ControlDeskFeedbackKey
    | `day:${string}`;

/* ---------- Configuration (control-desk/Settings) */

export type ControlDeskScheduleDay = {
    goal: number;
    net_minutes: number;
    available_minutes: number;
};

export type ControlDeskDayOverride = {
    id: number;
    date: string;
    goal: number | null;
    net_minutes: number | null;
    available_minutes: number | null;
    reason: string | null;
};

export type ControlDeskSettingsAnalyst = {
    id: number;
    name: string;
    /** Keyed by ISO weekday: 1 = Monday … 7 = Sunday. */
    schedules: Record<string, ControlDeskScheduleDay>;
    overrides: ControlDeskDayOverride[];
};

export type ControlDeskSettingsValues = {
    sla_minutes: number;
    opening_minutes_per_day: number;
    opening_days: number[];
    department_ids: number[];
};
