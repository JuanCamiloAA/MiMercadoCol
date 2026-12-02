# Tildes y «Deshacer» en la caja — especificación para implementar

> **Proyecto:** VentaIO (MiMercadoCol) · Laravel 12 + Inertia 2 + React 19 + TypeScript estricto
> **Fecha:** 2026-11-24
> **Origen:** revisión de diseño del 24 de noviembre (28/40). De los cinco problemas prioritarios se eligieron solo los dos P1.
> **Alcance:** (1) poder deshacer «Vaciar» y «Cancelar cambio» en la caja; (2) tildes y eñes en la interfaz, los recibos y los datos de demostración. **No** cambia colores, tamaños ni maquetación.
> **Ojo:** `resources/js/pages/Pos/Sale.tsx` se está editando (fotos en las teclas). Los números de línea son orientativos: cada cambio se ubica por el código que se cita, no por la línea. El barrido de tildes se corre al final, sobre el código del momento.

---

## Índice

1. [Qué se hace y en qué orden](#1-qué-se-hace-y-en-qué-orden)
2. [Decisiones asumidas](#2-decisiones-asumidas)
3. [Fase A — Deshacer «Vaciar» y «Cancelar cambio»](#3-fase-a--deshacer-vaciar-y-cancelar-cambio)
4. [Fase B — El verificador `scripts/tildes.mjs`](#4-fase-b--el-verificador-scriptstildesmjs)
5. [Fase C — Barrido automático](#5-fase-c--barrido-automático)
6. [Fase D — Lo que va a mano](#6-fase-d--lo-que-va-a-mano)
7. [Fase E — Datos de demostración](#7-fase-e--datos-de-demostración)
8. [Fase F — Repaso final y verificación](#8-fase-f--repaso-final-y-verificación)
9. [Criterios de aceptación](#9-criterios-de-aceptación)
10. [Reglas nuevas para `CLAUDE.md`](#10-reglas-nuevas-para-claudemd)
11. [Fuera de alcance](#11-fuera-de-alcance)

---

## 1. Qué se hace y en qué orden

| Fase | Qué | Archivos | Riesgo |
|---|---|---|---|
| A | Deshacer en la caja | `resources/js/pages/Pos/Sale.tsx` | Bajo: solo agrega; cobrar y suspender no cambian |
| B | Verificador de tildes | `scripts/tildes.mjs` (nuevo), `package.json`, `.github/workflows/lint.yml` | Ninguno: no toca la aplicación |
| C | Tildes automáticas | 54 archivos `.tsx`, unas 433 palabras | Bajo: solo cambian letras dentro de textos |
| D | Tildes a mano | `Employees/Form.tsx`, `Catalog/Import.tsx`, 4 vistas Blade, 5 frases dudosas | Bajo |
| E | Datos de demostración | 7 seeders | Medio: para verlos hay que correr `migrate:fresh`, que borra la base local |
| F | Repaso y verificación | — | — |

Un commit por fase, en este orden. La fase E es separable: si hoy no conviene rehacer la base local, se deja para después sin afectar lo demás.

Commits sugeridos:

1. `Caja: deshacer al vaciar el tiquete y al cancelar un cambio`
2. `Verificador de tildes y paso en CI`
3. `Tildes y eñes en la interfaz (automático)`
4. `Tildes a mano: días, países, recibos y frases dudosas`
5. `Tildes en los datos de demostración`

---

## 2. Decisiones asumidas

| # | Decisión | Asumido | Alternativa |
|---|---|---|---|
| D1 | ¿Confirmar o deshacer? | **Deshacer**: aviso de 8 s con botón y Ctrl+Z. Vaciar es una acción frecuente y un diálogo de confirmación termina aceptándose sin leer. | `ConfirmDialog` antes de vaciar |
| D2 | ¿Qué recupera? | Líneas, cliente, aprobaciones con PIN, cambio en curso y destino del sobrante: lo mismo que borra `clearTicket`. | Solo las líneas |
| D3 | ¿Hasta cuándo se puede deshacer? | Hasta que pasan 8 s **o** se empieza otro tiquete (escanear, tocar una tecla, elegir cliente, abrir otro cambio). Deshacer nunca pisa lo nuevo. | Siempre, reemplazando lo nuevo |
| D4 | ¿Qué corrige el script solo? | Palabras que **siempre** llevan tilde, en textos que se ven. Lo dudoso («esta», «publica», «autorizo») se avisa y se decide a mano. | Todo a mano |
| D5 | ¿Datos de demostración? | Sí, en una fase aparte: salen en cada demostración y captura. | Dejarlos |
| D6 | ¿Mensajes del servidor (PHP)? | Fuera de este barrido (ver §11). | Incluirlos |

---

## 3. Fase A — Deshacer «Vaciar» y «Cancelar cambio»

### 3.1 Por qué

Hoy el botón «Vaciar» del tiquete llama a `clearTicket` sin confirmar ni deshacer. En hora pico, un toque errado sobre un tiquete de 30 artículos obliga a escanear todo de nuevo con el cliente esperando. «Cancelar cambio» tiene el mismo problema con una devolución a medio cobrar.

### 3.2 Cambios en `resources/js/pages/Pos/Sale.tsx`

`clearTicket` **no cambia**: lo siguen usando el cobro (`afterSale`) y suspender (`onHeld`), donde no debe aparecer ningún aviso. Lo nuevo envuelve solo las dos acciones manuales.

`toast` (de `sonner`), `money`, `useEffect` y `useRef` ya están importados. El código de abajo se comprobó con TypeScript estricto contra Sonner 2.0.8 y React 19.

**1. Constante.** Justo antes de `export default function PosSale({`:

```tsx
/** Cuánto dura la oportunidad de deshacer «Vaciar» o «Cancelar cambio». */
const UNDO_MS = 8000;
```

**2. Referencia.** Debajo de `const barcodeRef = useRef<HTMLInputElement>(null);`:

```tsx
    // Lo último que se vació a mano, mientras su aviso de «Deshacer» siga en pantalla.
    const undoRef = useRef<{ kind: 'ticket' | 'exchange'; toastId: string; restore: () => void } | null>(null);
```

**3. Tres funciones.** Justo después del cierre de `clearTicket` (antes del comentario `// --- Codigo de barras`):

```tsx
    /** Ofrece deshacer durante UNDO_MS. Solo hay un deshacer a la vez: el nuevo reemplaza al anterior. */
    const offerUndo = (kind: 'ticket' | 'exchange', title: string, description: string, apply: () => void) => {
        const toastId = `deshacer-${Date.now()}`;
        const restore = () => {
            undoRef.current = null;
            toast.dismiss(toastId);
            apply();
            barcodeRef.current?.focus();
        };
        const forget = () => {
            if (undoRef.current?.toastId === toastId) {
                undoRef.current = null;
            }
        };

        if (undoRef.current) {
            toast.dismiss(undoRef.current.toastId);
        }

        undoRef.current = { kind, toastId, restore };
        toast(title, {
            id: toastId,
            description,
            duration: UNDO_MS,
            action: { label: 'Deshacer', onClick: restore },
            onAutoClose: forget,
            onDismiss: forget,
        });
    };

    /** «Vaciar» a mano: un toque errado no puede costar el tiquete entero. */
    const emptyTicket = () => {
        const before = { cart, customer, approvals, exchange, leftoverMethod };
        const lines = cart.length;

        clearTicket();
        barcodeRef.current?.focus();
        offerUndo('ticket', 'Tiquete vaciado', `${lines} ${lines === 1 ? 'artículo' : 'artículos'} · ${money(totals.total)}`, () => {
            setCart(before.cart);
            setCustomer(before.customer);
            setApprovals(before.approvals);
            setExchange(before.exchange);
            setLeftoverMethod(before.leftoverMethod);
        });
    };

    /** «Cancelar cambio» también se deshace: lo devuelto vuelve a pagar el tiquete. */
    const cancelExchange = () => {
        if (!exchange) {
            return;
        }

        const before = { exchange, leftoverMethod };

        setExchange(null);
        offerUndo('exchange', 'Cambio cancelado', `Venta ${before.exchange.sale_number} · ${money(before.exchange.value)}`, () => {
            setExchange(before.exchange);
            setLeftoverMethod(before.leftoverMethod);
        });
    };
```

**4. Dos efectos.** Justo después del efecto de atajos, el que termina en `}, [cart.length, permissions, posLayout.shortcuts]);`:

```tsx
    // Ctrl+Z deshace «Vaciar» o «Cancelar cambio» mientras su aviso siga visible. Con texto escrito
    // en un campo, Ctrl+Z sigue siendo el de siempre.
    useEffect(() => {
        const onUndoKey = (event: KeyboardEvent) => {
            if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'z' || !undoRef.current) {
                return;
            }

            const field = event.target;
            const typing = (field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement) && field.value !== '';

            if (!typing) {
                event.preventDefault();
                undoRef.current.restore();
            }
        };

        window.addEventListener('keydown', onUndoKey);

        return () => window.removeEventListener('keydown', onUndoKey);
    }, []);

    // Si ya empezó otro tiquete (o abrió otro cambio), deshacer pisaría lo nuevo: el aviso se va.
    useEffect(() => {
        const pending = undoRef.current;

        if (!pending) {
            return;
        }

        const startedAgain = pending.kind === 'ticket' ? cart.length > 0 || customer !== null || exchange !== null : exchange !== null;

        if (startedAgain) {
            toast.dismiss(pending.toastId);
            undoRef.current = null;
        }
    }, [cart.length, customer, exchange]);
```

**5. Los dos botones.**

| Botón | Antes | Después |
|---|---|---|
| «Vaciar» (cabecera del tiquete) | `onClick={clearTicket}` | `onClick={emptyTicket}` |
| «Cancelar cambio» (franja ámbar del cambio) | `onClick={() => setExchange(null)}` | `onClick={cancelExchange}` |

### 3.3 Cómo se comporta

| Situación | Resultado |
|---|---|
| Vaciar un tiquete con 3 líneas | Aviso «Tiquete vaciado · 3 artículos · $ 14.400» con «Deshacer» durante 8 s; el foco queda en el lector |
| «Deshacer» o Ctrl+Z dentro de los 8 s | Vuelven líneas, cliente, aprobaciones, cambio y destino del sobrante; el total se vuelve a cotizar solo (`/pos/cotizar`) |
| Tras vaciar se escanea, se toca una tecla o se elige cliente | El aviso desaparece: ya no se puede deshacer |
| Ctrl+Z con texto en el buscador o en el lector | Deshace el texto, como siempre |
| Cobrar o suspender | Nada nuevo: siguen usando `clearTicket` sin aviso |
| Cancelar un cambio | Aviso «Cambio cancelado · Venta C1-000123 · $ 38.500»; si se abre otro cambio, el aviso se va |

### 3.4 Prueba manual

1. Abre la caja, agrega tres artículos y elige un cliente.
2. Toca «Vaciar»: el tiquete queda vacío y aparece el aviso arriba a la derecha.
3. Toca «Deshacer»: vuelven las tres líneas y el cliente; el total coincide con el de antes.
4. Vacía otra vez y presiona Ctrl+Z: mismo resultado.
5. Vacía y escanea un artículo antes de 8 s: el aviso se va y Ctrl+Z no hace nada.
6. Cobra una venta: no aparece ningún aviso de deshacer.
7. Abre un cambio desde «Devolución», toca «Cancelar cambio» y luego «Deshacer»: la franja ámbar vuelve con el mismo valor.

El proyecto no tiene pruebas de JavaScript y esto no toca el servidor, así que la prueba es manual. `php artisan test` debe seguir en verde.

---

## 4. Fase B — El verificador `scripts/tildes.mjs`

### 4.1 Qué hace

Recorre `resources/js` con el compilador de TypeScript (ya es dependencia del proyecto) y revisa solo los **textos**: JSX, etiquetas, avisos, títulos, `aria-label`. Nunca toca nombres de variables, claves de objeto, rutas, clases de Tailwind, valores de `<option>` ni cadenas sin espacios con signos de código (`tienda-en-linea`, `storefront.editor.look`). También revisa las vistas Blade de `resources/views` (recibos y PDF), pero esas no las corrige solo.

| Tipo | Qué es | Qué hace el script |
|---|---|---|
| `corregir` | Palabra que siempre lleva tilde («contrasena», «codigo», «linea») en un texto que se ve | `--fix` la corrige |
| `a mano` | Lo mismo, pero en Blade o en una cadena que podría ser código (una sola palabra) | Avisa; falla hasta que se corrija |
| `dudosa` | Correcta en algunos usos: «se publica» / «pública», «yo autorizo» / «autorizó» | Solo avisa; **no** hace fallar el script |

«esta» se decide por la palabra vecina: «Este cliente esta al día» o «El pedido esta vacío» son verbo y se corrigen; «esta sede» o «esta no la reemplaza» son demostrativos y se dejan.

Para silenciar un falso positivo: agrega la cadena exacta a `ALLOW` o pon `// tildes-ok` en esa línea (en JSX, `{/* tildes-ok */}`).

### 4.2 El archivo

Crea `scripts/tildes.mjs` con este contenido. Se corre desde la raíz del proyecto con Node 18 o superior, igual que `scripts/codemod-units.mjs`:

```js
// Busca palabras sin tilde (o sin eñe) en los textos que ve la gente y corrige las seguras.
//
//   node scripts/tildes.mjs           informa; sale con 1 si queda algo por corregir
//   node scripts/tildes.mjs --list    lo mismo, con cada hallazgo (archivo:línea)
//   node scripts/tildes.mjs --fix     corrige lo seguro en resources/js y lista lo que queda
//
// Los .ts y .tsx se leen con el compilador de TypeScript: solo se miran textos (JSX y cadenas),
// nunca nombres, claves de objeto, rutas, clases ni valores que viajan al servidor. Las vistas
// Blade (recibos, PDF) se revisan pero no se corrigen solas: son pocas y van a mano.
//
// Una cadena que es código y contiene una palabra del diccionario va en ALLOW, o se marca en su
// línea con el comentario `tildes-ok`. «esta», «publica», «autorizo»… son correctas en algunos
// usos: esas se avisan como dudosas, no hacen fallar el script y no se corrigen solas.
import { readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, sep } from 'node:path';
import ts from 'typescript';

const fix = process.argv.includes('--fix');
const list = fix || process.argv.includes('--list');

// --- Diccionario -----------------------------------------------------------------------------

/** En la interfaz siempre llevan tilde o eñe. */
const SAFE = {
    accion: 'acción', actualizacion: 'actualización', ademas: 'además', agoto: 'agotó', ahi: 'ahí', algun: 'algún',
    alla: 'allá', alli: 'allí', almacen: 'almacén', ano: 'año', anos: 'años', anoto: 'anotó', anulacion: 'anulación',
    aparecera: 'aparecerá', aplicacion: 'aplicación', aqui: 'aquí', articulo: 'artículo', articulos: 'artículos',
    asi: 'así', asignacion: 'asignación', atras: 'atrás', automatica: 'automática',
    automaticamente: 'automáticamente', automatico: 'automático', autorizacion: 'autorización', averia: 'avería',
    averias: 'averías', basica: 'básica', basico: 'básico', bogota: 'bogotá', boton: 'botón', buscala: 'búscala',
    buscalo: 'búscalo', busqueda: 'búsqueda', busquedas: 'búsquedas', calculo: 'cálculo', cancelacion: 'cancelación',
    catalogo: 'catálogo', catalogos: 'catálogos', categoria: 'categoría', categorias: 'categorías', cedula: 'cédula',
    ciudadania: 'ciudadanía', clasificacion: 'clasificación', codigo: 'código', codigos: 'códigos',
    comision: 'comisión', compania: 'compañía', condicion: 'condición', conexion: 'conexión',
    configuracion: 'configuración', confirmacion: 'confirmación', contrasena: 'contraseña', contrasenas: 'contraseñas',
    costarian: 'costarían', cotizacion: 'cotización', creacion: 'creación', credito: 'crédito', creditos: 'créditos',
    cuadricula: 'cuadrícula', cucuta: 'cúcuta', datafono: 'datáfono', datafonos: 'datáfonos', deberia: 'debería',
    debera: 'deberá', decision: 'decisión', dejala: 'déjala', dejalo: 'déjalo', demas: 'demás', deposito: 'depósito',
    descripcion: 'descripción', despues: 'después', detras: 'detrás', devolucion: 'devolución', dia: 'día', dias: 'días',
    dificil: 'difícil', digito: 'dígito', digitos: 'dígitos', direccion: 'dirección', diseno: 'diseño',
    disenos: 'diseños', dueno: 'dueño', duenos: 'dueños', economico: 'económico', edicion: 'edición',
    electronica: 'electrónica', electronico: 'electrónico', eliminacion: 'eliminación', eligela: 'elígela',
    eligelo: 'elígelo', envio: 'envío', espana: 'españa', envios: 'envíos', espanol: 'español', estan: 'están', estara: 'estará',
    estaria: 'estaría', exito: 'éxito', exportacion: 'exportación', extranjeria: 'extranjería', facil: 'fácil',
    facturacion: 'facturación', fisica: 'física', fisico: 'físico', fotografia: 'fotografía', garantia: 'garantía',
    grafica: 'gráfica', graficas: 'gráficas', guia: 'guía', guias: 'guías', habia: 'había', habra: 'habrá',
    ibague: 'ibagué', identificacion: 'identificación', imagenes: 'imágenes', importacion: 'importación',
    informacion: 'información', interes: 'interés', invalido: 'inválido', itagui: 'itagüí', jamas: 'jamás',
    linea: 'línea', lineas: 'líneas', llego: 'llegó', logica: 'lógica', manana: 'mañana', mas: 'más', maxima: 'máxima',
    maximo: 'máximo', mayusculas: 'mayúsculas', medellin: 'medellín', membresia: 'membresía', membresias: 'membresías',
    menu: 'menú', mercancia: 'mercancía', mexico: 'méxico', miercoles: 'miércoles', metodo: 'método', metodos: 'métodos', minima: 'mínima', minimas: 'mínimas',
    minimo: 'mínimo', minimos: 'mínimos', minusculas: 'minúsculas', monteria: 'montería', ningun: 'ningún',
    notificacion: 'notificación', numero: 'número', numeros: 'números', opcion: 'opción', operacion: 'operación',
    ordenes: 'órdenes', organizacion: 'organización', pagina: 'página', paginas: 'páginas', pais: 'país',
    paises: 'países', panama: 'panamá', peru: 'perú', pequena: 'pequeña', pequenas: 'pequeñas', pequeno: 'pequeño', pequenos: 'pequeños',
    pestana: 'pestaña', pestanas: 'pestañas', pidele: 'pídele', pidio: 'pidió', podra: 'podrá', podria: 'podría',
    popayan: 'popayán', posicion: 'posición', presentacion: 'presentación', promocion: 'promoción',
    proxima: 'próxima', proximas: 'próximas', proximo: 'próximo', proximos: 'próximos', quedaria: 'quedaría',
    quedo: 'quedó', quibdo: 'quibdó', quitarsela: 'quitársela', quizas: 'quizás', rapida: 'rápida', rapido: 'rápido',
    razon: 'razón', sabado: 'sábado', sabados: 'sábados', recepcion: 'recepción', region: 'región', renglon: 'renglón', rompio: 'rompió', sangria: 'sangría',
    sangrias: 'sangrías', seccion: 'sección', segun: 'según', seleccion: 'selección', senal: 'señal', sera: 'será',
    sesion: 'sesión', sincronizacion: 'sincronización', subarticulo: 'subartículo', subarticulos: 'subartículos',
    subcategoria: 'subcategoría', subcategorias: 'subcategorías', tambien: 'también', tamano: 'tamaño',
    tamanos: 'tamaños', tecnica: 'técnica', tecnico: 'técnico', telefono: 'teléfono', telefonos: 'teléfonos',
    tendra: 'tendrá', tendria: 'tendría', termino: 'término', tipografia: 'tipografía', titulo: 'título',
    titulos: 'títulos', todavia: 'todavía', transaccion: 'transacción', traves: 'través', ubicacion: 'ubicación',
    ultima: 'última', ultimas: 'últimas', ultimo: 'último', ultimos: 'últimos', unica: 'única', unico: 'único',
    vacia: 'vacía', vacio: 'vacío', valido: 'válido', verificacion: 'verificación', version: 'versión',
    vinculacion: 'vinculación',
};

/** Correctas en algunos usos («se publica», «yo autorizo»): se avisan con la sugerencia, no se corrigen. */
const AMBIGUOUS = {
    aplicara: 'aplicará', autorizo: 'autorizó', cobrara: 'cobrará', compro: 'compró', dejara: 'dejará', dejo: 'dejó',
    limite: 'límite', olvide: 'olvidé', perdida: 'pérdida', publica: 'pública', publico: 'público',
    quedara: 'quedará', seria: 'sería',
};

/** Frases sin ambigüedad aunque alguna de sus palabras sueltas la tenga. */
const PHRASES = [
    [/(?<!\p{L})olvide mi(?!\p{L})/giu, 'olvidé mi'],
    [/(?<!\p{L})al publico(?!\p{L})/giu, 'al público'],
    [/(?<!\p{L})o perdida(?!\p{L})/giu, 'o pérdida'],
    [/(?<!\p{L})se aplicara a(?!\p{L})/giu, 'se aplicará a'],
    [/(?<!\p{L})se cobro(?!\p{L})/giu, 'se cobró'],
    [/(?<!\p{L})aun no(?!\p{L})/giu, 'aún no'],
];

/** Cadenas enteras que son código aunque parezcan texto. */
const ALLOW = new Set([
    'miercoles', 'sabado', // Employees/Form: claves de work_schedule (la etiqueta sale de DAY_LABELS)
]);

// --- ¿Es un texto que ve alguien? ---------------------------------------------------------------

const CODE_ATTRS = new Set([
    'className', 'class', 'key', 'id', 'htmlFor', 'type', 'name', 'href', 'src', 'srcSet', 'method', 'as', 'role',
    'autoComplete', 'inputMode', 'enterKeyHint', 'target', 'rel', 'form', 'value', 'defaultValue', 'mode', 'variant',
    'size', 'tone', 'dataKey', 'fill', 'stroke', 'layout', 'orientation', 'weight', 'position', 'side', 'align', 'd',
    'viewBox', 'xmlns', 'loading', 'decoding', 'fetchPriority', 'crossOrigin', 'referrerPolicy', 'sandbox', 'allow',
    'accept', 'pattern', 'dir', 'lang', 'step', 'min', 'max', 'routeName', 'icon', 'permission', 'scheme',
]);
const UI_ARIA = new Set(['aria-label', 'aria-description', 'aria-roledescription', 'aria-valuetext', 'aria-placeholder']);
const CODE_PROPS = new Set([
    'key', 'slug', 'value', 'id', 'type', 'kind', 'status', 'mode', 'variant', 'tone', 'icon', 'href', 'url', 'path',
    'route', 'routeName', 'method', 'permission', 'feature', 'match', 'field', 'column', 'scheme', 'layout', 'size',
    'position', 'align', 'target', 'rel', 'as', 'color', 'pestana', 'tab', 'page', 'group', 'sort', 'direction',
    'event', 'channel', 'className', 'dataKey', 'storageKey',
]);
const UI_PROPS = new Set([
    'label', 'title', 'description', 'hint', 'placeholder', 'message', 'text', 'caption', 'help', 'empty',
    'emptyTitle', 'emptyDescription', 'confirmLabel', 'cancelLabel', 'subtitle', 'tooltip', 'error', 'success',
    'summary', 'heading', 'note', 'prompt', 'question', 'answer', 'cta', 'ctaLabel', 'badge', 'alt', 'legend', 'body',
    'short', 'long', 'singular', 'plural', 'action', 'eyebrow', 'detail', 'reason', 'warning', 'info',
]);
const CODE_CALLS = new Set([
    'route', 'cn', 'clsx', 'twMerge', 'cva', 'get', 'post', 'put', 'patch', 'delete', 'visit', 'reload', 'getItem',
    'setItem', 'removeItem', 'open', 'fetch', 'querySelector', 'querySelectorAll', 'addEventListener',
    'removeEventListener', 'matchMedia', 'getAttribute', 'setAttribute', 'removeAttribute', 'has', 'current',
    'startsWith', 'endsWith', 'includes', 'split', 'join', 'replace', 'replaceAll', 'test', 'match', 'set', 'append',
    'useTableView', 'createElement', 'getElementById', 'URL', 'URLSearchParams', 'parseISO', 'require', 'useRemember',
    'useForm', 'setData', 'listen', 'private', 'channel', 'leave', 'on', 'off', 'emit', 'indexOf', 'lastIndexOf',
    'localeCompare', 'reset', 'clearErrors', 'setError', 'transform', 'log', 'warn', 'debug', 'update', 'setFilter',
]);
const COMPARISONS = new Set([
    ts.SyntaxKind.EqualsEqualsEqualsToken,
    ts.SyntaxKind.ExclamationEqualsEqualsToken,
    ts.SyntaxKind.EqualsEqualsToken,
    ts.SyntaxKind.ExclamationEqualsToken,
    ts.SyntaxKind.InKeyword,
]);

const calleeName = (expr) => (ts.isIdentifier(expr) ? expr.text : ts.isPropertyAccessExpression(expr) ? expr.name.text : '');
const isToast = (call) =>
    calleeName(call.expression) === 'toast' ||
    (ts.isPropertyAccessExpression(call.expression) && calleeName(call.expression.expression) === 'toast');

/** `ui`: se ve en pantalla y se corrige solo. `review`: puede ser texto o código. `skip`: es código. */
function classify(node) {
    if (ts.isJsxText(node)) {
        return 'ui';
    }

    // Sin espacios y con signos de código: «tienda-en-linea», «storefront.editor.look», «/tienda».
    if (!/\s/.test(node.text) && /[-_./:#?=&@[\]]/.test(node.text)) {
        return 'skip';
    }

    let child = node;
    let parent = node.parent;

    while (parent) {
        if (ts.isImportDeclaration(parent) || ts.isExportDeclaration(parent) || ts.isExternalModuleReference(parent)) return 'skip';
        if (ts.isLiteralTypeNode(parent) || ts.isTypeNode(parent)) return 'skip';
        if (ts.isElementAccessExpression(parent) && parent.argumentExpression === child) return 'skip';
        if (ts.isCaseClause(parent) && parent.expression === child) return 'skip';
        if (ts.isBinaryExpression(parent) && COMPARISONS.has(parent.operatorToken.kind)) return 'skip';

        if (ts.isPropertyAssignment(parent) || ts.isPropertySignature(parent) || ts.isPropertyDeclaration(parent)) {
            if (parent.name === child) return 'skip';
            const name = parent.name.getText().replace(/['"`]/g, '');
            if (CODE_PROPS.has(name)) return 'skip';
            if (UI_PROPS.has(name)) return 'ui';
        }

        if (ts.isCallExpression(parent) || ts.isNewExpression(parent)) {
            if (parent.expression === child) return 'skip';
            if (ts.isCallExpression(parent) && isToast(parent)) return 'ui';
            if (CODE_CALLS.has(calleeName(parent.expression))) return 'skip';
            return 'review';
        }

        if (ts.isJsxAttribute(parent)) {
            const name = parent.name.getText();
            if (UI_ARIA.has(name)) return 'ui';
            if (CODE_ATTRS.has(name) || name.startsWith('data-') || name.startsWith('aria-')) return 'skip';
            return 'ui';
        }

        if (ts.isJsxExpression(parent) && (ts.isJsxElement(parent.parent) || ts.isJsxFragment(parent.parent))) return 'ui';

        if (ts.isVariableDeclaration(parent) || ts.isReturnStatement(parent) || ts.isBlock(parent) || ts.isSourceFile(parent) || ts.isFunctionLike(parent)) {
            return 'review';
        }

        child = parent;
        parent = parent.parent;
    }

    return 'review';
}

// --- «esta» y «aun»: verbo o demostrativo según la palabra vecina -----------------------------

const VERB_NEXT = new Set([
    'en', 'a', 'al', 'bajo', 'de', 'del', 'con', 'sin', 'por', 'para', 'aqui', 'aquí', 'alli', 'allí', 'ahi', 'ahí',
    'arriba', 'abajo', 'bien', 'mal', 'afuera', 'fuera', 'dentro', 'cerca', 'lejos', 'hoy', 'ya', 'todavia', 'todavía',
    'aun', 'aún', 'tan', 'muy', 'mas', 'más', 'menos', 'siendo', 'pendiente', 'disponible', 'vigente', 'visible',
    'activa', 'inactiva', 'abierta', 'cerrada', 'vacia', 'vacía', 'llena', 'completa', 'incompleta', 'apagada',
    'encendida', 'oculta', 'lista', 'libre', 'este', 'esta', 'esto', 'ese', 'esa', 'eso',
]);
const VERB_PREV = new Set(['no', 'ya', 'donde', 'dónde', 'aun', 'aún', 'todavia', 'todavía', 'nadie', 'nada', 'todo', 'ello', 'quien', 'quién', 'eso', 'esto']);
const FEMININE_IN_O = new Set(['foto', 'fotos', 'mano', 'manos', 'moto', 'motos', 'radio']);
const WORDS_IN_O = new Set(['como', 'cuando', 'pero', 'todo', 'todos', 'solo', 'tampoco', 'poco', 'algo', 'mismo', 'otro', 'otros', 'ninguno', 'nosotros']);
const NOUNS_IN_ADA = new Set(['entrada', 'salida', 'llegada', 'jornada', 'temporada', 'llamada', 'partida', 'medida', 'bebida', 'comida', 'vida', 'mirada', 'parada', 'portada']);
const AUN_ACCENT_NEXT = new Set(['no', 'hay', 'falta', 'faltan', 'queda', 'quedan', 'sin', 'es', 'son', 'esta', 'está', 'estan', 'están', 'tiene', 'tienen', 'puedes', 'puede', 'se', 'lo', 'la', 'le']);

/** «Este cliente esta al día» es verbo; «esta sede» es demostrativo y no lleva tilde. */
function estaIsVerb(prev, next) {
    if (next) {
        const word = next.toLowerCase();

        return (
            VERB_NEXT.has(word) ||
            /(ando|iendo|yendo)$/.test(word) ||
            (word.length >= 4 && /os?$/.test(word) && !FEMININE_IN_O.has(word) && !WORDS_IN_O.has(word)) ||
            (/[ai]das?$/.test(word) && !NOUNS_IN_ADA.has(word))
        );
    }

    return Boolean(prev && VERB_PREV.has(prev.toLowerCase()));
}

const keepCase = (original, fixed) => {
    if (original.length > 1 && original === original.toUpperCase()) return fixed.toUpperCase();
    if (original[0] === original[0].toUpperCase()) return fixed[0].toUpperCase() + fixed.slice(1);

    return fixed;
};

/** Revisa un texto y devuelve lo que encontró, con su posición dentro de ese texto. */
function inspectText(raw) {
    const found = [];
    const taken = new Set();

    for (const [pattern, replacement] of PHRASES) {
        for (const match of raw.matchAll(pattern)) {
            const words = [...match[0].matchAll(/\p{L}+/gu)].map((part) => match.index + part.index);

            if (words.some((offset) => taken.has(offset))) continue;

            words.forEach((offset) => taken.add(offset));
            found.push({ offset: match.index, word: match[0], suggestion: keepCase(match[0], replacement), kind: 'error' });
        }
    }

    const tokens = [...raw.matchAll(/\p{L}+/gu)].map((match) => ({ word: match[0], offset: match.index }));

    tokens.forEach((token, index) => {
        if (taken.has(token.offset) || /[áéíóúüñ]/i.test(token.word)) return;

        const lower = token.word.toLowerCase();
        // Solo cuenta como vecina la palabra separada por espacios, no por un punto o una coma.
        const before = tokens[index - 1];
        const after = tokens[index + 1];
        const prev = before && /^\s+$/.test(raw.slice(before.offset + before.word.length, token.offset)) ? before.word : null;
        const next = after && /^\s+$/.test(raw.slice(token.offset + token.word.length, after.offset)) ? after.word : null;
        const add = (suggestion, kind) => found.push({ offset: token.offset, word: token.word, suggestion: keepCase(token.word, suggestion), kind });

        if (SAFE[lower]) {
            add(SAFE[lower], 'error');
        } else if (lower === 'esta') {
            if (estaIsVerb(prev, next)) add('está', 'error');
        } else if (lower === 'aun') {
            add('aún', next && AUN_ACCENT_NEXT.has(next.toLowerCase()) ? 'error' : 'warning');
        } else if (AMBIGUOUS[lower]) {
            add(AMBIGUOUS[lower], 'warning');
        }
    });

    return found;
}

// --- Recorrido -------------------------------------------------------------------------------

function walk(dir, accept, out = []) {
    for (const name of readdirSync(dir)) {
        const path = join(dir, name);

        if (statSync(path).isDirectory()) walk(path, accept, out);
        else if (accept(path)) out.push(path);
    }

    return out;
}

const shown = (file) => file.split(sep).join('/');
const findings = [];
let fixedWords = 0;
const fixedFiles = new Set();

for (const file of walk(join('resources', 'js'), (path) => /\.tsx?$/.test(path) && !path.endsWith('.d.ts'))) {
    const source = readFileSync(file, 'utf8');
    const sf = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, file.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
    const lines = source.split('\n');
    const edits = [];

    const visit = (node) => {
        const isText =
            ts.isJsxText(node) ||
            ts.isStringLiteral(node) ||
            ts.isNoSubstitutionTemplateLiteral(node) ||
            ts.isTemplateHead(node) ||
            ts.isTemplateMiddle(node) ||
            ts.isTemplateTail(node);

        if (isText && !ALLOW.has(node.text.trim())) {
            const start = node.getStart(sf);
            const line = sf.getLineAndCharacterOfPosition(start).line;
            const kindOfText = classify(node);
            // Los códigos del proyecto van en inglés y sin espacios: una frase es texto de interfaz.
            const context = kindOfText === 'review' && /\p{L}\s+\p{L}/u.test(node.text) ? 'ui' : kindOfText;

            if (context !== 'skip' && !lines[line]?.includes('tildes-ok')) {
                const raw = source.slice(start, node.getEnd());

                for (const hit of inspectText(raw)) {
                    if (fix && hit.kind === 'error' && context === 'ui') {
                        edits.push([start + hit.offset, start + hit.offset + hit.word.length, hit.suggestion]);
                        continue;
                    }

                    findings.push({
                        ...hit,
                        file: shown(file),
                        line: sf.getLineAndCharacterOfPosition(start + hit.offset).line + 1,
                        manual: context !== 'ui',
                        text: raw.replace(/\s+/g, ' ').trim().slice(0, 70),
                    });
                }
            }
        }

        ts.forEachChild(node, visit);
    };

    visit(sf);

    if (edits.length > 0) {
        let output = source;

        for (const [from, to, text] of edits.sort((a, b) => b[0] - a[0])) {
            output = output.slice(0, from) + text + output.slice(to);
        }

        writeFileSync(file, output);
        fixedWords += edits.length;
        fixedFiles.add(file);
    }
}

// Blade: se borra lo que no es texto conservando las posiciones, y lo que queda se revisa.
const blank = (match) => match.replace(/[^\n]/g, ' ');

for (const file of walk(join('resources', 'views'), (path) => path.endsWith('.blade.php'))) {
    const source = readFileSync(file, 'utf8');
    const text = source
        .replace(/\{\{--[\s\S]*?--\}\}/g, blank)
        .replace(/@php[\s\S]*?@endphp/g, blank)
        .replace(/<\?php[\s\S]*?\?>/g, blank)
        .replace(/<(script|style)[\s\S]*?<\/\1>/gi, blank)
        .replace(/\{\{[\s\S]*?\}\}|\{!![\s\S]*?!!\}/g, blank)
        .replace(/@\w+(\s*\((?:[^()]|\([^()]*\))*\))?/g, blank)
        .replace(/<[^>]*>/g, blank);
    const lines = source.split('\n');

    for (const hit of inspectText(text)) {
        const line = source.slice(0, hit.offset).split('\n').length;

        if (lines[line - 1]?.includes('tildes-ok')) continue;

        findings.push({ ...hit, file: shown(file), line, manual: true, text: lines[line - 1].trim().slice(0, 70) });
    }
}

// --- Informe ---------------------------------------------------------------------------------

const errors = findings.filter((finding) => finding.kind === 'error');
const warnings = findings.filter((finding) => finding.kind === 'warning');

if (list) {
    for (const finding of [...errors, ...warnings]) {
        const tag = finding.kind === 'warning' ? 'dudosa  ' : finding.manual ? 'a mano  ' : 'corregir';

        console.log(`${tag}  ${finding.file}:${finding.line}  ${finding.word} → ${finding.suggestion}  «${finding.text}»`);
    }

    console.log('');
}

if (fix) {
    console.log(`Corregidas: ${fixedWords} palabras en ${fixedFiles.size} archivos.`);
}

const files = new Set(errors.map((finding) => finding.file)).size;
const manual = errors.filter((finding) => finding.manual).length;

console.log(`Por corregir: ${errors.length} en ${files} archivos (${manual} a mano). Dudosas: ${warnings.length}.`);

if (errors.length > 0) {
    process.exit(1);
}
```

### 4.3 Atajo y CI

En `package.json`, dentro de `"scripts"`:

```json
"tildes": "node scripts/tildes.mjs"
```

En `.github/workflows/lint.yml`, después del paso «Lint Frontend»:

```yaml
      - name: Tildes
        run: node scripts/tildes.mjs
```

Ese flujo ya corre `npm install`, así que `typescript` está disponible.

---

## 5. Fase C — Barrido automático

Desde la raíz del proyecto, con la fase A ya hecha (su texto nuevo ya va con tildes):

```bash
node scripts/tildes.mjs --list    # ver todo antes de tocar nada
node scripts/tildes.mjs --fix     # corrige lo seguro y lista lo que queda
git diff --word-diff              # revisar
```

A la fecha de este documento, `--fix` termina así:

```
Corregidas: 433 palabras en 54 archivos.
Por corregir: 10 en 5 archivos (10 a mano). Dudosas: 13.
```

Las 10 «a mano» son las de la fase D (8 en Blade y 2 países). Si la versión de la caja con fotos ya está integrada, las cifras pueden cambiar un poco.

Lo que corrige, por ejemplo: «Contrasena» → «Contraseña» (30), «articulo(s)» → «artículo(s)» (67), «credito» → «crédito» (24), «categoria» → «categoría» (21), «linea» → «línea» (20), «Ningun» → «Ningún» (19), «Todavia» → «Todavía» (16), «Codigo de barras» → «Código de barras», «Buen dia» → «Buen día», «Mas vendidos» → «Más vendidos», «Olvide mi contrasena» → «Olvidé mi contraseña».

Al revisar el diff, lo único que debe aparecer son letras con tilde o eñe dentro de textos. Se probó sobre una copia de este código: en los 54 archivos, quitando tildes y eñes, el antes y el después son idénticos, y los 248 archivos se siguen leyendo sin errores de sintaxis. Si algo se ve raro (una clave, un valor que viaja al servidor), revierte esa línea, agrégala a `ALLOW` o márcala con `tildes-ok`, y vuelve a correr el script.

---

## 6. Fase D — Lo que va a mano

Las rutas de 6.1 a 6.3 son relativas a `resources/js/`.

### 6.1 Frases dudosas

El script las lista como `dudosa`. Estas cinco **sí** cambian:

| Archivo (línea aprox.) | Hoy | Queda |
|---|---|---|
| `pages/Sales/Show.tsx` (361) | `<Fact label="Autorizo" …/>` | `label="Autorizó"`: quién autorizó la venta |
| `pages/Customers/Index.tsx` (440) | «…si nunca compro ni pidió a domicilio.» | «…si nunca **compró** ni pidió…» («pidió» ya lo corrigió el script) |
| `pages/Inventory/Movements.tsx` (44) | «…con el saldo que dejo» | «…con el saldo que **dejó**» |
| `pages/Promotions/Index.tsx` (502) | «El cajero cobrara el precio promocional.» | «El cajero **cobrará**…» |
| `pages/Promotions/Index.tsx` (538) | «…» dejara de aplicar de inmediato.» | «…» **dejará** de aplicar…» |

Estas ocho están bien y **no** se tocan (no hace falta marcarlas: los avisos no hacen fallar el script):

| Archivo | Texto | Por qué |
|---|---|---|
| `components/storefront/StoreFooter.tsx`, `pages/Settings/tabs/MembershipTab.tsx`, `pages/Storefront/Register.tsx` | «Autorizo el tratamiento…», «y autorizo el…» | Presente: «yo autorizo» |
| `pages/Services/Form.tsx`, `pages/Services/Show.tsx`, `pages/Storefront/Editor/Editor.tsx` (×2), `pages/Storefront/Editor/FunctionsTab.tsx` | «No se publica…», «se publica una copia», «nadie publica…» | Verbo «publicar» |

### 6.2 Días de la semana — `pages/Employees/Form.tsx`

`DAYS` son claves que se guardan en `work_schedule` y no se pueden cambiar, pero hoy se muestran tal cual con `capitalize`: se lee «Miercoles» y «Sabado». Se separa lo que se guarda de lo que se lee.

Debajo de `const DAYS = [...] as const;`:

```tsx
/** Lo que se lee: las claves de `DAYS` se guardan en `work_schedule` y no cambian. */
const DAY_LABELS: Record<(typeof DAYS)[number], string> = {
    lunes: 'Lunes',
    martes: 'Martes',
    miercoles: 'Miércoles',
    jueves: 'Jueves',
    viernes: 'Viernes',
    sabado: 'Sábado',
    domingo: 'Domingo',
};
```

Y en el `Checkbox` del turno:

```diff
- label={<span className="capitalize">{day}</span>}
+ label={DAY_LABELS[day]}
```

### 6.3 Países — `pages/Catalog/Import.tsx`

El valor viaja a la fuente externa tal como está (por eso «Spain» va en inglés); lo que cambia es la etiqueta.

```diff
- const COUNTRIES = ['Colombia', 'Mexico', 'Peru', 'Chile', 'Argentina', 'Ecuador', 'Spain'];
+ // El valor viaja tal cual a la fuente externa (por eso «Spain»); la etiqueta es la que se lee.
+ const COUNTRIES = [
+     { value: 'Colombia', label: 'Colombia' },
+     { value: 'Mexico', label: 'México' },
+     { value: 'Peru', label: 'Perú' },
+     { value: 'Chile', label: 'Chile' },
+     { value: 'Argentina', label: 'Argentina' },
+     { value: 'Ecuador', label: 'Ecuador' },
+     { value: 'Spain', label: 'España' },
+ ];
```

```diff
- options={COUNTRIES.map((country) => ({ value: country, label: country }))}
+ options={COUNTRIES}
```

`criteria.country` sigue guardando «Colombia», «Mexico»…: el servidor no cambia.

### 6.4 Recibos y PDF — `resources/views`

| Archivo | Hoy | Queda |
|---|---|---|
| `pos/receipt-print.blade.php` | `Queda a credito` | `Queda a crédito` |
| `pdf/receipt.blade.php` | `Queda a credito` | `Queda a crédito` |
| `pdf/sales-report.blade.php` | `<h2>Ventas por categoria</h2>` | `<h2>Ventas por categoría</h2>` |
| `pdf/sales-report.blade.php` | `<th>Categoria</th>` | `<th>Categoría</th>` |
| `pdf/sales-report.blade.php` | `<h2>Articulos mas vendidos</h2>` | `<h2>Artículos más vendidos</h2>` |
| `pdf/sales-report.blade.php` | `<th>Articulo</th>` | `<th>Artículo</th>` |
| `pdf/z-report.blade.php` | `<td>Sangrias</td>` | `<td>Sangrías</td>` |

`ReceiptPreview.tsx` repite el orden de `receipt-print.blade.php` (regla de `CLAUDE.md`), pero no tiene la línea «Queda a crédito», así que no hay que tocarlo.

Al terminar la fase D:

```bash
node scripts/tildes.mjs
# Por corregir: 0 en 0 archivos (0 a mano). Dudosas: 8.
```

---

## 7. Fase E — Datos de demostración

Los nombres demo salen en la caja, el Inicio y la tienda («Atun en agua», «Diana Pulgarin», «Lacteos y huevos»), y son los que se ven en cada demostración y captura.

**Antes de empezar:**

- Para ver el cambio hay que correr `php artisan migrate:fresh --seed`, que **borra la base local**. Si tienes datos propios ahí, haz esta fase cuando puedas rehacerla.
- Busca cada texto viejo fuera de los seeders y actualízalo también:

```bash
grep -rnE "Lacteos|Panaderia|Atun en agua|Cafe molido|Azucar blanca|Jabon|Jamon|Arepa de maiz|Harina de maiz|Ponque|Papel higienico|Platano harton|Limon tahiti|Te frio|Zenu|Postobon|Alqueria|Medellin|Julian|Pulgarin|Hernan|Gomez|Sebastian|Munoz|Carlos Andres|Lucia Vega|Milena Lopez|Tobon|Patricia Rios|Andres Felipe|Ines Perez|La America|Miguel Angel|hace mas de 15" tests/ app/ routes/ config/ database/factories database/migrations
```

**Reemplazos** (archivos en `database/seeders/`). Cada texto se cambia en **todas** sus apariciones del archivo: varios nombres de artículo son también llaves de los mapas de categorías e imágenes de `CatalogSeeder`.

| Archivo | Hoy | Queda | Veces |
|---|---|---|---|
| `CatalogSeeder.php` | `'Lacteos y huevos'` | `'Lácteos y huevos'` | 1 |
| `CatalogSeeder.php` | `'Panaderia'` | `'Panadería'` | 1 |
| `CatalogSeeder.php` | `'Lacteos del Oriente'` | `'Lácteos del Oriente'` | 1 |
| `CatalogSeeder.php` | `'Claudia Rios'` | `'Claudia Ríos'` | 1 |
| `CatalogSeeder.php` | `'Limon tahiti'` | `'Limón Tahití'` | 1 |
| `CatalogSeeder.php` | `'Platano harton verde'` | `'Plátano hartón verde'` | 1 |
| `CatalogSeeder.php` | `'Jamon de cerdo tajado 200 g'` | `'Jamón de cerdo tajado 200 g'` | 1 |
| `CatalogSeeder.php` | `'Arepa de maiz blanco x5'` | `'Arepa de maíz blanco x5'` | 1 |
| `CatalogSeeder.php` | `'Ponque casero 350 g'` | `'Ponqué casero 350 g'` | 1 |
| `CatalogSeeder.php` | `'Azucar blanca 1 kg'` | `'Azúcar blanca 1 kg'` | 1 |
| `CatalogSeeder.php` | `'Cafe molido 500 g'` | `'Café molido 500 g'` | 3 |
| `CatalogSeeder.php` | `'Atun en agua 160 g'` | `'Atún en agua 160 g'` | 3 |
| `CatalogSeeder.php` | `'Harina de maiz precocida 1 kg'` | `'Harina de maíz precocida 1 kg'` | 1 |
| `CatalogSeeder.php` | `'Te frio limon 400 ml'` | `'Té frío limón 400 ml'` | 1 |
| `CatalogSeeder.php` | `'Papel higienico x12 rollos'` | `'Papel higiénico x12 rollos'` | 2 |
| `CatalogSeeder.php` | `'Jabon liquido loza 500 ml'` | `'Jabón líquido loza 500 ml'` | 2 |
| `CatalogSeeder.php` | `'Jabon de tocador x3'` | `'Jabón de tocador x3'` | 1 |
| `CatalogSeeder.php` | `'Zenu'` | `'Zenú'` | 2 |
| `CatalogSeeder.php` | `'Postobon'` | `'Postobón'` | 1 |
| `CatalogSeeder.php` | `'Alqueria'` | `'Alquería'` | 1 |
| `CatalogSeeder.php` | `'Medellin, Antioquia'` | `'Medellín, Antioquia'` | 1 |
| `CompanySeeder.php` | `'Carrera 48 # 32-15, Medellin'` | `'Carrera 48 # 32-15, Medellín'` | 1 |
| `UserSeeder.php` | `'Julian'`, `'Andres'`, `'Hernan'`, `'Sebastian'` | `'Julián'`, `'Andrés'`, `'Hernán'`, `'Sebastián'` | 1 c/u |
| `UserSeeder.php` | `'Pulgarin'`, `'Gomez'`, `'Munoz'` | `'Pulgarín'`, `'Gómez'`, `'Muñoz'` | 1 c/u |
| `UserSeeder.php` | `'Medellin, Antioquia'` | `'Medellín, Antioquia'` | 1 |
| `CustomerSeeder.php` | `'Carlos Andres Ruiz'`, `'Andres Felipe Cano'` | `'Carlos Andrés Ruiz'`, `'Andrés Felipe Cano'` | 1 c/u |
| `CustomerSeeder.php` | `'Panaderia El Trigo'` | `'Panadería El Trigo'` | 1 |
| `CustomerSeeder.php` | `'Marta Lucia Vega'`, `'Sandra Milena Lopez'` | `'Marta Lucía Vega'`, `'Sandra Milena López'` | 1 c/u |
| `CustomerSeeder.php` | `'Oscar Mauricio Tobon'`, `'Claudia Patricia Rios'` | `'Óscar Mauricio Tobón'`, `'Claudia Patricia Ríos'` | 1 c/u |
| `CustomerSeeder.php` | `'Gloria Ines Perez'`, `'Miguel Angel Duque'` | `'Gloria Inés Pérez'`, `'Miguel Ángel Duque'` | 1 c/u |
| `CustomerSeeder.php` | barrios `'Belen'`, `'La America'` | `'Belén'`, `'La América'` | 1 c/u |
| `DemoOperationSeeder.php` | `'Facturas vencidas hace mas de 15 dias.'` | `'Facturas vencidas hace más de 15 días.'` | 1 |
| `StorefrontSeeder.php` | `'Lacteos'` en `foreach (['Frutas', 'Despensa', 'Lacteos', 'Aseo'] …)` | `'Lácteos'` | 1 |

El último es obligatorio si cambias la categoría: `$byName` busca con `str_starts_with(Str::lower(...))`, y «lacteos» ya no encontraría «lácteos y huevos»: el estante de lácteos desaparecería de la tienda demo.

**No se tocan** (son códigos, no texto):

| Dónde | Valor | Por qué |
|---|---|---|
| `DemoOperationSeeder.php` | `'DEPOSITO'` | Código de bodega |
| `PlatformSeeder.php` | `'basico'` | Slug del plan |
| `ServiceSeeder.php` | `'category' => 'panaderia'` | Slug de categoría; `Str::slug('Panadería')` sigue dando `panaderia` |
| `FashionCompanySeeder.php` | claves como `'cinturon'` | Llaves internas; los nombres visibles ya llevan tilde |
| `DemoOperationSeeder.php`, `FashionCompanySeeder.php` | nota `"Recepcion {$order->code}"` | Imita la nota que escribe la recepción del servidor: va con los mensajes PHP (§11) |

Los slugs de categoría, los correos de proveedor (`Str::slug($name, '.')`) y los SKU se calculan desde el nombre y salen iguales: `Str::slug` quita las tildes.

**Para terminar:**

```bash
php artisan migrate:fresh --seed
php artisan test
```

---

## 8. Fase F — Repaso final y verificación

### 8.1 Repaso visual (claro y oscuro)

| Pantalla | Qué mirar |
|---|---|
| Ingreso | «Correo electrónico», «Contraseña», «Olvidé mi contraseña» y, en la pestaña «Documento», «Número de documento» |
| Inicio | «Buen día», «Últimos pedidos», «Más vendidos hoy», «Aún no hay ventas hoy», «La gráfica se llena…» |
| Caja | «Código de barras», «Buscar artículo por nombre o SKU», «Devolución», «Tiquete en curso · N artículos», «Escanea un código o toca un artículo para empezar.», «Ningún artículo coincide con la búsqueda.»; el aviso de deshacer (§3.4) |
| Artículos | Título «Artículos», «Nuevo artículo», columnas «Artículo» y «Categoría» |
| Empleados > Nuevo | Turnos: «Miércoles», «Sábado» |
| Catálogo > Importar | País: «México», «Perú», «España» |
| Recibo impreso y PDF de venta a crédito | «Queda a crédito» |
| Informe de ventas y cierre Z (PDF) | «Ventas por categoría», «Artículos más vendidos», «Sangrías» |

Las tildes no cambian anchos de forma apreciable, pero revisa botones y columnas angostas (por ejemplo, «Número de documento» en el ingreso).

### 8.2 Verificación

```bash
node scripts/tildes.mjs                  # Por corregir: 0
node scripts/codemod-units.mjs --check   # nada nuevo por pasar
npx tsc --noEmit
npm run build
php artisan test
# solo si hiciste la fase E:
php artisan migrate:fresh --seed
```

---

## 9. Criterios de aceptación

- [ ] «Vaciar» muestra «Tiquete vaciado» con «Deshacer» durante 8 s y recupera líneas, cliente, aprobaciones y cambio.
- [ ] Ctrl+Z deshace mientras el aviso está visible, sin romper el Ctrl+Z normal de los campos con texto.
- [ ] Tras vaciar, escanear o elegir cliente quita el aviso; deshacer nunca pisa un tiquete nuevo.
- [ ] Cobrar y suspender no muestran aviso de deshacer.
- [ ] «Cancelar cambio» se puede deshacer; abrir otro cambio quita el aviso.
- [ ] `node scripts/tildes.mjs` termina en «Por corregir: 0» y corre en el flujo de lint.
- [ ] Las 5 frases dudosas de §6.1 quedaron corregidas y las 8 restantes intactas.
- [ ] Días y países se leen con tilde; los valores que se guardan o se envían no cambiaron.
- [ ] Recibos y PDF sin palabras sin tilde.
- [ ] (Fase E) Datos demo con tildes, estante de lácteos presente en la tienda demo, `php artisan test` en verde.

---

## 10. Reglas nuevas para `CLAUDE.md`

En «Convenciones», debajo de la fila «Interfaz»:

```markdown
| Tildes | Todo texto visible va con tildes y eñes. `node scripts/tildes.mjs` falla si reaparece una palabra del diccionario; una cadena que es código va en `ALLOW` o con `tildes-ok` en su línea. Las «dudosas» se deciden a mano |
```

En «Trampas conocidas»:

```markdown
- **Deshacer en la caja**: «Vaciar» y «Cancelar cambio» pasan por `offerUndo` (aviso de 8 s y Ctrl+Z).
  `clearTicket` queda para después de cobrar o suspender, sin aviso. Si agregas otra acción manual que
  borre el tiquete, pásala también por `offerUndo`. Deshacer nunca pisa un tiquete nuevo: el aviso se
  va en cuanto se escanea, se elige cliente o se abre otro cambio.
- **Claves que se ven**: si una clave se guarda o viaja al servidor (`work_schedule.miercoles`, el país de
  la importación), no se le pone tilde; se separa la etiqueta (`DAY_LABELS`, `{ value, label }`).
```

---

## 11. Fuera de alcance

Quedan anotados de la revisión de diseño, para otra pasada:

- **Código no encontrado deja la cuadrícula vacía (P2).** `handleBarcode` usa `fetchProducts`, que siempre reescribe `products`: si el código no existe, la caja muestra «Ningún artículo coincide con la búsqueda» con el buscador vacío. Si el servidor responde con error, el cajero lee «No hay ningún artículo con el código…». Arreglo: consulta por código que no toque la cuadrícula y mensaje propio para fallas de conexión.
- **Mensajes del servidor en PHP**: avisos flash, notas del kárdex («Recepcion …») y textos de los servicios. Se pueden barrer con la misma lista de palabras en otra pasada.
- **Color, pesos partidos y demás P2** de la revisión: el verde se dejó como está por decisión del 24 de noviembre.
