# Prompt: facturación electrónica opcional por empresa, con proveedor tecnológico conectable

> Para Claude Opus, trabajando en el repositorio de la plataforma (Laravel 12 + Inertia 2 + React 19 +
> TypeScript estricto). Es un cambio grande y se hace **por fases**: cada fase deja el sistema
> funcionando y con las pruebas en verde. No empieces una fase sin cerrar la anterior.
>
> En una línea: la facturación electrónica es una **opción** de cada empresa. Apagada, el sistema hace
> exactamente lo de hoy. Encendida, cada venta, devolución y anulación deja un **documento fiscal
> propio** (una foto con los datos que pide la DIAN) y un **conector** se lo entrega al proveedor
> tecnológico que la empresa eligió (Siigo, Facture, BTW o el que siga). Fuera de los conectores, nada
> sabe con qué proveedor se factura.

---

## 0. Antes de escribir una línea

1. Lee completos `CLAUDE.md` y `README.md`. Todas sus reglas aplican aquí, en especial:
   - COP entero (`bigInteger`) e «Impuestos»: el precio al público incluye IVA y la base se calcula
     hacia atrás con `Money::baseFromGross`;
   - `dateTime` y no `timestamp`; fechas en `America/Bogota`;
   - nada de `enum` de MySQL: `string` + constantes públicas en el modelo;
   - un `FormRequest` por acción, `permission:` en cada ruta y «Permiso nuevo en el catálogo» (necesita
     migración de datos);
   - «Columnas nuevas en un modelo» (`$fillable`);
   - «Consecutivos»: siempre `NumberSequenceService`;
   - «Claves que se ven»;
   - «Empresa activa» y «Guards»;
   - «Planes por nodos» y «El plan intersecta, no borra»;
   - «Un conector nuevo» y «Webhooks de empresa»: este módulo copia ese patrón;
   - «Archivos adjuntos», «Correo» y «Tiempo real»;
   - «Redondeo», «Plata que entró por un medio» y «Cobro repartido»;
   - «Ventas importadas no pasan por `SaleService::create`», «Carga masiva» y «Carga masiva y empresa
     elegida»;
   - «Tiquete»: `ReceiptService::viewData()`, `pos/receipt-print.blade.php` y `ReceiptPreview.tsx`
     cambian juntos;
   - «Tabla o tarjetas», «Tamaños y esquinas», «Tildes» y «Lo que no se hace».
2. Lee el código que vas a tocar; no lo supongas:
   - **Ventas**: `app/Services/SaleService.php` (`create`, `refund`, `cancel`, `assertCancellable`),
     `SaleTotalsCalculator`, `app/Support/Money.php`, `Sale`, `SaleItem` (`COUNTS_AS_SOLD_SQL`),
     `SalePayment` (`netAmount()`, `NET_AMOUNT_SQL`).
   - **Numeración**: `NumberSequenceService`, `DocumentCounter`.
   - **Devoluciones**: `CustomerReturnService` (`registerAtPos`, `exchangeAtPos`, `settle`),
     `CustomerReturnDocument`.
   - **Pedidos**: `OrderService` (`create`, `deliver`), `Storefront/CheckoutController::store`,
     `OrderController` y `Orders/Form.tsx`.
   - **Pasarela en la caja**: `PosGatewayPayments` (arma la venta con `gateway_preview` y hace
     `DB::rollBack()`).
   - **Importaciones**: `HistoricalSaleService`, `SalesHistoryImport`, `SaleReturnHistoryImport`,
     `CustomerImport`, `ProductImport` (columna `iva`), `ServiceImport`, `MasterImport::aliases`.
   - **Tiquete**: `ReceiptService`, `resources/views/pos/receipt-print.blade.php`,
     `Settings/preview/ReceiptPreview.tsx`, `Pos/SaleController` (`printReceipt`, `receipt`, `recent`).
   - **Caja**: `Pos/Sale.tsx`, `Pos/components/PaymentDialog.tsx`, `StorePosSaleRequest`,
     `PosCustomerPresenter`, `HeldSale` (`payload`).
   - **Maestros**: `Customer` (`DOCUMENT_TYPES`, `isGenericConsumer()`), `CustomerController` (hoy valida
     en el controlador con `validateCustomer`), `Product` (`TAX_RATES`, `TAX_LABELS`, `UNITS`),
     `ProductFamily`, `ProductFamilyService` (`COMMON` y la revisión de IVA al agrupar), `Service`,
     `PaymentMethod`, `PaymentMethodCatalog::DEFAULTS`, `StorePaymentMethodRequest`,
     `UpdatePaymentMethodRequest`, `PaymentMethods/components/MethodFormModal.tsx`, `Store`,
     `StoreController`, `Register`, `RegisterController`, `Company`, `Settings/CompanySettingController`.
   - **El patrón a copiar**: `app/Payments/Gateways/*` (`PaymentGateway`, `AbstractGateway`,
     `GatewayRegistry`), `PaymentGatewayAccount`, `Payments/GatewayAccountController`,
     `Webhooks/PaymentWebhookController`, `Platform/CompanyGatewayProvidersController`,
     `PaymentMethods/Gateways.tsx`, `tests/Concerns/CreatesPaymentGateways.php`.
   - **Plataforma y permisos**: `PermissionHelper` (incluido `presetPermissions`), `Entitlements`
     (`LEGACY_BASE` está congelado: un módulo nuevo **no** entra solo a los planes), `CheckPermission`
     (acepta `a|b`), `PlatformSettingsService::DEFAULTS`, `SettingsService::DEFAULTS`,
     `HandleInertiaRequests`, `Realtime/Topics.php`, `resources/js/lib/navigation.ts`,
     `bootstrap/app.php` (excepciones de CSRF), `routes/console.php`, `composer.json` (script `dev`),
     `tests/Feature/RouteSmokeTest.php` y la migración `..._grant_payment_method_permissions`.
3. Nombres que ya están tomados o que se confunden:
   - `sales.number` (`C1-000482`) es el **número interno del tiquete** y no cambia. El número fiscal
     (prefijo y número de la resolución) es otro y vive en el documento fiscal. Nunca lo escribas en
     `sales.number`, por la misma razón que no se escribe ahí el `legacy_number`.
   - `PaymentGatewaySetting` / `PaymentGatewayCredential` son la pasarela de la plataforma y
     `CompanyPaymentMethod` es la tarjeta de la membresía: nada que ver con esto.
   - El módulo se llama `einvoicing` (permisos, rutas, ajustes, prop compartida). El dominio usa el
     prefijo `Fiscal` (modelos, tablas, servicios, conectores). No inventes un tercer nombre.

---

## 1. Decisiones ya tomadas (no las vuelvas a preguntar)

| Tema | Decisión |
|---|---|
| Opcional | Cada empresa decide si factura electrónicamente, y el módulo viene **apagado**. Una empresa sin fila en `fiscal_profiles`, o con un estado distinto de `live`, no emite nada: mismas pantallas, mismo tiquete y ninguna fila nueva por venta. Las pruebas que hoy existen pasan sin tocarlas. |
| Quién habla con la DIAN | El proveedor tecnológico. El sistema **no** genera XML UBL, no firma, no calcula CUFE ni CUDE y no llama servicios de la DIAN. |
| Conectores | Detrás de la interfaz `FiscalProvider`, como las pasarelas detrás de `PaymentGateway`. Esta entrega trae el conector **de prueba** (`fake`) y el **genérico por API** (`generic`, anexo B). Los de proveedores concretos (Siigo, Facture, BTW…) se escriben uno a la vez, con la documentación del proveedor a la mano (fase 7). |
| Cuentas | Una empresa puede tener varias cuentas de proveedor; se usa **una por ambiente** (pruebas y producción). Cada documento queda amarrado a la cuenta con que nació. |
| Estados de la empresa | `off` (apagada) → `setup` (en preparación) → `live` (activa), y de cualquiera a `off`. Solo los mueve `FiscalActivation`, con su lista de requisitos. En preparación nada se emite por las ventas: se prueba desde el módulo. |
| Documentos de esta entrega | Documento equivalente electrónico POS, factura electrónica de venta, nota crédito y nota de ajuste del documento equivalente. Documento soporte y su nota de ajuste: fase 8, opcional. |
| Numeración | Rangos en `fiscal_numbering_ranges` (por caja, sede o empresa), consumidos con `NumberSequenceService`. Si el conector declara `own_numbering`, el número lo pone el proveedor. |
| Envío | Siempre **después del commit**, por la cola `fiscal`. La venta nunca falla ni espera porque el proveedor falle. |
| Plan | Nodo `einvoicing.*`. La migración no lo agrega a ningún plan: lo decide la plataforma en Planes. Una empresa sin plan lo tiene, como siempre. |
| Plataforma | Plataforma > Facturación electrónica decide qué conectores pueden usar las empresas (`einvoicing.company_providers`) y guarda la UVT del año. |

---

## 2. Qué hay hoy

- Ninguna tabla, servicio ni pantalla de facturación electrónica.
- El tiquete se imprime como si fuera documento equivalente en papel (lo dicen los comentarios de
  `ReceiptService` y de `receipt-print.blade.php`). Desde la Resolución 165 de 2023, quien está obligado
  a facturar electrónicamente tiene que emitir en la caja el documento equivalente electrónico POS: el
  papel solo ya no alcanza.
- `SaleTotalsCalculator` calcula la base línea por línea con `Money::baseFromGross`, pero devuelve un solo
  `tax_total`. `sale_items` guarda `tax_rate`, `discount` y `line_total`, no base ni IVA.
- `sales.rounding_total` guarda el ajuste al redondeo del efectivo.
- Faltan datos que pide la DIAN: DV, tipo de persona, responsabilidades fiscales y municipio DANE de la
  empresa y de los clientes; tipos de documento (`Customer::DOCUMENT_TYPES` solo trae `CC`, `CE`, `NIT` y
  `PA`); la diferencia entre exento y excluido (`Product::TAX_LABELS` rotula el 0 % como «Exento»); el
  medio de pago DIAN de cada medio configurado (el datáfono manual no sabe si fue crédito o débito); la
  identificación de cada caja.
- Todo camino de venta pasa por `SaleService`: caja (`create`, canal `pos`), pedido entregado
  (`OrderService::deliver` → `create`, canal `online`), devolución (`CustomerReturnService::settle` →
  `refund`, que crea la venta en negativo), cambio (`exchangeAtPos` → `refund` + `create`) y anulación
  (`cancel`). Las excepciones son las importaciones: `HistoricalSaleService` no pasa por `create()`, y
  `SaleReturnHistoryImport` sí pasa por `refund()` (con prefijo `IMP` y `legacy_number`).

---

## 3. Base de datos

Todas las fechas `dateTime`; toda la plata `bigInteger` en pesos; estados y tipos como `string` con
constantes en el modelo. Cada columna nueva va en `$fillable` y, si es JSON o cifrada, en `casts()`.

### 3.1 Tablas nuevas

#### `fiscal_profiles`: la empresa como emisor y el estado del módulo

Una fila por empresa. **Sin fila = apagada.** No toques `CompanyProvisioner`: la fila nace cuando alguien
pulsa «Empezar» en el módulo.

