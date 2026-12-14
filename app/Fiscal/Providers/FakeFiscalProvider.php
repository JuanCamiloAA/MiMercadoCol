<?php

namespace App\Fiscal\Providers;

use App\Fiscal\CanonicalDocument;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Services\NumberSequenceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * El conector de prueba: no habla con nadie. Sirve para las pruebas, para la demostracion y para
 * que una empresa ensaye el flujo completo antes de contratar proveedor.
 *
 * - Solo en ambiente de pruebas: `FiscalActivation` no deja usarlo como cuenta de produccion.
 * - Acepta al instante con un CUFE falso (`sha384` de `uuid-revision`) y un QR que se ve falso a
 *   proposito. Todo lo que emite dice «Documento de prueba, sin validez fiscal».
 * - `behavior` simula casos: `accept`, `reject`, `flaky` (falla el primer intento) y `async`
 *   (responde «en proceso» y acepta al consultar). `own_numbering` prueba los dos modos de
 *   numeracion.
 */
class FakeFiscalProvider extends AbstractFiscalProvider
{
    public const PROVIDER = 'fake';

    public const NOTICE = 'Documento de prueba, sin validez fiscal';

    public const BEHAVIOR_ACCEPT = 'accept';

    public const BEHAVIOR_REJECT = 'reject';

    public const BEHAVIOR_FLAKY = 'flaky';

    public const BEHAVIOR_ASYNC = 'async';

