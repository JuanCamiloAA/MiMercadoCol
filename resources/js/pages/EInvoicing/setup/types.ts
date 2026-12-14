import type { SelectOptionItem } from '@/components/ui/Field';

export type SetupTab = 'company' | 'provider' | 'numbering' | 'mappings' | 'rules' | 'tests';

export interface Option {
    value: string;
    label: string;
}

export interface FiscalProfileData {
    status: 'off' | 'setup' | 'live';
    status_label: string;
    person_type: string | null;
    tax_number: string | null;
    check_digit: string | null;
    vat_responsible: boolean | null;
    responsibilities: string[];
    economic_activity: string | null;
    commercial_registration: string | null;
    municipality_code: string | null;
    municipality_label: string | null;
    address: string | null;
    postal_code: string | null;
    email: string | null;
    phone: string | null;
    activated_at: string | null;
    status_changed_at: string | null;
}

export interface Catalog {
    person_types: Option[];
    responsibilities: Option[];
    payment_means: Option[];
    document_types: Option[];
    environments: Option[];
}

export interface ProviderField {
    key: string;
    label: string;
    secret: boolean;
    required: boolean;
    hint?: string;
    boolean?: boolean;
    options?: Record<string, string>;
}

export interface ProviderInfo {
    provider: string;
    label: string;
    description: string;
    fields: ProviderField[];
    capabilities: string[];
    webhook_instructions: string;
    enabled: boolean;
    testing_only: boolean;
}

export interface ProviderAccount {
    id: number;
    provider: string;
    provider_label: string;
    environment: string;
    environment_label: string;
    label: string | null;
    public_fields: Record<string, string>;
    secret_fields: Record<string, string>;
    webhook_url: string;
    webhook_instructions: string | null;
    capabilities: string[];
    is_current: boolean;
    provider_enabled: boolean;
    verified_at: string | null;
    last_error: string | null;
    documents_count: number;
}

export interface NumberingRange {
    id: number;
    environment: string;
    environment_label: string;
    document_type: string;
    type_label: string;
    store_id: number | null;
    register_id: number | null;
    reach_label: string;
    resolution_number: string | null;
    resolution_date: string | null;
    prefix: string;
    from_number: number;
    to_number: number;
    last_used: number | null;
    used: number;
    remaining: number;
    valid_from: string | null;
    valid_to: string | null;
    has_technical_key: boolean;
    provider_reference: string | null;
    is_active: boolean;
    is_valid: boolean;
    running_low: boolean;
    expires_soon: boolean;
    has_documents: boolean;
}

export interface MappingGroup {
    account_id: number;
    account_label: string;
    types: {
        type: string;
        label: string;
        required: boolean;
        options: Option[];
        items: { key: string; label: string; value: string | null }[];
    }[];
}

export interface RulesData {
    values: {
        pos_document: 'pos' | 'invoice';
        invoice_threshold_uvt: number;
        pos_wait_seconds: number;
        email_buyer: boolean;
        delivery_code: string;
    };
    uvt_value: number | null;
    uvt_year: number | null;
    threshold_amount: number | null;
}

export interface DocumentRow {
    id: number;
    document_type: string;
    type_label: string;
    type_short: string;
    full_number: string | null;
    number_or_pending: string;
    status: string;
    status_label: string;
    cufe: string | null;
    is_test: boolean;
    has_pdf: boolean;
    has_xml: boolean;
    last_error: string | null;
    sale: { id: number; number: string } | null;
    /** Solo en los documentos de la plataforma como emisor: la factura de membresía de donde salió. */
    membership_invoice?: { id: number; number: string } | null;
    buyer_name: string;
    store_name: string | null;
    total: number;
    attempts: number;
    issued_at: string | null;
    next_attempt_at: string | null;
    is_note: boolean;
}

export interface TestsData {
    accounts: (Option & { is_current: boolean })[];
    sales: Option[];
    accepted: (Option & { document_type: string })[];
    recent: DocumentRow[];
}

export interface SetupProps {
    tab: SetupTab;
    /** `is_platform`: la plataforma como emisor, que escribe aquí su razón social y nombre comercial. */
    company: { name: string | null; legal_name: string | null; tax_id: string | null; is_platform?: boolean };
    profile: FiscalProfileData;
    catalog: Catalog;
    providers: ProviderInfo[];
    capabilityLabels: Record<string, string>;
    accounts: ProviderAccount[];
    ranges: NumberingRange[];
    stores: SelectOptionItem[];
    registers: (Option & { store_id: string })[];
    numbering: { own_numbering: boolean; sync: boolean };
    mappings: MappingGroup[];
    rules: RulesData;
    tests: TestsData;
}