| Columna | Tipo | Notas |
|---|---|---|
| `company_id` | FK única, `cascadeOnDelete` | |
| `status` | `string(10)`, defecto `off` | `STATUS_OFF`, `STATUS_SETUP`, `STATUS_LIVE`. Solo lo mueve `FiscalActivation`. |
| `person_type` | `string(10)` nula | `PERSON_LEGAL` (`legal`) o `PERSON_NATURAL` (`natural`) |
| `tax_number` | `string(20)` nula | NIT sin DV, solo dígitos. Al crear la fila se prellena desde `companies.tax_id` (lo que vaya después del guion es el DV) |
| `check_digit` | `string(1)` nula | se valida con `DianCatalog::checkDigit()` |
| `vat_responsible` | `boolean` nula | responsable de IVA |
| `responsibilities` | `json` nula | códigos de `DianCatalog::RESPONSIBILITIES` |
| `economic_activity` | `string(10)` nula | CIIU principal |
| `commercial_registration` | `string(30)` nula | matrícula mercantil |
| `municipality_code` | `string(5)` nula | existe en `dane_municipalities` |
| `address`, `postal_code`, `email`, `phone` | `string` nulas | dirección fiscal, código postal, correo de facturación y teléfono |
| `status_changed_at`, `status_changed_by_user_id` | `dateTime` y FK a `users`, nulas | |
| `activated_at`, `activated_by_user_id` | `dateTime` y FK a `users`, nulas | la primera vez que quedó en `live` |

Razón social, nombre comercial y NIT visible siguen en `companies` (Ajustes > Empresa). El módulo los
muestra con un enlace a Ajustes; no los duplica ni los edita.

#### `fiscal_provider_accounts`: la cuenta de la empresa en un proveedor

Calcada de `payment_gateway_accounts`, y su modelo de `PaymentGatewayAccount`: `publicField()`,
`secretField()`, `maskedSecrets()`, `webhookUrl()` y el token que nace en `creating`.

| Columna | Tipo | Notas |
|---|---|---|
| `company_id` | FK, `cascadeOnDelete` | |
| `provider` | `string(30)` | llave de `FiscalProviderRegistry::DRIVERS` |
| `environment` | `string(12)` | `ENV_TESTING` o `ENV_PRODUCTION` |
| `label` | `string` nula | |
| `public_fields` | `json` nula | |
| `secret_fields` | `text` nula | cast `encrypted:array`; en `$hidden` |
| `webhook_token` | `string(64)` única | en `$hidden` |
| `is_current` | `boolean`, defecto `false` | la que se usa en su ambiente: una por empresa y ambiente. La hace cumplir `FiscalActivation::useAccount()` dentro de una transacción (un índice único no sabe dejar las demás en falso) |
| `verified_at` | `dateTime` nula | última prueba de conexión buena |
| `last_error` | `string(255)` nula | saneado |
| `created_by_user_id`, `updated_by_user_id` | FK a `users`, nulas | |

Una cuenta con documentos no se borra (FK `restrictOnDelete` desde `fiscal_documents`): se deja de usar.

#### `fiscal_numbering_ranges`: la numeración autorizada

| Columna | Tipo | Notas |
|---|---|---|
| `company_id` | FK, `cascadeOnDelete` | |
| `environment` | `string(12)` | |
| `document_type` | `string(20)` | `FiscalDocument::TYPE_*` |
| `store_id`, `register_id` | FK nulas, `restrictOnDelete` | alcance: si hay caja, solo esa caja; si hay sede, esa sede; si no, toda la empresa |
| `resolution_number` | `string(40)` nula | las notas no la llevan |
| `resolution_date` | `date` nula | |
| `prefix` | `string(10)` | valida el largo que admita el anexo técnico vigente |
| `from_number`, `to_number` | `unsignedBigInteger` | |
| `valid_from`, `valid_to` | `date` nulas | |
| `technical_key` | `text` nula, cifrada | solo si el conector la pide |
| `provider_reference` | `string(100)` nula | id del rango en el proveedor, si lo sincroniza |
| `is_active` | `boolean`, defecto `true` | |
| `created_by_user_id` | FK a `users`, nula | |

- El contador vive en `document_counters` con la llave `fiscal:{id}` (cabe en los 30 caracteres de
  `key`). Método nuevo `NumberSequenceService::nextInRange(FiscalNumberingRange $range): int`: bloquea la
  fila, arranca en `from_number - 1` la primera vez, suma uno y lanza `RangeExhausted` si se pasa de
  `to_number`. Nunca `count() + 1`.
- Un rango con documentos no se borra: se desactiva. Dos rangos activos del mismo tipo, ambiente,
  alcance y prefijo no se pueden solapar.
- Por la llave foránea, una caja o una sede con rangos no se puede borrar: `RegisterController` y
  `StoreController` lo dicen con un mensaje claro en vez de dejar que reviente.

#### `fiscal_mappings`: equivalencias con los IDs del proveedor

| Columna | Tipo | Notas |
|---|---|---|
| `company_id` | FK, `cascadeOnDelete` | |
| `provider_account_id` | FK, `cascadeOnDelete` | |
| `type` | `string(30)` | `TYPE_PAYMENT_METHOD`, `TYPE_TAX`, `TYPE_STORE`, `TYPE_REGISTER`, `TYPE_USER`, `TYPE_DOCUMENT_TYPE`, `TYPE_UNIT` |
| `local_key` | `string(60)` | id o clave del sistema, como texto |
| `remote_value` | `string(120)` | |
| `remote_label` | `string` nula | |

Única (`provider_account_id`, `type`, `local_key`). Solo se usan si el conector las pide en `mappings()`.
Es lo que permite conectar un software contable que exige sus propios IDs (medio de pago, impuesto,
centro de costo, vendedor…) sin quemarlos en el código.

#### `fiscal_documents`: el documento fiscal, una foto y no una consulta

Se arma una sola vez, con todo lo que la DIAN necesita, y no se vuelve a leer del maestro: si mañana
cambia el cliente, el artículo o la venta (una devolución a crédito le resta al `total` de la venta
original), lo enviado no cambia. Es la misma idea de `service_snapshot`.

| Columna | Tipo | Notas |
|---|---|---|
| `uuid` | `char(36)` única | referencia externa |
| `revision` | `unsignedSmallInteger`, defecto 1 | sube con «Corregir y reenviar»; la llave de idempotencia ante el proveedor es `uuid-revision` |
| `company_id` | FK, `cascadeOnDelete` | |
| `store_id`, `register_id` | FK nulas, `nullOnDelete` | |
| `sale_id` | FK nula, `restrictOnDelete` | la venta que documenta: la venta (factura o POS), la venta en negativo (nota por devolución) o la venta anulada (nota de anulación) |
| `purchase_order_id` | FK nula | fase 8 |
| `corrects_document_id` | FK a la misma tabla, nula | en una nota, el documento que corrige. La nota no sale antes de que ese esté aceptado |
| `provider_account_id` | FK, `restrictOnDelete` | la cuenta con que nació; no se vuelve a resolver (como `orders.warehouse_id`) |
| `provider` | `string(30)` | |
| `environment` | `string(12)` | |
| `document_type` | `string(20)` | `TYPE_POS`, `TYPE_INVOICE`, `TYPE_CREDIT_NOTE`, `TYPE_POS_ADJUSTMENT`; en la fase 8, `TYPE_SUPPORT` y `TYPE_SUPPORT_ADJUSTMENT` |
| `is_test` | `boolean`, defecto `false` | documento de prueba enviado desde el módulo; no cuelga de ninguna venta |
| `invoice_requested` | `boolean`, defecto `false` | el adquirente pidió la factura a su nombre |
| `correction_concept` | `string(5)` nula | de `DianCatalog::CORRECTION_CONCEPTS` |
| `correction_reason` | `string(255)` nula | |
| `numbering_range_id` | FK nula, `restrictOnDelete` | |
| `prefix`, `number`, `full_number` | `string(10)`, `unsignedBigInteger`, `string(30)`, nulas | se llenan al numerar. Única (`company_id`, `environment`, `full_number`): MariaDB deja repetir `NULL`, que aquí es justo lo que se quiere |
| `status` | `string(12)`, defecto `pending` | ver 5.5 |
| `attempts` | `unsignedSmallInteger`, defecto 0 | intentos del ciclo actual |
| `next_attempt_at`, `locked_until` | `dateTime` nulas | |
| `last_error` | `string(500)` nula | saneado y en español |
| `issued_at` | `dateTime` | fecha y hora de expedición, en Bogotá |
| `payment_form` | `string(10)` | `cash` o `credit` |
| `due_date` | `date` nula | |
| `currency` | `string(3)`, defecto `COP` | |
| `subtotal`, `discount_total`, `tax_total`, `rounding_total`, `total` | `bigInteger` | ver 5.3 |
| `taxes` | `json` | por tributo y tarifa |
| `payments` | `json` | medio configurado, medio DIAN y monto neto |
| `issuer`, `buyer` | `json` | fotos del emisor y del adquirente |
| `pos` | `json` nula | caja, terminal, ubicación, cajero y número interno del tiquete |
| `reference` | `json` nula | en una nota: tipo, número, CUFE o CUDE y fecha del documento corregido |
| `meta` | `json` nula | lo que no es de la DIAN (por ejemplo, la venta de origen de una prueba) |
| `cufe` | `string(128)` nula | CUFE o CUDE, según el tipo |
| `qr_payload` | `text` nula | |
| `provider_document_id` | `string(120)` nula | |
| `validated_at` | `dateTime` nula | |
| `xml_path`, `pdf_path` | `string` nulas | en `Uploads::privateDiskName()` |
| `provider_messages` | `json` nula | mensajes y advertencias, saneados |
| `emailed_at` | `dateTime` nula | |
| `created_by_user_id` | FK a `users`, nula | |

Índices: (`company_id`, `status`, `next_attempt_at`), (`company_id`, `issued_at`) y única (`sale_id`,
`document_type`).

#### `fiscal_document_lines`

| Columna | Tipo | Notas |
|---|---|---|
| `fiscal_document_id` | FK, `cascadeOnDelete` | |
| `line_number` | `unsignedSmallInteger` | |
| `sale_item_id`, `product_id`, `service_id` | FK nulas, `nullOnDelete` | rastro |
| `code` | `string(60)` | |
| `code_scheme` | `string(10)` | `gtin` (código de barras válido) o `internal` (SKU, código del servicio o del concepto) |
| `description` | `string(255)` | |
| `unit_code` | `string(5)` | de `DianCatalog::UNITS` |
| `quantity` | `decimal(12,3)` | siempre positiva |
| `unit_price` | `bigInteger` | con IVA, como se cobró |
| `unit_price_base` | `decimal(20,6)` | sin IVA |
| `gross_total`, `discount`, `line_total` | `bigInteger` | con IVA |
| `discount_base`, `base`, `tax_total` | `bigInteger` | |
| `tax_rate` | `decimal(5,2)` | |
| `vat_treatment` | `string(10)` | `taxed`, `exempt` o `excluded` |
| `taxes` | `json` | `[{code, rate, base, amount}]`; deja sitio a un segundo impuesto por línea |

#### `fiscal_attempts`: la bitácora

| Columna | Tipo | Notas |
|---|---|---|
| `fiscal_document_id` | FK, `cascadeOnDelete` | |
| `action` | `string(15)` | `send`, `fetch`, `webhook`, `download`, `email`, `rebuild` |
| `outcome` | `string(15)` | `accepted`, `rejected`, `processing`, `error` |
| `http_status` | `unsignedSmallInteger` nula | |
| `message` | `string(500)` nula | |
| `payload` | `json` nula | saneado y recortado: nada de llaves, firmas ni certificados |
| `user_id` | FK a `users`, nula | acciones manuales |
| `duration_ms` | `unsignedInteger` nula | |

#### `dane_municipalities`

| Columna | Tipo |
|---|---|
| `code` | `string(5)`, llave primaria |
| `name` | `string(120)` |
| `department_code` | `string(2)` |
| `department_name` | `string(80)` |

