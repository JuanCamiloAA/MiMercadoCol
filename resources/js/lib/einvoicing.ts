import { usePage } from '@inertiajs/react';
import type { BadgeTone } from '@/components/ui/Misc';
import type { PageProps } from '@/types';

/**
 * La facturación electrónica de la empresa activa, tal como la comparte el servidor. `visible`
 * dice si las pantallas pintan sus campos fiscales (el módulo distinto de «Apagada»).
 */
export function useEInvoicing() {
    const shared = usePage<PageProps>().props.einvoicing ?? null;
    const status = shared?.status ?? 'off';

    return {
        status,
        available: shared?.available ?? false,
        visible: status !== 'off',
        live: status === 'live' && (shared?.available ?? false),
    };
}

/**
 * Las pantallas de facturación sirven a la empresa (`einvoicing.*`) y a la plataforma como emisor de
 * sus facturas de membresía (`platform.einvoicing.issuer.*`, con el emisor como empresa activa). El
 * mismo `.tsx` arma sus enlaces con `fiscalRoute('einvoicing.…')` y sale por el lado en que está;
 * en el servidor la cuenta la hace `FiscalRoutes`.
 */
const PLATFORM_PREFIX = 'platform.einvoicing.issuer.';

type FiscalRouteParams = Parameters<typeof route>[1];

export function isPlatformIssuer(): boolean {
    return Boolean(route().current(`${PLATFORM_PREFIX}*`));
}

export function fiscalRouteName(name: string): string {
    return isPlatformIssuer() ? PLATFORM_PREFIX + name.replace(/^einvoicing\./, '') : name;
}

export function fiscalRoute(name: string, params?: FiscalRouteParams): string {
    return String(route(fiscalRouteName(name), params));
}

/** Pesos de la DIAN para el dígito de verificación. La misma cuenta de `DianCatalog::checkDigit`. */
const CHECK_WEIGHTS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

export function checkDigit(nit: string): string {
    // Hay fichas con el DV pegado con guion (900111222-3): se calcula sobre lo de antes del guion.
    const digits = nit.split('-')[0].replace(/\D/g, '');

    if (digits === '' || digits.length > CHECK_WEIGHTS.length) {
        return '';
    }

    const sum = digits
        .split('')
        .reverse()
        .reduce((total, digit, index) => total + Number(digit) * CHECK_WEIGHTS[index], 0);
    const remainder = sum % 11;

    return String(remainder > 1 ? 11 - remainder : remainder);
}

/** El color de cada estado de un documento. */
export const DOCUMENT_STATUS_TONE: Record<string, BadgeTone> = {
    pending: 'neutral',
    sending: 'info',
    processing: 'info',
    accepted: 'accent',
    rejected: 'danger',
    failed: 'warn',
};

export const MODULE_STATUS_TONE: Record<string, BadgeTone> = {
    off: 'neutral',
    setup: 'warn',
    live: 'accent',
};

/** Un documento como lo resume el servidor (`FiscalDocument::summary`). */
export interface FiscalSummary {
    id: number;
    uuid: string;
    document_type: string;
    type_label: string;
    type_short: string;
    full_number: string | null;
    status: string;
    status_label: string;
    cufe: string | null;
    is_test: boolean;
    environment: string;
    has_pdf: boolean;
    has_xml: boolean;
    issued_at: string | null;
    validated_at: string | null;
    last_error: string | null;
}

/**
 * Los datos de facturación en un formulario: las mismas claves, sin nulos. Es `type` y no
 * `interface` para que `useForm` lo acepte como valor anidado (índice implícito).
 */
export type InvoiceForm = {
    document_type: string;
    document_number: string;
    check_digit: string;
    person_type: string;
    name: string;
    first_names: string;
    last_names: string;
    email: string;
    phone: string;
    address: string;
    municipality_code: string;
    postal_code: string;
    vat_responsible: boolean;
    responsibilities: string[];
};

/** El formulario prellenado con lo que se sabe del cliente (o vacío). */
export function invoiceForm(data?: Partial<FiscalBuyerData> | null): InvoiceForm {
    const documentType = data?.document_type || 'CC';
    const documentNumber = data?.document_number ?? '';

    return {
        document_type: documentType,
        document_number: documentNumber,
        check_digit: documentType === 'NIT' ? checkDigit(documentNumber) : '',
        person_type: data?.person_type ?? '',
        name: data?.name ?? '',
        first_names: data?.first_names ?? '',
        last_names: data?.last_names ?? '',
        email: data?.email ?? '',
        phone: data?.phone ?? '',
        address: data?.address ?? '',
        municipality_code: data?.municipality_code ?? '',
        postal_code: data?.postal_code ?? '',
        vat_responsible: data?.vat_responsible ?? false,
        responsibilities: data?.responsibilities ?? [],
    };
}

/** Los errores de `invoice.*` que manda el servidor, con la clave del campo. */
export function invoiceErrors(errors: Partial<Record<string, string>>, prefix = 'invoice.'): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors)
            .filter((entry): entry is [string, string] => entry[0].startsWith(prefix) && typeof entry[1] === 'string')
            .map(([key, message]) => [key.slice(prefix.length).split('.')[0], message]),
    );
}

/** Los datos de facturación del adquirente, con las claves de `FiscalBuyerRules`. */
export interface FiscalBuyerData {
    document_type: string;
    document_number: string;
    check_digit: string | null;
    person_type: string | null;
    name: string | null;
    first_names: string | null;
    last_names: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    municipality_code: string | null;
    postal_code: string | null;
    vat_responsible: boolean | null;
    responsibilities: string[] | null;
}