    public const OWN_PREFIX = 'PRUE';

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Conector de prueba';
    }

    public function description(): string
    {
        return 'Simula un proveedor tecnológico sin hablar con la DIAN. Sirve para ensayar el flujo completo antes de contratar uno; lo que emite no tiene validez fiscal.';
    }

    public function fields(): array
    {
        return [
            [
                'key' => 'behavior',
                'label' => 'Cómo responde',
                'secret' => false,
                'required' => true,
                'options' => [
                    self::BEHAVIOR_ACCEPT => 'Acepta todo',
                    self::BEHAVIOR_REJECT => 'Rechaza todo',
                    self::BEHAVIOR_FLAKY => 'Falla el primer intento',
                    self::BEHAVIOR_ASYNC => 'Responde después',
                ],
                'hint' => 'Para ensayar qué pasa cuando el proveedor rechaza, falla o tarda.',
            ],
            [
                'key' => 'own_numbering',
                'label' => 'El proveedor pone el número',
                'secret' => false,
                'required' => false,
                'boolean' => true,
                'hint' => 'Encendido, no hace falta cargar numeración: el número lo pone el conector.',
            ],
        ];
    }

    public function capabilities(): array
    {
        return [
            self::CAP_POS, self::CAP_INVOICE, self::CAP_CREDIT_NOTE, self::CAP_POS_ADJUSTMENT,
            self::CAP_SANDBOX, self::CAP_ASYNC, self::CAP_PDF, self::CAP_XML,
        ];
    }

    public function numbersFor(FiscalProviderAccount $account): bool
    {
        return $account->flag('own_numbering');
    }

    public function softwareInfo(FiscalProviderAccount $account): array
    {
        return ['name' => 'Conector de prueba ('.mb_strtolower(self::NOTICE).')', 'nit' => null];
    }

    public function test(FiscalProviderAccount $account): ProviderTestResult
    {
        if ($account->environment !== FiscalProviderAccount::ENV_TESTING) {
            return new ProviderTestResult(false, 'El conector de prueba solo funciona en el ambiente de pruebas.');
        }

        return new ProviderTestResult(true, 'Conexión lista. Lo que emita este conector no tiene validez fiscal.', ['behavior' => $this->behavior($account)]);
    }

    public function send(CanonicalDocument $document, FiscalProviderAccount $account): ProviderResult
    {
        return match ($this->behavior($account)) {
            self::BEHAVIOR_REJECT => new ProviderResult(
                ProviderResult::REJECTED,
                messages: ['Rechazo simulado por el conector de prueba: el documento no pasó la validación.'],
                httpStatus: 422,
            ),
            self::BEHAVIOR_FLAKY => Cache::add($this->flakyKey($document->idempotencyKey()), true, now()->addDay())
                ? ProviderResult::error('Falla simulada por el conector de prueba. Se reintentará solo.', true, 503)
                : $this->accepted($document->uuid(), $document->revision(), $account, $document->get('full_number')),
            self::BEHAVIOR_ASYNC => new ProviderResult(ProviderResult::PROCESSING, messages: ['Recibido por el conector de prueba; la respuesta llega después.'], httpStatus: 202),
            default => $this->accepted($document->uuid(), $document->revision(), $account, $document->get('full_number')),
        };
    }

    public function fetch(FiscalDocument $document, FiscalProviderAccount $account): ?ProviderResult
    {
        if ($this->behavior($account) === self::BEHAVIOR_REJECT) {
            return new ProviderResult(ProviderResult::REJECTED, messages: ['Rechazo simulado por el conector de prueba.'], httpStatus: 200);
        }

        return $this->accepted($document->uuid, (int) $document->revision, $account, $document->full_number);
    }

    public function download(FiscalDocument $document, FiscalProviderAccount $account, string $format): ?string
    {
        $number = $document->full_number ?? $document->uuid;

        return match ($format) {
            'pdf' => self::minimalPdf([
                mb_strtoupper(self::NOTICE),
                $document->typeLabel().' '.$number,
                'CUFE/CUDE: '.mb_substr((string) $document->cufe, 0, 40).'...',
                'Total: $ '.number_format((int) $document->total, 0, ',', '.'),
            ]),
            'xml' => '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<DocumentoDePrueba aviso="'.self::NOTICE.'">'
                .'<Tipo>'.e($document->document_type).'</Tipo>'
                .'<Numero>'.e((string) $number).'</Numero>'
                .'<CUFE>'.e((string) $document->cufe).'</CUFE>'
                .'<Total>'.(int) $document->total.'</Total>'
                .'</DocumentoDePrueba>',
            default => null,
        };
    }

    /** El CUFE de prueba: el mismo para el mismo envio, distinto para cada revision. */
    public static function fakeCufe(string $uuid, int $revision): string
    {
        return hash('sha384', "{$uuid}-{$revision}");
    }

    protected function accepted(string $uuid, int $revision, FiscalProviderAccount $account, ?string $fullNumber): ProviderResult
    {
        $prefix = null;
        $number = null;

        if ($this->numbersFor($account)) {
            $prefix = self::OWN_PREFIX;
            // Como un proveedor de verdad: el mismo documento conserva su numero al reenviarlo.
            $number = (int) Cache::rememberForever(
                'fiscal-fake:number:'.$uuid,
                // Un contador por empresa y ambiente: el numero fiscal es unico ahi, no por cuenta.
                fn () => app(NumberSequenceService::class)->next((int) $account->company_id, 'fiscal-fake:'.$account->environment),
            );
            $fullNumber = $prefix.$number;
        }

        $cufe = self::fakeCufe($uuid, $revision);

        return new ProviderResult(
            ProviderResult::ACCEPTED,
            prefix: $prefix,
            number: $number,
            cufe: $cufe,
            qrPayload: mb_strtoupper(self::NOTICE)."\nNumero: ".($fullNumber ?? $uuid)."\nCUFE: {$cufe}\nhttps://ejemplo.invalid/documento-de-prueba/{$uuid}",
            providerDocumentId: 'PRUEBA-'.$uuid,
            validatedAt: CarbonImmutable::now(),
            messages: [self::NOTICE.'.'],
            httpStatus: 200,
            raw: ['simulated' => true],
        );
    }

    protected function behavior(FiscalProviderAccount $account): string
    {
        $behavior = $account->publicField('behavior') ?? self::BEHAVIOR_ACCEPT;

        return in_array($behavior, [self::BEHAVIOR_ACCEPT, self::BEHAVIOR_REJECT, self::BEHAVIOR_FLAKY, self::BEHAVIOR_ASYNC], true)
            ? $behavior
            : self::BEHAVIOR_ACCEPT;
    }

    protected function flakyKey(string $idempotencyKey): string
    {
        return 'fiscal-fake:flaky:'.$idempotencyKey;
    }

    /**
     * Un PDF de una pagina con unas lineas de texto, sin librerias: basta para probar la descarga
     * y el adjunto del correo.
     *
     * @param  list<string>  $lines
     */
    public static function minimalPdf(array $lines): string
    {
        $text = 'BT /F1 11 Tf 40 780 Td 14 TL';

        foreach ($lines as $line) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $line) ?: '';
            $text .= ' ('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii).') Tj T*';
        }

        $text .= ' ET';

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