No escribas la lista de memoria. Crea el comando `fiscal:import-municipalities {archivo}`, que la carga
desde el CSV oficial de DIVIPOLA del DANE (lo descarga el usuario), idempotente por `code`. Las pruebas y
el seeder de demostración siembran solo los municipios que usan (Bogotá es `11001`).

### 3.2 Columnas nuevas en tablas que ya existen

| Tabla | Columnas | Datos y reglas |
|---|---|---|
| `customers` | `check_digit string(1)`, `person_type string(10)`, `first_names string(120)`, `last_names string(120)`, `vat_responsible boolean`, `responsibilities json`, `municipality_code string(5)`, `postal_code string(10)`, `invoice_email string`, todas nulas | `Customer::DOCUMENT_TYPES` crece (todo cabe en `string(5)`): `CC`, `CE`, `NIT`, `PA`, `TI`, `RC`, `TE`, `DIE`, `NITE`, `NUIP`, `PEP`, `PPT`, con `DOCUMENT_TYPE_LABELS` aparte. No se rellena nada. |
| `products`, `product_families`, `services` | `vat_treatment string(10)`, defecto `taxed` | Valores `taxed`, `exempt`, `excluded`. La migración pone `exempt` donde `tax_rate = 0`, que es lo que la pantalla dice hoy. Un gancho `saving` lo normaliza: tarifa mayor que cero ⇒ `taxed`; tarifa cero con `taxed` ⇒ `exempt`. Así lo respetan también importaciones y seeders. |
| `payment_methods` | `dian_means_code string(5)` nula | Se rellena por `kind`: `cash` → `10`, `transfer` → `47`. Lo demás queda nulo y lo elige la empresa (la lista de requisitos lo pide antes de activar). `PaymentMethodCatalog::DEFAULTS` lo trae para las empresas nuevas. |
| `stores` | `municipality_code string(5)`, `postal_code string(10)`, nulas | |
| `registers` | `terminal_code string(30)`, `terminal_location string(120)`, nulas | Identificación y ubicación de la caja, que pide el documento POS. La pantalla las prellena con el código de la caja y la dirección de la sede. |
| `orders` | `invoice_data json` nula | Los datos de facturación que el cliente pidió al hacer el pedido (tienda o panel). Es una foto: no cambia la ficha del cliente. |
| `suppliers` (fase 8) | `document_type string(5)` defecto `NIT`, `check_digit`, `person_type`, `invoice_obligated boolean` defecto `true`, `municipality_code`, `postal_code`, `invoice_email` | Para el documento soporte. |

`sales`, `sale_items` y `sale_payments` **no cambian**. El estado fiscal no se copia en la venta: lo mueve
la cola, y tocar `Sale` desde ahí recargaría la caja en todas las pestañas (`Topics::ROUTES['pos']`
escucha `sales`).

### 3.3 Catálogo DIAN: `App\Fiscal\DianCatalog`

Constantes con sus etiquetas, en un solo lugar. Llegan al navegador por props; ningún `.tsx` las repite.
**Verifica cada código contra el anexo técnico vigente** (si no lo tienes, pídeselo al usuario). Lo que
no puedas confirmar queda marcado `// confirmar`, y la lista de requisitos no deja activar mientras se use.

| Constante | Contenido |
|---|---|
| `ID_TYPES` | clave del sistema → código DIAN: `CC` 13, `CE` 22, `NIT` 31, `PA` 41, `TI` 12, `RC` 11, `TE` 21, `DIE` 42, `NITE` 50, `NUIP` 91, `PEP` 47, `PPT` 48 |
| `PERSON_TYPES` | `legal` 1, `natural` 2 |
| `RESPONSIBILITIES` | `O-13` Gran contribuyente, `O-15` Autorretenedor, `O-23` Agente de retención en el impuesto sobre las ventas, `O-47` Régimen simple de tributación, `R-99-PN` No aplica (otros) |
| `TAXES` | `01` IVA, `04` INC, `ZZ` No aplica |
| `PAYMENT_FORMS` | `cash` 1 (contado), `credit` 2 (crédito) |
| `PAYMENT_MEANS` | `10` Efectivo, `42` Consignación bancaria, `47` Transferencia débito bancaria, `48` Tarjeta crédito, `49` Tarjeta débito, `ZZZ` Acuerdo mutuo |
| `UNITS` | desde `Product::UNITS`: `unit` 94, `kg` KGM, `g` GRM, `l` LTR, `pack` `// confirmar` |
| `CORRECTION_CONCEPTS` | por tipo de nota, los conceptos del anexo (devolución, anulación, rebaja, ajuste de precio…) |
| `FINAL_CONSUMER` | tipo `CC` (13), número `222222222222`, nombre «Consumidor final» |

Y `DianCatalog::checkDigit(string $nit): string`, el DV con el algoritmo de la DIAN: pesos 3, 7, 13, 17,
19, 23, 29, 37, 41, 43, 47, 53, 59, 67 y 71 de derecha a izquierda; la suma, módulo 11; si el residuo es 0
o 1, ese es el DV, y si no, 11 menos el residuo. Pruébalo con `800197268` → 4 y `890903938` → 8.

### 3.4 Ajustes

`SettingsService::DEFAULTS` (por empresa; se editan en Facturación electrónica > Reglas con su
`FormRequest`):

```php
// Facturación electrónica: solo cuentan con el módulo en `live`.
'einvoicing.pos_document' => 'pos',        // 'pos' | 'invoice': qué sale de la caja cuando nadie pide factura
'einvoicing.invoice_threshold_uvt' => 0,   // desde cuántas UVT la caja factura; 0 = sin tope
'einvoicing.pos_wait_seconds' => 4,        // cuánto espera la caja la respuesta antes de imprimir
'einvoicing.email_buyer' => true,          // enviar el documento al correo del adquirente
'einvoicing.delivery_code' => 'DOMICILIO', // código de la línea de domicilio (no tiene artículo)
```

`PlatformSettingsService::DEFAULTS`:

```php
// Facturación electrónica de las empresas (Plataforma > Facturación electrónica).
'einvoicing.company_providers' => ['fake'],
'einvoicing.uvt_value' => null, // en pesos; la plataforma la actualiza cada año
'einvoicing.uvt_year' => null,
```

---

## 4. Conectores: `app/Fiscal/Providers`

### 4.1 La interfaz

```php
namespace App\Fiscal\Providers;

interface FiscalProvider
{
    public const CAP_POS = 'pos';                       // documento equivalente electrónico POS
    public const CAP_INVOICE = 'invoice';               // factura electrónica de venta
    public const CAP_CREDIT_NOTE = 'credit_note';
    public const CAP_POS_ADJUSTMENT = 'pos_adjustment';
    public const CAP_SUPPORT_DOCUMENT = 'support_document';
    public const CAP_OWN_NUMBERING = 'own_numbering';   // el proveedor pone el número
    public const CAP_NUMBERING_SYNC = 'numbering_sync'; // trae las resoluciones de la DIAN
    public const CAP_SANDBOX = 'sandbox';               // tiene ambiente de pruebas
    public const CAP_ASYNC = 'async';                   // responde «recibido» y el resultado llega después
    public const CAP_WEBHOOK = 'webhook';
    public const CAP_PDF = 'pdf';
    public const CAP_XML = 'xml';
    public const CAP_EMAIL = 'email';                   // el proveedor le escribe al adquirente

    public function provider(): string;

    public function label(): string;

    /** Una o dos frases para la pantalla de elegir proveedor. */
    public function description(): string;

    /** @return list<array{key: string, label: string, secret: bool, required: bool, hint?: string, options?: array<string, string>}> */
    public function fields(): array;

    /** @return list<string> */
    public function capabilities(): array;

    /** @return list<array{type: string, label: string, required: bool, remote_options: bool}> */
    public function mappings(): array;

    /** @return list<array{value: string, label: string}> */
    public function remoteOptions(FiscalProviderAccount $account, string $type): array;

    /** Nombre y NIT del proveedor o del software, para el tiquete. */
    public function softwareInfo(FiscalProviderAccount $account): array;

    public function webhookInstructions(): string;

    public function test(FiscalProviderAccount $account): ProviderTestResult;

    public function send(CanonicalDocument $document, FiscalProviderAccount $account): ProviderResult;

    /** Relee el estado en el proveedor: la fuente de la verdad, por encima de lo que diga un aviso. */
    public function fetch(FiscalDocument $document, FiscalProviderAccount $account): ?ProviderResult;

    public function verifyWebhook(Request $request, FiscalProviderAccount $account): ?ProviderEvent;

    /** Contenido del PDF o del XML, si el conector declara `pdf` o `xml`. */
    public function download(FiscalDocument $document, FiscalProviderAccount $account, string $format): ?string;

    public function email(FiscalDocument $document, FiscalProviderAccount $account, string $to): bool;

    /** @return list<array<string, mixed>> */
    public function numberingRanges(FiscalProviderAccount $account): array;
}
```

Reglas de todos los conectores (van en el docblock de la interfaz, como en `PaymentGateway`):

- Reciben un `CanonicalDocument`, nunca un modelo de Eloquent ni una consulta: el conector traduce, no
  busca. Si un proveedor pide IDs propios, salen de `fiscal_mappings`.
- La plata va en COP entero. Si el proveedor pide decimales o centavos, la conversión se hace **en el
  conector** y en ningún otro lado.
- Nada de llaves, tokens, certificados ni firmas en logs, en `fiscal_attempts.payload` ni en los mensajes
  que se guardan (`AbstractFiscalProvider::sanitize()`).
- `capabilities()` solo declara lo que existe y funciona; la pantalla no ofrece lo que el conector no
  declara.
- El contrato verificado de cada proveedor (URLs por ambiente, autenticación, formatos, códigos de error,
  límites) se resume en `config/<proveedor>.php` **con la fecha en que se verificó**, como
  `config/wompi.php`. Si no tienes la documentación, no inventes endpoints: detente y pídela.

### 4.2 Lo común: `AbstractFiscalProvider`

Igual que `AbstractGateway`: `unsupported()` para lo que no se ofrece, `supports()`, `http()` con tiempos
de espera (10 s para conectar, 20 s para responder), `host()` por ambiente leído del `config` y nunca de
un formulario, `sanitize()` y `safeMessage()`.

### 4.3 El registro: `FiscalProviderRegistry`

`DRIVERS = ['fake' => FakeFiscalProvider::class, 'generic' => GenericApiProvider::class]`, con `for()`,
`exists()`, `isEnabled()` (lee `einvoicing.company_providers` de `PlatformSettingsService`) y
`catalogue()` para las pantallas (nombre, descripción, llaves, capacidades, equivalencias e instrucciones
del webhook). Igual que `GatewayRegistry`.

### 4.4 Lo que va y lo que vuelve

- `CanonicalDocument` (`fromModel(FiscalDocument)`, `toArray()`): el documento en el formato propio del
  sistema, esquema 1 (anexo B). Es lo único que ven los conectores.
- `ProviderResult`: `status` (`accepted`, `rejected`, `processing` o `error`), `retryable`, `prefix` y
  `number` (si numera el proveedor), `cufe`, `qrPayload`, `providerDocumentId`, `validatedAt`,
  `messages`, `httpStatus` y `raw` (saneado).
- `ProviderEvent`: a qué documento se refiere (`uuid` o id del proveedor) y qué dice. Nunca se le cree sin
  `fetch()`.
- `ProviderTestResult`: `ok`, `message` y `details`.

