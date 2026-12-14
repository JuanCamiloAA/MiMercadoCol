<?php

namespace App\Fiscal\Providers;

use App\Fiscal\CanonicalDocument;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use Illuminate\Http\Request;

/**
 * Un conector de facturacion electronica: el unico lugar que sabe con que proveedor tecnologico
 * (Siigo, Facture, BTW, el generico o el de prueba) factura una empresa. Fuera de aqui nada lo
 * sabe, igual que las pasarelas detras de `PaymentGateway`.
 *
 * El sistema no habla con la DIAN: no genera XML UBL, no firma, no calcula CUFE ni CUDE. Eso lo
 * hace el proveedor.
 *
 * Reglas de todos los conectores:
 * - Reciben un `CanonicalDocument`, nunca un modelo de Eloquent ni una consulta: el conector
 *   traduce, no busca. Si un proveedor pide IDs propios, salen de `fiscal_mappings`
 *   (`CanonicalDocument::mapping()`).
 * - La plata va en COP entero. Si el proveedor pide decimales o centavos, la conversion se hace
 *   AQUI, en el conector, y en ningun otro lado.
 * - Nada de llaves, tokens, certificados ni firmas en logs, en `fiscal_attempts.payload` ni en los
 *   mensajes que se guardan (`AbstractFiscalProvider::sanitize()`).
 * - `capabilities()` solo declara lo que existe y funciona: la pantalla no ofrece lo que el
 *   conector no declara.
 * - El contrato verificado de cada proveedor (URLs por ambiente, autenticacion, formatos, codigos
 *   de error, limites) se resume en `config/<proveedor>.php` con la fecha en que se verifico. Sin
 *   la documentacion del proveedor no se inventan endpoints.
 */
interface FiscalProvider
{
    /** Documento equivalente electronico POS. */
    public const CAP_POS = 'pos';

    /** Factura electronica de venta. */
    public const CAP_INVOICE = 'invoice';

    public const CAP_CREDIT_NOTE = 'credit_note';

    public const CAP_POS_ADJUSTMENT = 'pos_adjustment';

    public const CAP_SUPPORT_DOCUMENT = 'support_document';

    /** El proveedor pone el numero. */
    public const CAP_OWN_NUMBERING = 'own_numbering';

    /** Trae las resoluciones de la DIAN. */
    public const CAP_NUMBERING_SYNC = 'numbering_sync';

    /** Tiene ambiente de pruebas. */
    public const CAP_SANDBOX = 'sandbox';

    /** Responde «recibido» y el resultado llega despues. */
    public const CAP_ASYNC = 'async';

    public const CAP_WEBHOOK = 'webhook';

    public const CAP_PDF = 'pdf';

    public const CAP_XML = 'xml';

    /** El proveedor le escribe al adquirente. */
    public const CAP_EMAIL = 'email';

    /** Lo que se le dice a la empresa, en lenguaje llano. */
    public const CAPABILITY_LABELS = [
        self::CAP_POS => 'Documento POS electrónico',
        self::CAP_INVOICE => 'Factura electrónica',
        self::CAP_CREDIT_NOTE => 'Notas crédito',
        self::CAP_POS_ADJUSTMENT => 'Notas de ajuste del POS',
        self::CAP_SUPPORT_DOCUMENT => 'Documento soporte',
        self::CAP_OWN_NUMBERING => 'Numera por ti',
        self::CAP_NUMBERING_SYNC => 'Trae tus resoluciones',
        self::CAP_SANDBOX => 'Tiene ambiente de pruebas',
        self::CAP_ASYNC => 'Responde después',
        self::CAP_WEBHOOK => 'Avisa cuando la DIAN responde',
        self::CAP_PDF => 'Entrega el PDF',
        self::CAP_XML => 'Entrega el XML',
        self::CAP_EMAIL => 'Le envía el correo a tu cliente',
    ];

