import type { BadgeTone } from '@/components/ui/Misc';

export interface Option {
    value: string;
    label: string;
}

/** El documento electrónico de una factura o nota, como lo resume `MembershipBillingPresenter::document`. */
export interface BillingDocument {
    id: number;
    full_number: string | null;
    status: string;
    status_label: string;
    type_label: string;
    cufe: string | null;
    has_pdf: boolean;
    last_error: string | null;
}

export type InvoiceStatus = 'pending' | 'partial' | 'paid' | 'credited' | 'refund_due';

/** Una factura de membresía en un listado (`invoiceRow`). */
export interface InvoiceRow {
    id: number;
    number: string;
    company: { id: number; name: string } | null;
    concept: string;
    period_starts_at: string | null;
    period_ends_at: string | null;
    subtotal: number;
    tax_total: number;
    tax_rate: number;
    total: number;
    paid_total: number;
    credited_total: number;
    refunded_total: number;
    balance: number;
    refund_pending: number;
    status: InvoiceStatus;
    status_label: string;
    source: string;
    source_label: string;
    issued_at: string | null;
    due_at: string | null;
    paid_at: string | null;
    overdue: boolean;
    document: BillingDocument | null;
    credit_notes: { id: number; number: string; amount: number; refund_pending: number; issued_at: string | null; document: BillingDocument | null }[];
}

/** Un pago (cobro) de membresía (`charge`). */
export interface ChargeRow {
    id: number;
    reference: string;
    invoice_id: number | null;
    concept: string;
    amount: number;
    status: string;
    status_label: string;
    method: string;
    method_label: string;
    means_label: string | null;
    external_reference: string | null;
    note: string | null;
    failure_reason: string | null;
    has_receipt: boolean;
    charged_at: string | null;
    paid_at: string | null;
    created_by: string | null;
}

/** Una nota crédito con su devolución (`note`). */
export interface NoteRow {
    id: number;
    number: string;
    invoice_id: number;
    mode: string;
    mode_label: string;
    reason: string;
    unused_days: number | null;
    period_days: number | null;
    amount: number;
    applied_to_balance: number;
    refund_amount: number;
    refunded_amount: number;
    refund_pending: number;
    refund_means_label: string | null;
    refund_reference: string | null;
    refund_note: string | null;
    refunded_at: string | null;
    refunded_by: string | null;
    has_refund_receipt: boolean;
    cancels_membership: boolean;
    issued_at: string | null;
    created_by: string | null;
    document: BillingDocument | null;
}

export interface CreditOptions {
    balance: number;
    paid: number;
    creditable: number;
    prorated: { amount: number; unused_days: number; period_days: number } | null;
    full: { amount: number };
}

export interface InvoiceDetail extends InvoiceRow {
    plan: string | null;
    cycle: string | null;
    list_price: number | null;
    price_reason: string | null;
    buyer: Record<string, unknown> | null;
    created_by: string | null;
    charges: ChargeRow[];
    notes: NoteRow[];
    credit_options: CreditOptions;
    can_issue: boolean;
}

/** Lo que necesitan «Generar cobro» y «Registrar pago» para una empresa (`companyContext`). */
export interface CompanyContext {
    company: { id: number; name: string };
    plans: Option[];
    cycles: Option[];
    /** Precio de la empresa por «plan:ciclo», con su precio especial si lo tiene. */
    prices: Record<string, number>;
    default_plan_id: string;
    default_cycle_id: string;
    open_invoice: { id: number; number: string; balance: number; concept: string } | null;
    billing_missing: string[];
    platform_emits: boolean;
}

export interface BillingOptions {
    means: Option[];
    modes: Option[];
    statuses: Option[];
    vat_rate: number;
    buyer: { document_types: Option[]; person_types: Option[]; responsibilities: Option[] };
}

export interface BillingDataProps {
    values: Record<string, unknown>;
    is_custom: boolean;
    missing: string[];
}

export const INVOICE_STATUS_TONE: Record<InvoiceStatus, BadgeTone> = {
    pending: 'warn',
    partial: 'info',
    paid: 'accent',
    credited: 'neutral',
    refund_due: 'danger',
};

/** Hoy en Bogotá, como lo pide un `<input type="date">`. */
export function todayInBogota(): string {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());
}

/** Solo dígitos, para los campos de plata (COP entero). */
export function digits(value: string): string {
    return value.replace(/\D/g, '').replace(/^0+(?=\d)/, '');
}