### 4.5 El conector de prueba: `FakeFiscalProvider` (`fake`)

- Solo en ambiente de pruebas: `FiscalActivation` no deja usarlo como cuenta de producción.
- Acepta al instante con un CUFE o CUDE falso (`hash('sha384', "{uuid}-{revision}")`) y un QR que se ve
  falso a propósito.
- El campo `behavior` de la cuenta simula casos: `accept` (por defecto), `reject`, `flaky` (falla el
  primer intento) y `async` (responde `processing` y acepta en el `fetch()`). El campo `own_numbering`
  (sí/no) prueba los dos modos de numeración.
- Todo lo que emite dice «Documento de prueba, sin validez fiscal». Sirve para las pruebas, para la
  demostración y para que una empresa ensaye el flujo completo antes de contratar proveedor.

### 4.6 El conector genérico: `GenericApiProvider` (`generic`)

Para «cualquier proveedor»: manda el `CanonicalDocument` en JSON, firmado, a la URL que configure la
empresa, y entiende una respuesta estándar. Así un integrador conecta un proveedor sin conector propio con
un servicio intermedio, sin tocar este código. El contrato está en el anexo B. La plataforma lo enciende a
mano (no viene en `einvoicing.company_providers`) y la URL tiene que ser `https`.

---

## 5. Servicios del dominio: `app/Services/Fiscal`

### 5.1 `FiscalDocumentService`: el único punto de entrada

- `forSale(Sale $sale, array $context = []): ?FiscalDocument`. El contexto admite `requested` (bool: el
  adquirente pidió factura), `buyer` (la foto de facturación de un pedido) y `skip` (bool).
- `forRefund(Sale $refund, Sale $original): ?FiscalDocument`.
- `forCancellation(Sale $sale, string $reason, User $user): ?FiscalDocument`.
- `sendTest(FiscalProviderAccount $account, string $documentType, ?Sale $source, ?FiscalDocument $corrects, User $user): FiscalDocument`.
- `rebuild(FiscalDocument $document, User $user)`, `retry(...)` y `sendNow(...)`, para la bandeja.

Los tres primeros devuelven `null` de inmediato si la empresa no emite (`FiscalActivation::emits()`, ver
5.6). Crean la fila **dentro de la transacción de quien los llama**, así un `rollBack` se la lleva, y
despachan el envío con `SendFiscalDocument::dispatch($id)->onQueue('fiscal')->afterCommit()`.

### 5.2 `FiscalDocumentPolicy`: qué documento sale

| Caso | Documento | Adquirente |
|---|---|---|
| Venta de caja y nadie pide factura | `TYPE_POS` (o `TYPE_INVOICE` si `einvoicing.pos_document = invoice`) | Consumidor final |
| Venta de caja con «Factura electrónica» | `TYPE_INVOICE` | El cliente de la venta, con sus datos fiscales completos |
| Venta de caja que llega al tope (`total ≥ invoice_threshold_uvt × uvt_value`, con tope y UVT cargados) | `TYPE_INVOICE` | Consumidor final, salvo que pida factura |
| Venta a crédito | `TYPE_INVOICE` | El cliente: la cartera es suya |
| Pedido entregado (canal `online`) | `TYPE_INVOICE` | La foto `orders.invoice_data` si la pidió; si no, consumidor final |
| Venta en negativo (devolución, o la parte devuelta de un cambio) | Nota crédito si el original es factura; nota de ajuste si es POS | El del documento original |
| Anulación | Nota del mismo tipo, con el concepto de anulación | El del documento original |
| Venta original sin documento (vendida con el módulo apagado, o importada) | Ninguno | |
| Ninguna línea con valor | Ninguno | |
| `gateway_preview` o `skip` | Ninguno, sin tocar contadores | |

El cliente genérico (`Customer::isGenericConsumer()`) siempre se presenta como
`DianCatalog::FINAL_CONSUMER`, se llame como se llame su ficha, y nunca se le escribe al correo.

### 5.3 `FiscalDocumentBuilder` y `FiscalTotals`: la foto

**Líneas**

- Entran las líneas de la venta con `line_total ≠ 0`. Los artículos de $0 de un servicio cerrado
  (`bundled`) no entran: son consumo, no venta (la misma idea de `COUNTS_AS_SOLD_SQL`). En `itemized` sí
  entran, porque se cobran.
- Código: el de barras si es un GTIN válido (`ProductNormalizer::ean()`, siempre como texto), con
  `code_scheme = gtin`; si no, el SKU (`internal`). Un servicio usa su código, y la línea sin artículo (el
  domicilio), `einvoicing.delivery_code`.
- Unidad: `DianCatalog::UNITS[$product->unit]`; servicios y líneas sin artículo, `94`.
- Tratamiento: el `vat_treatment` del artículo o del servicio. Una línea sin artículo con tarifa cero
  queda `exempt`.
- Cálculo por línea, en pesos enteros y con la misma regla de `SaleTotalsCalculator`:
  - `gross_total = round(quantity × unit_price)`; `line_total` es el de la venta, y `gross_total −
    discount` tiene que dar lo mismo;
  - `base = Money::baseFromGross(line_total, tax_rate)` y `tax_total = line_total − base`;
  - `discount_base = Money::baseFromGross(gross_total, tax_rate) − base`;
  - `unit_price_base = Money::baseFromGross(gross_total, tax_rate) / quantity`, con seis decimales (por
    los artículos al peso);
  - `taxes`: IVA (`01`) a la tarifa de la línea para `taxed` y `exempt` (este con valor cero); `excluded`
    va sin IVA y el conector decide cómo se expresa.
- **Venta en negativo**: ahí `unit_price` es el precio de lista, `discount` vale 0 y `line_total` ya viene
  neto del descuento original. La línea de la nota sale de `abs(line_total)` y `abs(quantity)` (precio
  unitario = `line_total / quantity`), nunca de `quantity × unit_price`.
- **Anulación**: la nota copia las líneas, los impuestos y los totales del **documento original**, no de
  la venta.

**Totales** (`FiscalTotals`)

- `subtotal = Σ base`, `tax_total = Σ tax_total`, `discount_total = Σ discount`, `rounding_total` es el de
  la venta (`sales.rounding_total`) y `total = Σ line_total + rounding_total`.
- `taxes`: agrupados por tributo y tarifa, sumando las bases y los impuestos de las líneas; nunca se
  recalculan sobre la suma.
- Al crearse el documento de una venta, `subtotal`, `tax_total` y `total` son **exactamente** los de la
  venta. Si no cuadran, el documento nace `rejected` con `last_error` «Los totales no cuadran con la
  venta» y aparece en la bandeja; la venta sigue.

**Pagos**: por cada `sale_payment`, `netAmount()` (el efectivo trae el cambio adentro), el medio
configurado y su `dian_means_code` (o su equivalencia en el proveedor). El crédito pone
`payment_form = credit` y `due_date = sales.due_date`.

**Emisor**: el perfil fiscal, la razón social y el nombre comercial de `companies`, la sede y
`softwareInfo()` del conector.

**Adquirente**: tipo y número de documento (con su código DIAN), DV, tipo de persona, nombre o razón
social, nombres y apellidos, responsable de IVA, responsabilidades, correo (`invoice_email`, si no
`email`), teléfono, dirección, municipio y código postal. Para el consumidor final, `FINAL_CONSUMER`.

**Caja** (`pos`): código y nombre de la caja, `terminal_code`, `terminal_location`, el cajero
(`Sale::user`), el vendedor (`Sale::seller`) y el número interno (`sales.number`).

**Datos que faltan**: el constructor nunca lanza una excepción que tumbe la venta. Si falta un dato
obligatorio (el municipio del emisor, por ejemplo), el documento nace `rejected` con un `last_error` que
dice qué falta y dónde se arregla. La caja y el checkout validan antes de cobrar lo que depende de ellos:
los datos del adquirente que pidió factura.

### 5.4 `FiscalNumbering`

- `resolveRange(FiscalDocument)`: el rango activo y vigente hoy para empresa, ambiente y tipo, buscando
  caja → sede → empresa.
- `assign(FiscalDocument)`: si la cuenta declara `own_numbering`, no hace nada; si no, `nextInRange()` y
  llena `prefix`, `number`, `full_number` y `numbering_range_id`.
- Se llama dentro de la transacción de la venta. Si no hay rango (o se agotó), el documento queda
  `pending` sin número, con `last_error` «No hay numeración vigente para …» y aviso en el resumen; el
  barrido lo numera cuando aparezca un rango. La venta no se cae.
- Un documento numerado **nunca** pide otro número: ni al reintentar, ni al corregir, ni al cambiar de
  cuenta.

### 5.5 `FiscalDispatcher`: estados, cola y barrido

| Estado | Significa | Sale de ahí por |
|---|---|---|
| `pending` | listo para enviar, o esperando `next_attempt_at` | el trabajo lo toma |
| `sending` | un trabajo lo tiene tomado (`locked_until`) | el resultado; si el trabajo murió, el barrido lo pasa a `processing` |
| `processing` | enviado y sin resultado (proveedor asíncrono, o tiempo de espera agotado) | `fetch()` en el barrido, o el webhook |
| `accepted` | validado | es final |
| `rejected` | rechazado por contenido, o le faltan datos | «Corregir y reenviar» |
| `failed` | se agotaron los reintentos por fallas técnicas | «Reintentar» |

- El trabajo `SendFiscalDocument` va en la cola `fiscal`, despachado con `afterCommit()`, y corre dentro
  de `TenantContext::within($empresa)`: los servicios consultan con `CompanyScope`.
- Toma el documento con la fila bloqueada en una transacción corta. Si es una nota y su documento no está
  `accepted`, la reprograma un minuto sin contar intento. Si le falta número, lo numera. Lo pasa a
  `sending` con `locked_until = now + 2 min` y suma el intento. La llamada al proveedor va **fuera** de la
  transacción.
- Con el resultado:
  - `accepted` guarda CUFE o CUDE, QR, número (si lo puso el proveedor), `validated_at` y el id;
  - `rejected` guarda los mensajes y no se reintenta solo;
  - `processing` programa un `fetch()`;
  - un error reintentable lo devuelve a `pending` con espera de 1, 2, 5, 10, 30, 60, 120, 240 y 480
    minutos, y después lo deja en `failed`.
- Si se agotó el tiempo de espera o la respuesta no se entiende, el documento queda `processing` y lo
  siguiente es `fetch()`, nunca reenviar a ciegas. Si el proveedor dice que no lo tiene, vuelve a
  `pending` con el mismo número.
- El comando `fiscal:dispatch` corre cada minuto y sin solaparse (`routes/console.php`). Toma los
  `pending` vencidos, hace `fetch()` de los `processing` vencidos y recupera los `sending` con
  `locked_until` pasado, con un tope de documentos por corrida.
- Cada paso deja su fila en `fiscal_attempts`. El trabajo nunca toca `Sale`.

### 5.6 `FiscalActivation`: estados, cuentas y requisitos

- `start(Company)`: crea la fila en `setup` y prellena NIT y DV desde `companies.tax_id`.
- `moveTo(Company, string $status, User)`: valida la lista de requisitos del estado de destino, guarda
  quién y cuándo, y deja constancia en `AccessLog`. A `off` siempre se puede ir; lo que ya está numerado se
  sigue enviando.
- `useAccount(FiscalProviderAccount)`: la marca como la actual de su ambiente y apaga las demás de ese
  ambiente, en una transacción. Exige `verified_at`.
- `emits(int $companyId): bool`: `live` y plan con `einvoicing.*`. Memorizado por petición: una consulta,
  no una por línea.