    /** Que capacidad necesita cada tipo de documento. */
    public const TYPE_CAPABILITY = [
        FiscalDocument::TYPE_POS => self::CAP_POS,
        FiscalDocument::TYPE_INVOICE => self::CAP_INVOICE,
        FiscalDocument::TYPE_CREDIT_NOTE => self::CAP_CREDIT_NOTE,
        FiscalDocument::TYPE_POS_ADJUSTMENT => self::CAP_POS_ADJUSTMENT,
        FiscalDocument::TYPE_SUPPORT => self::CAP_SUPPORT_DOCUMENT,
    ];

    public function provider(): string;

    public function label(): string;

    /** Una o dos frases para la pantalla de elegir proveedor. */
    public function description(): string;

    /**
     * Las llaves que pide, en orden. La pantalla de la cuenta se arma solo con esto. Un campo con
     * `options` es un selector; uno con `boolean` es un si/no.
     *
     * @return list<array{key: string, label: string, secret: bool, required: bool, hint?: string, options?: array<string, string>, boolean?: bool}>
     */
    public function fields(): array;

    /** @return list<string> */
    public function capabilities(): array;

    public function supports(string $capability): bool;

    /**
     * Si el numero lo pone el proveedor para esta cuenta: lo declara el conector (`own_numbering`)
     * o, en los que lo dejan elegir (el generico, el de prueba), un si/no de la cuenta.
     */
    public function numbersFor(FiscalProviderAccount $account): bool;

    /**
     * Lo que ofrece esa cuenta en particular: algunas capacidades (archivos, correo, numeracion)
     * dependen de como la configuro la empresa.
     *
     * @return list<string>
     */
    public function capabilitiesFor(FiscalProviderAccount $account): array;

    public function supportsFor(FiscalProviderAccount $account, string $capability): bool;

    /**
     * Las equivalencias que pide (tipo de `FiscalMapping`), cuales son obligatorias y si el
     * proveedor ofrece la lista de valores.
     *
     * @return list<array{type: string, label: string, required: bool, remote_options: bool}>
     */
    public function mappings(): array;

    /** @return list<array{value: string, label: string}> */
    public function remoteOptions(FiscalProviderAccount $account, string $type): array;

    /**
     * Nombre y NIT del proveedor o del software, para el tiquete.
     *
     * @return array{name: string, nit: ?string}
     */
    public function softwareInfo(FiscalProviderAccount $account): array;

    /** Como se configuran los avisos en el panel del proveedor, en una o dos frases. */
    public function webhookInstructions(): string;

    public function test(FiscalProviderAccount $account): ProviderTestResult;

    public function send(CanonicalDocument $document, FiscalProviderAccount $account): ProviderResult;

    /**
     * Relee el estado en el proveedor: la fuente de la verdad, por encima de lo que diga un aviso.
     * Null si el proveedor no respondio; un `ProviderResult::notFound()` si dice que no lo tiene.
     */
    public function fetch(FiscalDocument $document, FiscalProviderAccount $account): ?ProviderResult;

    /** Firma valida y a que documento se refiere, o null si no se le puede creer. */
    public function verifyWebhook(Request $request, FiscalProviderAccount $account): ?ProviderEvent;

    /** Contenido del PDF o del XML, si el conector declara `pdf` o `xml`. */
    public function download(FiscalDocument $document, FiscalProviderAccount $account, string $format): ?string;

    public function email(FiscalDocument $document, FiscalProviderAccount $account, string $to): bool;

    /**
     * Las numeraciones autorizadas que conoce el proveedor, si declara `numbering_sync`. Cada una
     * con `document_type`, `prefix`, `from_number`, `to_number`, `resolution_number`,
     * `resolution_date`, `valid_from`, `valid_to` y `provider_reference`.
     *
     * @return list<array<string, mixed>>
     */
    public function numberingRanges(FiscalProviderAccount $account): array;
}