- `checklist(Company)`: lista de `{key, label, ok, blocking, hint, link}` para pasar a `live`. La pinta el
  resumen y la devuelve `moveTo` cuando algo falta.

| Requisito para activar | |
|---|---|
| Datos del emisor completos y DV válido | bloquea |
| Plan con `einvoicing.*` | bloquea |
| Cuenta de producción en uso, probada y que no sea `fake` | bloquea |
| Numeración de producción vigente para POS y factura que cubra cada caja activa, y numeración de notas (salvo `own_numbering`) | bloquea |
| Medio DIAN, o su equivalencia, en cada medio de pago activo | bloquea |
| Equivalencias que el conector marca como obligatorias | bloquea |
| Documentos de prueba aceptados con el mismo proveedor: POS, factura y una nota (si el conector no declara `sandbox`, basta la prueba de conexión de producción) | bloquea |
| UVT del año cargada (solo si hay tope en UVT) | bloquea |
| NIT de Ajustes > Empresa igual al del perfil | aviso |
| Sedes con municipio DANE y cajas con identificación | aviso |
| Artículos al 0 %: revisar cuáles son exentos y cuáles excluidos (con el número y un enlace al listado filtrado) | aviso |

### 5.7 Archivos y correo

- Al quedar `accepted`, si el conector declara `pdf` o `xml`, se descargan y se guardan en el disco
  privado (`Uploads::privateDisk()`, ruta `fiscal/{empresa}/{año}/{full_number}.pdf|xml`). Si la descarga
  falla, el documento sigue aceptado y se reintenta en el barrido o desde el detalle.
- Correo al adquirente (nunca al consumidor final), si `einvoicing.email_buyer`: con `email()` si el
  conector lo declara; si no, la notificación `FiscalDocumentIssued` con el PDF y el XML adjuntos, por el
  mailer por defecto y dentro de `try` («Correo»). Marca `emailed_at` y deja su fila en la bitácora.
- Se sirven con `Uploads::privateDisk()->response()`, detrás de `einvoicing.documents.download` en el
  panel o del dueño del pedido en la tienda.

---

## 6. Cambios en los módulos que ya existen

### 6.1 Ventas: `SaleService`

- `create()`: al final, dentro de la transacción, `FiscalDocumentService::forSale($sale, $data['einvoice']
  ?? [])`. Con `gateway_preview` no se llama: la previa se deshace igual, y así tampoco bloquea el
  contador del rango mientras dura.
- `refund()`: después de crear la venta en negativo, `forRefund($refund, $original)`, salvo
  `$options['einvoice'] === false`.
- `cancel()`: dentro de su transacción, `forCancellation($sale, $reason, $user)`. `assertCancellable` no
  cambia. Un documento validado no se anula: la anulación es una nota.
- Nada más. La venta no espera ni lee el resultado del proveedor.

### 6.2 Devoluciones y cambios

- `CustomerReturnService` no cambia: pasa por `refund()` y `create()`, y la nota del cambio y el documento
  nuevo salen solos.
- `CustomerReturns/Show.tsx` y el documento impreso de la devolución (`CustomerReturnDocument`,
  `pos.returns.print`) muestran la nota (tipo, número, estado y CUDE) cuando existe.

### 6.3 Pedidos y tienda en línea

- `OrderService::create` guarda `invoice_data`: una foto validada con tipo y número de documento, DV, tipo
  de persona, nombre o razón social, correo, dirección, municipio, responsable de IVA y responsabilidades.
- `OrderService::deliver` le pasa a `SaleService::create` el dato
  `einvoice: ['requested' => $order->invoice_data !== null, 'buyer' => $order->invoice_data]`.
- `Storefront/CheckoutController::store` y `Checkout.tsx`: con la empresa en `live`, la casilla «Necesito
  factura electrónica a mi nombre o al de mi empresa». Se prellena con la cuenta del cliente y se valida
  con su propio `FormRequest`. Sin la casilla, el pedido sale a consumidor final. Con el módulo apagado, la
  casilla no existe.
- `Orders/Form.tsx` (pedido desde el panel): la misma opción.
- «Mis pedidos» (`Storefront/Orders.tsx`, `OrderTracking.tsx`): el enlace «Descargar factura (PDF)»
  cuando la venta del pedido tiene documento aceptado con PDF. La ruta va con `customer.auth` y solo
  entrega el PDF al dueño del pedido.
- El buscador de municipios del checkout es una ruta `GET` bajo `/tienda`, con `customer.auth` y
  `throttle`. Toda ruta fija nueva de `/tienda` (como `municipios`) va en `Company::RESERVED_SLUGS`.

### 6.4 Importaciones

- `SaleReturnHistoryImport` llama `refund(..., ['einvoice' => false, ...])`. `HistoricalSaleService` no
  pasa por `create()`, así que no emite; déjalo dicho en su docblock.
- `CustomerImport`: `tipo_documento` acepta las claves nuevas, y se suman las columnas opcionales `dv`,
  `tipo_persona`, `nombres`, `apellidos`, `responsable_iva`, `responsabilidades` (separadas por `;`),
  `municipio_dane`, `codigo_postal` y `correo_factura`. Exportar escribe las mismas (`MasterImport::aliases`).
- `ProductImport` y `ServiceImport`: la columna `iva` acepta `19`, `5`, `0`, `exento` y `excluido`, y
  exportar escribe `exento` o `excluido` en vez de `0`.

### 6.5 Caja

- `Pos/Sale.tsx`: con la empresa en `live`, junto al cliente, el interruptor «Factura electrónica». Al
  encenderlo:
  - exige cliente, y si le faltan datos abre el diálogo «Datos de facturación» con solo lo que falta
    (tipo y número de documento con el DV calculado, tipo de persona, nombres y apellidos o razón social,
    correo, dirección, municipio, responsable de IVA y responsabilidades);
  - una venta a crédito lo enciende sola y no deja apagarlo;
  - si el tiquete llega al tope en UVT, la caja avisa «Esta venta sale como factura electrónica» (el
    servidor decide igual).
- Endpoints nuevos con el permiso nuevo `pos.sale.fiscal_buyer` y un `FormRequest` cada uno:
  `POST pos/clientes/facturacion` (crear el adquirente) y `PUT pos/clientes/{customer}/facturacion`
  (completar o corregir solo sus datos fiscales; no toca cupo ni plazos).
- `StorePosSaleRequest`: `einvoice_requested` (bool). Si es verdadero, `customer_id` es obligatorio y el
  cliente tiene que pasar `FiscalBuyerRules`; el error dice qué falta. El controlador lo pasa como
  `einvoice.requested`.
- `PosCustomerPresenter`: `fiscal_ready` y `fiscal_missing` (las etiquetas de lo que falta).
- `HeldSale`: el tiquete suspendido guarda la marca en `payload`.
- Después de cobrar, el diálogo de confirmación consulta `GET pos/ventas/{sale}/documento-electronico`
  (`pos.sale.view`; un GET que no escribe nada) cada segundo, hasta `einvoicing.pos_wait_seconds`. Muestra
  «Enviando a la DIAN…», «Aceptado» o «En proceso». La impresión automática espera ese tiempo como máximo;
  si no hay respuesta, imprime con «Documento electrónico en proceso» y se reimprime desde «Ventas
  recientes».
- La caja **no** escucha el tema `einvoicing` del tiempo real: recargarla en medio de una venta sería peor
  que esperar un segundo.

### 6.6 Tiquete

- `ReceiptService::viewData()` agrega `fiscal`. Es nulo si la venta no tiene documento, y entonces el
  tiquete sale idéntico al de hoy. Con documento, lleva:
  - el título según el tipo («Documento equivalente electrónico POS», «Factura electrónica de venta»,
    «Nota crédito», «Nota de ajuste…») y el número fiscal;
  - el CUFE o el CUDE, y el QR (`codeSvg('qr', qr_payload)`);
  - el texto de la resolución, armado desde el rango: número, fecha, prefijo, desde, hasta y vigencia;
  - el proveedor y el software (`issuer.software`);
  - el IVA por tarifa (hoy sale en un solo renglón), la forma y los medios de pago, y el adquirente si no
    es consumidor final;
  - «Documento de prueba, sin validez fiscal» en las pruebas, y «Documento electrónico en proceso», sin
    QR, mientras no esté aceptado.
- `receipt-print.blade.php` y `ReceiptPreview.tsx` cambian juntos. La vista previa de Ajustes muestra un
  bloque de ejemplo cuando el módulo no está apagado. El código de `receipt.code` sigue aparte.
- Corrige los comentarios que dicen que el tiquete «puede ser documento equivalente»: con el módulo
  encendido, el documento es el electrónico y el tiquete es su representación impresa.

### 6.7 Ventas en el panel

- `/ventas` (`SaleController::index`, `Sales/Index.tsx`): con el módulo distinto de `off`, la columna
  «Documento» (tipo, número y estado) y el filtro por estado. Sale de un `with` del documento, sin columnas
  nuevas en `sales`.
- `/ventas/{sale}` (`Sales/Show.tsx`): la tarjeta «Documento electrónico» con estado, número, CUFE, la
  nota de anulación si la hay y las acciones que el usuario pueda hacer (ver en la bandeja, descargar,
  reenviar).

### 6.8 Clientes

- `CustomerController`: la validación pasa a `StoreCustomerRequest` y `UpdateCustomerRequest` (la regla de
  un `FormRequest` por acción). Los datos fiscales son opcionales al guardar, pero si vienen se validan: el
  DV con `checkDigit()` cuando el tipo es `NIT`, el municipio contra `dane_municipalities`, y las
  responsabilidades y el tipo de persona contra sus listas.
- `Customers/Index.tsx` (el formulario) y `Customers/Show.tsx`: la sección «Datos de facturación», visible
  con el módulo distinto de `off`. El DV se calcula solo al escribir un NIT.
- La regla «¿se le puede facturar a este cliente?» (`FiscalBuyerRules`) vive en un solo lugar, y la usan
  la caja, el checkout y el constructor.

### 6.9 Artículos, familias y servicios

- El selector de IVA pasa a cuatro opciones: «IVA 19 %», «IVA 5 %», «Exento (0 %)» y «Excluido». Llena
  `tax_rate` y `vat_treatment`. Siempre visible: es un dato del artículo, no del módulo.
- `ProductFamilyService::COMMON` suma `vat_treatment`, y la revisión al agrupar compara también el
  tratamiento (el mensaje «el IVA no coincide» cubre exento y excluido).
- `StoreProductRequest`, `UpdateProductRequest`, los de familias y los de servicios validan la combinación:
  una tarifa mayor que cero solo va con `taxed`.

### 6.10 Medios de pago

- `MethodFormModal.tsx`: el campo «Medio de pago para la DIAN», visible con el módulo distinto de `off`.
  En los medios del sistema (`store_credit`, `exchange`) es lo único que se puede editar.
- `StorePaymentMethodRequest` y `UpdatePaymentMethodRequest`: `dian_means_code` nulo o de
  `DianCatalog::PAYMENT_MEANS`.
- `PaymentMethodCatalog::DEFAULTS`: el código de fábrica donde no hay duda (efectivo y transferencia).

### 6.11 Sedes y cajas

- `Stores/Index.tsx`: municipio (con el buscador) y código postal, visibles con el módulo distinto de
  `off`.
- `Registers/Index.tsx`: identificación y ubicación de la caja, visibles igual.

### 6.12 Infraestructura

- `HandleInertiaRequests`: la prop compartida `einvoicing = {status, available}` de la empresa activa
  (`TenantContext`, guard `web`), en una sola consulta; es nula en el modo consolidado.
- `navigation.ts`: «Facturación electrónica» en el grupo Empresa, después de «Medios de pago»
  (`einvoicing.index`, permiso `einvoicing.index.view`), con un icono de Phosphor importado uno por uno.
  En Plataforma, «Facturación electrónica» (`platform.einvoicing.index`, `superAdminOnly`).
- `Realtime/Topics.php`: `FiscalDocument::class => 'einvoicing'` en `MODELS`; en `ROUTES`,
  `'einvoicing' => ['einvoicing']`, y `einvoicing` se suma a `sales`. Nunca a `pos`.
- `bootstrap/app.php`: `webhooks/facturacion/*` en las excepciones de CSRF, junto a `webhooks/pagos/*`.
- `routes/console.php`: `fiscal:dispatch` cada minuto y sin solaparse, y `fiscal:alerts` a diario (rango
  por agotarse, resolución por vencer en 30 días o menos, documentos con problemas o con más de dos horas
  en proceso; le escribe a quien tenga `einvoicing.setup.edit` en esa empresa).
- `composer.json`, script `dev`: `php artisan queue:listen --queue=fiscal,default --tries=1`. En el README,
  un worker de la cola `fiscal` en producción.

---

## 7. El módulo «Facturación electrónica»: la configuración de cada empresa

Es la pantalla que convierte «quiero facturar electrónicamente» en una lista corta de pasos. Se tiene que
entender sin saber de UBL ni de anexos técnicos, y quien no la necesita no tiene que hacer nada.

### 7.1 Rutas

Todas van dentro del grupo de rutas de empresa (`company.selected`), con las fijas antes de las que
llevan parámetro. Controladores en `App\Http\Controllers\Fiscal`, requests en `App\Http\Requests\Fiscal`.
Páginas en `resources/js/pages/EInvoicing/`.

| Método | URI | Nombre | Acción | Permiso |
|---|---|---|---|---|
| GET | `facturacion-electronica` | `einvoicing.index` | `OverviewController@index` | `einvoicing.index.view` |
| POST | `facturacion-electronica/empezar` | `einvoicing.start` | `OverviewController@start` | `einvoicing.index.activate` |
| PATCH | `facturacion-electronica/estado` | `einvoicing.status` | `OverviewController@status` | `einvoicing.index.activate` |
| GET | `facturacion-electronica/configuracion` | `einvoicing.setup` | `SetupController@index` | `einvoicing.setup.view` |
| PUT | `facturacion-electronica/empresa` | `einvoicing.profile.update` | `ProfileController@update` | `einvoicing.setup.edit` |
| PUT | `facturacion-electronica/reglas` | `einvoicing.rules.update` | `RulesController@update` | `einvoicing.setup.edit` |
| POST | `facturacion-electronica/cuentas` | `einvoicing.accounts.store` | `AccountController@store` | `einvoicing.setup.connect` |
| PUT | `facturacion-electronica/cuentas/{account}` | `einvoicing.accounts.update` | `AccountController@update` | `einvoicing.setup.connect` |
| POST | `facturacion-electronica/cuentas/{account}/usar` | `einvoicing.accounts.use` | `AccountController@use` | `einvoicing.setup.connect` |
| POST | `facturacion-electronica/cuentas/{account}/token` | `einvoicing.accounts.rotate` | `AccountController@rotate` | `einvoicing.setup.connect` |
| POST | `facturacion-electronica/cuentas/{account}/probar` | `einvoicing.accounts.test` | `AccountController@test` (`throttle:10,1`) | `einvoicing.setup.test` |
| DELETE | `facturacion-electronica/cuentas/{account}` | `einvoicing.accounts.destroy` | `AccountController@destroy` (solo sin documentos) | `einvoicing.setup.connect` |
| POST | `facturacion-electronica/numeracion` | `einvoicing.ranges.store` | `RangeController@store` | `einvoicing.setup.edit` |
| POST | `facturacion-electronica/numeracion/sincronizar` | `einvoicing.ranges.sync` | `RangeController@sync` (solo con `numbering_sync`) | `einvoicing.setup.edit` |
| PUT | `facturacion-electronica/numeracion/{range}` | `einvoicing.ranges.update` | `RangeController@update` | `einvoicing.setup.edit` |
| PUT | `facturacion-electronica/equivalencias` | `einvoicing.mappings.update` | `MappingController@update` | `einvoicing.setup.edit` |
| POST | `facturacion-electronica/pruebas` | `einvoicing.tests.store` | `TestDocumentController@store` | `einvoicing.setup.test` |
| GET | `facturacion-electronica/documentos` | `einvoicing.documents.index` | `DocumentController@index` | `einvoicing.documents.view` |
| GET | `facturacion-electronica/documentos/{document}` | `einvoicing.documents.show` | `DocumentController@show` | `einvoicing.documents.view` |
| POST | `facturacion-electronica/documentos/{document}/enviar` | `einvoicing.documents.send` | `DocumentController@send` | `einvoicing.documents.retry` |
| POST | `facturacion-electronica/documentos/{document}/reintentar` | `einvoicing.documents.retry` | `DocumentController@retry` | `einvoicing.documents.retry` |
| POST | `facturacion-electronica/documentos/{document}/corregir` | `einvoicing.documents.rebuild` | `DocumentController@rebuild` | `einvoicing.documents.retry` |
| POST | `facturacion-electronica/documentos/{document}/correo` | `einvoicing.documents.resend` | `DocumentController@resend` | `einvoicing.documents.resend` |
| GET | `facturacion-electronica/documentos/{document}/{format}` | `einvoicing.documents.download` | `DocumentController@download` (`whereIn('format', ['pdf', 'xml'])`) | `einvoicing.documents.download` |
| GET | `catalogos/municipios` | `catalogs.municipalities` | `MunicipalityController@search` | `einvoicing.setup.edit\|customers.index.create\|customers.index.edit\|stores.index.edit\|pos.sale.fiscal_buyer` |
| GET | `pos/ventas/{sale}/documento-electronico` | `pos.sales.fiscal` | `Pos\SaleController@fiscal` | `pos.sale.view` |
| POST | `pos/clientes/facturacion` | `pos.customers.fiscal.store` | `Pos\FiscalBuyerController@store` | `pos.sale.fiscal_buyer` |
| PUT | `pos/clientes/{customer}/facturacion` | `pos.customers.fiscal.update` | `Pos\FiscalBuyerController@update` | `pos.sale.fiscal_buyer` |
| GET | `plataforma/facturacion-electronica` | `platform.einvoicing.index` | `Platform\EInvoicingController@index` | `platform.einvoicing.view` |
| PUT | `plataforma/facturacion-electronica` | `platform.einvoicing.update` | `Platform\EInvoicingController@update` | `platform.einvoicing.edit` |
| GET\|POST | `webhooks/facturacion/{provider}/{token}` | `webhooks.einvoicing` | `Webhooks\FiscalWebhookController` (`throttle:120,1`, sin CSRF) | ninguno: lo protege la firma |

El webhook sigue el orden de `PaymentWebhookController`: 404 si el token no existe o no es de ese
proveedor, 401 si la firma no sirve, relectura con `fetch()` (503 si el proveedor no responde, para que
reintente) y actualización con la fila bloqueada. Un documento que no se reconoce responde 200 sin hacer
nada. Es idempotente.

### 7.2 Resumen (`EInvoicing/Index.tsx`)

Según el estado:

- **Sin fila**: una tarjeta que explica en tres frases qué es, que es opcional y qué se necesita, con el
  botón «Empezar» (si el usuario tiene `einvoicing.index.activate`). Texto en 7.6.
- **`setup`**: la lista de requisitos para activar, cada uno con su estado (listo, falta o aviso) y un
  enlace directo a donde se arregla, y el botón «Activar». El servidor vuelve a validar y, si algo falta,
  responde con la lista.
- **`live`**: «Activa desde …», el proveedor y el ambiente, los documentos de hoy por estado (aceptados,
  en proceso, con problemas) con enlace a la bandeja filtrada, las alertas (rango por agotarse,
  resolución por vencer, documentos con problemas o con más de dos horas en proceso) y «Apagar», con una
  confirmación que explica qué pasa: las ventas nuevas dejan de emitir y lo ya numerado se sigue
  enviando.
- **`off` con datos** (alguien la apagó): «Retomar», que vuelve a `setup` sin perder nada.

### 7.3 Configuración (`EInvoicing/Setup.tsx`): pestañas

Cada pestaña se pinta solo si el usuario tiene su permiso, y «Equivalencias» solo si el conector en uso
las declara («Botones, menús o pestañas sin acción real»).

1. **Empresa**: los datos del emisor (`fiscal_profiles`), con razón social y NIT de Ajustes en solo
   lectura y un enlace para cambiarlos. El DV se calcula y se valida; el municipio sale del buscador; las
   responsabilidades son casillas con su nombre completo.
2. **Proveedor**: tarjetas de los conectores que permite la plataforma, con nombre, descripción y
   capacidades en lenguaje llano («Numera por ti», «Le envía el correo a tu cliente», «Trae tus
   resoluciones»…). Elegir uno abre el formulario armado con `fields()` y el ambiente. Debajo, las cuentas
   guardadas con su estado (probada, en uso, último error) y sus acciones: «Probar conexión», «Usar esta
   cuenta», la URL del webhook con botón de copiar y las instrucciones del conector, y «Rotar token». Las
   llaves secretas se ven enmascaradas, nunca enteras.
3. **Numeración**: tabla de rangos (documento, ambiente, alcance, prefijo, desde y hasta, usados,
   vigencia, estado con sus alertas) y el formulario para agregar o editar. «Traer del proveedor» solo
   aparece si el conector declara `numbering_sync`. Si el conector numera, la pestaña lo dice y no pide
   rangos.
4. **Equivalencias**: por cada tipo que pida el conector, la lista del sistema (medios de pago, sedes,
   cajas, usuarios…) con su valor en el proveedor (de `remoteOptions()` o escrito a mano). Marca las
   obligatorias que faltan.
5. **Reglas**: los ajustes `einvoicing.*` de `SettingsService`: qué sale de la caja por defecto, el tope
   en UVT (con su valor en pesos calculado con la UVT de la plataforma), la espera de la caja, el correo
   al adquirente y el código del domicilio.
6. **Pruebas**: se elige la cuenta de pruebas, una venta reciente (buscador por número) o «Venta de
   ejemplo» armada con dos artículos de la empresa, y el tipo de documento: POS, factura o nota sobre una
   prueba aceptada. «Enviar prueba» muestra el resultado en la misma pantalla: estado, número, CUFE o
   CUDE, los mensajes del proveedor y el PDF, si lo hay. Debajo, las últimas pruebas. Funciona en `setup`
   y en `live`, siempre con una cuenta de pruebas.

### 7.4 Documentos (`EInvoicing/Documents.tsx`, `EInvoicing/DocumentShow.tsx`)

- La bandeja va con `Table`: fecha, documento (tipo y número), venta (enlace), adquirente, total, estado
  (insignia) y acciones. Filtros: estado (todos; con problemas = `rejected` + `failed`; en proceso =
  `pending` + `sending` + `processing`; aceptados), tipo, ambiente (producción por defecto; las pruebas,
  aparte), sede, fechas y búsqueda por número, venta o adquirente. Arriba, los tres contadores del día.
- El detalle muestra el encabezado (tipo, número, estado, CUFE o CUDE, fechas), el emisor, el adquirente,
  las líneas, los impuestos por tarifa, los pagos, el documento que corrige o las notas que lo corrigen,
  y la bitácora (`fiscal_attempts`) con los mensajes del proveedor en lenguaje llano. Las acciones
  dependen del estado y del permiso:
  - «Enviar ahora» (`pending`): corre el mismo trabajo dentro de la petición, como «Importar ahora».
  - «Reintentar» (`failed`): lo devuelve a `pending` y reinicia los intentos.
  - «Corregir y reenviar» (`rejected`): rehace el emisor, el adquirente y los códigos de los artículos
    desde los maestros de hoy (nunca los montos ni los pagos), sube `revision` y lo devuelve a `pending`
    con el mismo número. Antes muestra qué va a cambiar.
  - «Descargar PDF», «Descargar XML» y «Reenviar al correo».

### 7.5 Plataforma > Facturación electrónica (`Platform/EInvoicing/Index.tsx`)

- Los conectores que pueden usar las empresas, en casillas desde `FiscalProviderRegistry::catalogue(false)`,
  igual que Pasarelas para empresas. Apagar uno no borra cuentas: las empresas que lo usan ya no pueden
  elegirlo y el resumen se lo avisa; lo ya numerado se sigue enviando por su cuenta.
- La UVT y su año.
- Una tabla de empresas con el estado del módulo, el proveedor en uso y los documentos con problemas.

### 7.6 Textos

En español de Colombia, con tildes y sin jerga técnica. La tarjeta de inicio, por ejemplo:

> **Factura electrónicamente desde el sistema**
>
> Es opcional. Si la activas, cada venta de la caja sale como documento equivalente electrónico POS (o
> como factura cuando el cliente la pide), y las devoluciones y anulaciones salen como notas. El sistema
> le entrega cada documento a tu proveedor tecnológico, y él lo valida con la DIAN.
>
> Necesitas una cuenta con un proveedor tecnológico, tu resolución de numeración y los datos fiscales de
> la empresa. Si ya facturas con otro sistema, déjala apagada: nada cambia.

Estados del módulo: «Apagada», «En preparación» y «Activa». Estados de un documento: «En espera»,
«Enviando», «En proceso», «Aceptado», «Rechazado» y «Con fallas».

---

## 8. Permisos y plan

En `PermissionHelper::getPermissionMatrix()`:

```php
'einvoicing' => [
    'display' => 'Facturación electrónica',
    'icon' => 'Invoice', // el mismo que use el menú
    'order' => 21,
    'pages' => [
        'index' => [
            'display' => 'Resumen',
            'route' => 'einvoicing.index',
            'actions' => ['view', 'activate'],
            'labels' => [
                'view' => 'Ver el estado de la facturación electrónica',
                'activate' => 'Empezar, activar y apagar la facturación electrónica',
            ],
        ],
        'setup' => [
            'display' => 'Configuración',
            'route' => 'einvoicing.setup',
            'actions' => ['view', 'edit', 'connect', 'test'],
            'labels' => [
                'view' => 'Ver la configuración',
                'edit' => 'Editar los datos fiscales, la numeración, las equivalencias y las reglas',
                'connect' => 'Conectar cuentas del proveedor, cambiar llaves y rotar el token del webhook',
                'test' => 'Probar la conexión y enviar documentos de prueba',
            ],
        ],
        'documents' => [
            'display' => 'Documentos',
            'route' => 'einvoicing.documents.index',
            'actions' => ['view', 'retry', 'download', 'resend'],
            'labels' => [
                'view' => 'Ver los documentos electrónicos',
                'retry' => 'Enviar, reintentar y corregir documentos',
                'download' => 'Descargar el PDF y el XML',
                'resend' => 'Reenviar el documento al correo del adquirente',
            ],
        ],
    ],
],
```

Y además:

- `pos.sale.fiscal_buyer`, en la página `sale` del módulo `pos`: «Registrar y corregir los datos de
  facturación del cliente desde la caja».
- `platform.einvoicing` (`view`, `edit`), en el módulo `platform`, con la ruta `platform.einvoicing.index`.
- La migración `..._grant_einvoicing_permissions`, con el molde de `..._grant_payment_method_permissions`:
  el módulo va a los roles `super_admin` y `admin` y a los usuarios con `settings.index.edit`;
  `pos.sale.fiscal_buyer`, a `supervisor` y `cajero` y a los usuarios con `pos.sale.create`; y
  `platform.einvoicing.*`, a `super_admin`. Su `down()` borra lo que creó.
- `presetPermissions()`: `admin` lo recibe solo (`assignablePermissions()`); suma `pos.sale.fiscal_buyer`
  a `cajero` y a `supervisor`.
- Plan: `einvoicing.*` sale del árbol. No lo agregues a `LEGACY_BASE` ni a ningún plan. Si un plan deja de
  incluirlo, la empresa deja de emitir para las ventas nuevas (lo ya numerado se sigue enviando) y el
  módulo responde el 403 de plan («Tu plan no incluye…»).
- Cada permiso nuevo lo exige al menos una ruta («Permisos en el catálogo que ninguna ruta exija»).

---

## 9. Trampas que vas a encontrar

1. **La previa de la pasarela**: `PosGatewayPayments` llama `SaleService::create` con `gateway_preview` y
   hace `DB::rollBack()`. Ahí no se crea documento ni se toca el contador; el envío va siempre con
   `afterCommit()`, o le mandarías a la DIAN una venta que nunca existió.
2. **La venta en negativo**: `unit_price` es el de lista, `discount` es 0 y `line_total` ya viene neto. La
   nota sale de `line_total`, nunca de `quantity × unit_price`.
3. **La devolución a crédito cambia la venta original**: `refund()` le resta a `sales.total` y a
   `due_total` lo que perdona de cartera. Nunca compares ni rehagas montos del documento desde la venta
   después del hecho: el documento es la foto del momento, y la anulación copia el documento original.
4. **Los componentes de $0**: no viajan (son consumo). Los de `itemized` sí, porque se cobran.
5. **El cliente genérico**: siempre `FINAL_CONSUMER`, aunque su ficha tenga otro nombre o un correo. Nunca
   se le escribe.
6. **La plata de un medio**: los pagos del documento salen de `netAmount()`; con `amount` a secas, el
   efectivo trae el cambio adentro y los pagos suman más que el total.
7. **Los medios del sistema** (`store_credit`, `exchange`) también necesitan su medio DIAN.
8. **EAN siempre texto**: el código de la línea nunca pasa por `(int)` ni por `parseInt`.
9. **`CompanyScope` en la cola**: el trabajo corre sin sesión; todo va dentro de `TenantContext::within()`.
10. **El guard**: lo que lea el usuario pide el guard `web` de forma explícita.
11. **`$fillable`**: cada columna nueva de `customers`, `products`, `payment_methods`, `stores`,
    `registers` y `orders`, o `create()` la ignora en silencio.
12. **`document_counters.key` mide 30**: la llave es `fiscal:{id}`.
13. **«Una cuenta en uso por ambiente»** no cabe en un índice de MariaDB: lo hace cumplir `useAccount()`
    en una transacción.
14. **`Http::fake` acumula**: el primer fingido que calza gana. Crea `fakeFiscalApi()` en
    `tests/Concerns/CreatesFiscalSetup.php`, como `fakeWompi()`. Y dos peticiones del mismo test reusan el
    controlador con sus servicios ya cargados.
15. **El tiempo real**: el despachador nunca toca `Sale`, y la caja no escucha `einvoicing`.
16. **El GET de la caja**: `pos/ventas/{sale}/documento-electronico` no escribe nada; recargar es un GET.
17. **La cola en desarrollo**: `composer dev` hoy solo escucha la cola por defecto; suma `fiscal`, o la caja
    se quedará en «Enviando…».
18. **Windows**: con `PHP_CLI_SERVER_WORKERS=1`, no hagas el envío dentro de la petición de la venta; la
    caja consulta y el trabajo envía.
19. **`DEFAULTS`**: una clave de ajustes que no esté en `SettingsService::DEFAULTS` o en
    `PlatformSettingsService::DEFAULTS` no se guarda.
20. **`ProductFamilyService`**: `vat_treatment` es común; si no lo copia, una talla sale exenta y otra
    excluida.
21. **Las semillas con historia**: `FashionCompanySeeder` mueve el reloj y vende por `SaleService`. La
    facturación de la demostración se siembra después y queda en `setup`, que no emite.
22. **`RouteSmokeTest`**: suma `document` → `FiscalDocument::class` (con uno sembrado) a `$models`, y
    exime `{format}` por nombre en `panelRoutes()` en vez de aflojar la aserción.
23. **`/tienda`**: las rutas fijas nuevas van en `Company::RESERVED_SLUGS`.
24. **Lo que se ve**: catálogos y listas llegan por props; nada de arrays literales en el `.tsx`. Tildes en
    todo texto visible, y las claves que viajan (`NITE`, `exempt`) sin tilde.

---

## 10. Pruebas mínimas

Crea `tests/Concerns/CreatesFiscalSetup.php` con `fiscalProfile($empresa, $status)`,
`fiscalAccount($empresa, $provider, $environment, $fields)`, `fiscalRange(...)` y `fakeFiscalApi(...)`.
En las pruebas, la fábrica (`FiscalProfile::factory()->live()`) deja la empresa activa con el conector de
prueba; desde la pantalla eso no se puede, porque `FiscalActivation` lo impide.

1. **Apagado**, sin fila y con la fila en `off` y en `setup`: venta en caja, pedido entregado,
   devolución, cambio y anulación no crean nada en `fiscal_documents`; `viewData()` trae `fiscal` nulo; y
   la suite que ya existe pasa sin tocarla.
2. **Qué documento sale** (con `live` y el conector de prueba), un caso por fila de la tabla 5.2.
3. **Totales**: el documento cuadra exacto con la venta (subtotal, IVA y total) con artículos al peso
   (0,735 kg), descuento manual, cupón repartido, 3x2, servicio `bundled` y servicio `itemized`, domicilio
   y redondeo hacia arriba y hacia abajo. El IVA por tarifa suma lo de las líneas.
4. **Devoluciones**: la nota referencia al original; las líneas salen de `line_total`; una devolución
   parcial; la devolución de una venta a crédito no cambia el documento original; el cambio deja la nota y
   el documento nuevo con el pago `exchange`.
5. **Anulación**: la nota copia el documento original; una venta sin documento no deja nota.
6. **Importaciones**: `SalesHistoryImport` y `SaleReturnHistoryImport` no emiten.
7. **Previa de la pasarela**: no deja documento y `document_counters` no cambia.
8. **Numeración**: alcance caja → sede → empresa; consecutivo con dos cajas a la vez; rango agotado deja
   el documento `pending` con su error y la venta completa; `own_numbering` toma el número del proveedor;
   reintentar nunca renumera; corregir conserva el número y sube `revision`.
9. **Despachador**: error reintentable con su espera, `failed` al agotar, `processing` → `fetch()` →
   `accepted`, `sending` vencido recuperado, una nota que espera a su original, y el trabajo solo se
   despacha después del commit.
10. **Webhook**: 404 por token, 401 por firma, 503 si la relectura falla, idempotente y sin CSRF.
11. **Activación**: la lista bloquea lo que debe bloquear; `fake` no puede ser la cuenta de producción;
    una cuenta en uso por ambiente; apagar deja que lo numerado se siga enviando.
12. **Permisos y plan**: cada ruta exige su permiso; un plan sin `einvoicing.*` da 403 de plan, esconde el
    módulo y no emite; una empresa sin plan sí lo tiene.
13. **Clientes**: DV de `800197268` (4) y de `890903938` (8); municipio inexistente rechazado; importar y
    exportar las columnas nuevas.
14. **Artículos**: normalización de `vat_treatment`, el campo común de la familia y el mensaje al agrupar.
15. **Medios de pago**: `dian_means_code` válido, y la lista de requisitos nombra los que faltan.
16. **Conector genérico**: firma, llave de idempotencia, lectura de la respuesta, 4xx contra 5xx, y
    `fetch()` con 404 que reenvía con el mismo número.
17. **Tiquete**: con documento aceptado lleva CUFE, QR y texto de la resolución; en proceso dice «en
    proceso» y no lleva QR; en pruebas dice «sin validez fiscal»; apagado sale idéntico.
18. **Tienda**: la casilla de factura solo con `live`; `invoice_data` se guarda; el PDF solo lo descarga
    el dueño del pedido.
19. **`RouteSmokeTest`**: las rutas GET nuevas abren.
20. **Tiempo real**: `FiscalDocument` avisa por `einvoicing` y la ruta de la caja no lo escucha.

---

## 11. Fases y criterio de terminado

1. **Cimientos.** `DianCatalog`, `dane_municipalities` y su comando, `fiscal_profiles`, permisos (con su
   migración), nodo del plan, ajustes de plataforma y su página, prop compartida, menú, resumen con
   «Empezar» y la pestaña «Empresa». *Terminada cuando* el módulo aparece para quien tiene permiso,
   «Empezar» deja la empresa en `setup`, los datos del emisor validan DV y municipio, y sin fila nada
   cambia.
2. **Datos maestros.** Columnas nuevas y sus migraciones de datos en clientes, artículos, familias,
   servicios, medios de pago, sedes y cajas; formularios, `FormRequest` e importaciones;
   `ProductFamilyService`. *Terminada cuando* exportar e importar da lo mismo, `vat_treatment` queda
   normalizado y la suite sigue en verde.
3. **Proveedor, numeración, equivalencias y reglas.** `fiscal_provider_accounts`, el registro,
   `AbstractFiscalProvider`, `FakeFiscalProvider`, la pestaña «Proveedor» (conectar, probar, webhook),
   `fiscal_numbering_ranges` con `nextInRange()` y su pestaña, `fiscal_mappings` con la suya, y
   «Reglas». *Terminada cuando* una empresa en `setup` tiene una cuenta de prueba probada y en uso, y
   `nextInRange()` aguanta concurrencia y agotamiento.
4. **Documento fiscal y envío.** `fiscal_documents`, sus líneas y la bitácora; `FiscalTotals`, el
   constructor, la política, la numeración, `FiscalDocumentService` con sus ganchos en `SaleService` y las
   opciones de las importaciones; el trabajo con el envío básico; la pestaña «Pruebas». *Terminada cuando*,
   con `live` y el conector de prueba, cada caso de 5.2 produce su documento o ninguno y los totales
   cuadran.
5. **Operación.** Estados completos, reintentos, `processing` y `fetch()`, el barrido, el webhook, la
   bandeja y el detalle, archivos, correo, alertas y el paso a `live` con su lista de requisitos.
   *Terminada cuando* las pruebas 8 a 12 pasan.
6. **Caja, tiquete, ventas y tienda.** El interruptor de la caja y sus endpoints, la consulta de estado,
   el bloque fiscal del tiquete y de la devolución impresa, la columna de ventas, el checkout y «Mis
   pedidos». *Terminada cuando* la caja factura a nombre de un cliente, el tiquete imprime CUFE, QR y
   resolución, y con el módulo apagado la caja y el tiquete son idénticos a hoy.
7. **Conector genérico y primer conector real.** `GenericApiProvider` con sus pruebas. Después, el
   conector del primer proveedor que use una empresa (Siigo, Facture, BTW u otro), **solo con su
   documentación**: `config/<proveedor>.php` con la fecha de verificación, la clase que traduce el
   `CanonicalDocument`, las equivalencias que pida y pruebas de contrato con `fakeFiscalApi()`. *Terminada
   cuando* la plataforma puede encenderlo y una empresa pasa la lista de requisitos con él.
8. **(Opcional) Documento soporte.** Columnas de `suppliers`; al recibir una compra de un proveedor no
   obligado a facturar (`invoice_obligated = false`), el documento soporte; la devolución a ese proveedor
   (`SupplierReturnService`), su nota de ajuste. Con el contador decides si va uno por remesa o por orden.

---

## 12. Al final

```bash
npx tsc --noEmit
npm run build
php artisan test
node scripts/tildes.mjs
node scripts/codemod-units.mjs --check
php artisan migrate:fresh --seed
```

- `FiscalDemoSeeder`, llamado después de `FashionCompanySeeder`: deja a la empresa de demostración en
  `setup` con el conector de prueba, una cuenta probada y en uso, rangos de prueba y los municipios que
  usa. Las ventas sembradas no emiten.
- `CLAUDE.md`: una sección «Facturación electrónica» en «Trampas conocidas» con lo que no se ve leyendo
  el código:
  - **Es opcional**: sin fila en `fiscal_profiles` o fuera de `live`, nada emite.
    `FiscalActivation::emits()` es la única pregunta.
  - **Un solo punto de entrada**: `FiscalDocumentService`, desde `SaleService` (`create`, `refund`,
    `cancel`), dentro de su transacción; el envío va con `afterCommit()` por la cola `fiscal`. Si agregas
    otro camino que cree, devuelva o anule ventas, llámalo también.
  - **El documento es una foto**: no se recalcula desde la venta ni desde el maestro. Corregir solo rehace
    emisor, adquirente y códigos, con el mismo número y `revision + 1`.
  - **El número fiscal no es `sales.number`**, y nunca cambia al reintentar.
  - **Conectores**: en `app/Fiscal/Providers`; reciben `CanonicalDocument`; el contrato verificado va en
    `config/<proveedor>.php`.
  - **La cola nunca toca `Sale`**, y la caja no escucha `einvoicing`.
  - **Venta en negativo**: la nota sale de `line_total`, no de `quantity × unit_price`.
- `README.md`: el módulo, sus rutas y permisos, la cola `fiscal` y su worker, los comandos
  (`fiscal:dispatch`, `fiscal:alerts`, `fiscal:import-municipalities`) y cómo se agrega un conector.

---

## Anexo A. Lo que decide el contador o el proveedor (no lo programes distinto sin preguntar)

1. Cuándo sale documento POS y cuándo factura en la caja: a pedido del cliente, el tope en UVT si aplica,
   y si la venta a crédito va siempre como factura.
2. El medio DIAN del saldo a favor, del cambio por devolución, del crédito y de cada pasarela.
3. Cupones y promociones (3x2): hoy viajan como descuento de la línea, porque así quedan en la venta.
4. Las líneas de $0: los componentes de un servicio cerrado no viajan; un regalo al 100 % necesitaría el
   tratamiento de muestra gratis.
5. El IVA y el código del domicilio.
6. El pedido pagado en línea antes de entregarse (anticipo).
7. Contingencia: qué recibe el cliente si la DIAN o el proveedor no responden, y en qué plazo se transmite.
8. Las devoluciones de ventas hechas antes de activar el módulo, o importadas: nota por fuera o nota sin
   referencia.
9. El documento soporte: uno por remesa o uno por orden.
10. Qué artículos al 0 % son exentos y cuáles excluidos.

---

## Anexo B. Contrato del conector genérico (`generic`, esquema 1)

**Cuenta** (`fields()`): `base_url` (https), `secret` (secreto), `own_numbering` (sí/no), `sends_email`
(sí/no), `provides_files` (sí/no), `software_name` y `software_nit` (para el tiquete).

**Enviar**: `POST {base_url}/documents`, con estos encabezados:

- `Content-Type: application/json`
- `Idempotency-Key: {uuid}-{revision}`
- `X-Timestamp: {segundos unix}`
- `X-Signature: sha256={hex(hmac_sha256("{timestamp}.{cuerpo}", secret))}`

El cuerpo es el `CanonicalDocument`. Un documento POS de una línea con IVA del 19 % se ve así:

```json
{
  "schema": 1,
  "uuid": "6f0c1e2a-5b7d-4c1f-9a3e-2d8b7c6a5f40",
  "revision": 1,
  "environment": "production",
  "document_type": "pos",
  "prefix": "C1P",
  "number": 1482,
  "full_number": "C1P1482",
  "issued_at": "2026-12-10T16:47:12-05:00",
  "currency": "COP",
  "payment_form": "cash",
  "due_date": null,
  "issuer": {
    "legal_name": "Comercializadora de Ejemplo S.A.S.",
    "trade_name": "Mercado de Ejemplo",
    "tax_number": "900000000",
    "check_digit": "5",
    "person_type": "legal",
    "vat_responsible": true,
    "responsibilities": ["O-13"],
    "economic_activity": "4711",
    "address": "Calle 1 # 2-3",
    "municipality": { "code": "11001", "name": "Bogotá, D.C.", "department_code": "11" },
    "email": "facturacion@ejemplo.com",
    "store": { "code": "S01", "name": "Sede Centro", "address": "Calle 1 # 2-3" },
    "software": { "name": "Proveedor de ejemplo", "nit": "900000001" }
  },
  "buyer": {
    "final_consumer": true,
    "id_type": "CC",
    "id_type_dian": "13",
    "id_number": "222222222222",
    "name": "Consumidor final"
  },
  "pos": {
    "register_code": "C1",
    "terminal_code": "C1",
    "terminal_location": "Sede Centro, Calle 1 # 2-3",
    "cashier": "Ana Pérez",
    "sale_number": "C1-000482"
  },
  "lines": [
    {
      "line": 1,
      "code": "SKU-001",
      "code_scheme": "internal",
      "description": "Artículo de ejemplo",
      "unit": "94",
      "quantity": 2,
      "unit_price": 11900,
      "unit_price_base": 10000.0,
      "gross_total": 23800,
      "discount": 0,
      "discount_base": 0,
      "line_total": 23800,
      "base": 20000,
      "tax_total": 3800,
      "vat_treatment": "taxed",
      "taxes": [{ "code": "01", "rate": 19, "base": 20000, "amount": 3800 }]
    }
  ],
  "taxes": [{ "code": "01", "rate": 19, "base": 20000, "amount": 3800 }],
  "totals": { "subtotal": 20000, "discount_total": 0, "tax_total": 3800, "rounding_total": 0, "total": 23800 },
  "payments": [{ "means": "10", "name": "Efectivo", "kind": "cash", "amount": 23800 }],
  "reference": null
}
```

**Respuesta** (200, 201 o 202):

```json
{
  "status": "accepted",
  "prefix": "C1P",
  "number": 1482,
  "cufe": "…",
  "qr": "…",
  "id": "…",
  "validated_at": "2026-12-10T16:47:15-05:00",
  "messages": []
}
```

- `status` es `accepted`, `rejected` o `processing`. `prefix` y `number` solo cuentan con `own_numbering`.
- Un 4xx (menos 408 y 429) es `rejected`, con `messages`. Un 408, un 429, un 5xx o la falta de respuesta
  son un error reintentable.

**Consultar**: `GET {base_url}/documents/{uuid}`, con la misma firma, responde la misma forma. Un 404
significa que no lo tiene, y se reenvía con el mismo número.

**Archivos** (con `provides_files`): `GET {base_url}/documents/{uuid}/pdf` y `.../xml`.

**Avisos**: el servicio intermedio puede llamar a la URL del webhook de la cuenta con
`{"uuid": "…", "status": "…"}` y la misma firma. El sistema verifica la firma y después consulta con
`fetch()`: el aviso solo es una pista.
