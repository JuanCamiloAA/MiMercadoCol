<?php

namespace App\Services;

use App\Imports\DocumentImport;
use App\Imports\MasterImport;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lector de los archivos de importacion de maestras.
 *
 * Una sola implementacion para todos los modulos: abre el archivo, empareja encabezados con
 * columnas y le entrega cada fila a la definicion del modulo. Guarda el detalle de lo que no
 * pudo entrar, porque «se omitieron 12 filas» sin decir por que obliga a adivinar.
 */
class MasterImportService
{
    /** Cuantos errores se le devuelven a la persona: mas que esto no se alcanza a leer. */
    public const MAX_ERRORS = 12;

    /** @var list<array{line: int, reason: string}> todas las filas que no entraron, para el reporte */
    protected array $failures = [];

    /**
     * Recorre el archivo y guarda fila por fila.
     *
     * Cada fila va en su propio punto de guardado: si una revienta (un tope del plan, un indice
     * unico, lo que sea) se deshace solo esa y se reporta, sin tumbar las demas. Con `$dryRun`
     * todo se deshace al final: es la vista previa, que cuenta exactamente lo que pasaria.
     *
     * Un `DocumentImport` cuenta documentos, no filas: `created` y `skipped` son documentos y
     * `documents` cuantos hubo; `rows_success` y `rows_failed` siempre son filas del archivo.
     *
     * Todo corre con la empresa destino como activa (`TenantContext::within`): la carga masiva de
     * plataforma importa para una empresa distinta de la elegida arriba.
     *
     * @return array{created: int, updated: int, skipped: int, errors: list<string>, rows: int, documents: ?int, rows_success: int, rows_failed: int, failures: list<array{line: int, reason: string}>, sample: list<array{line: int, action: string, label: string, reason: ?string}>}
     */
    public function run(MasterImport $import, string $path, int $companyId, bool $dryRun = false): array
    {
        $work = fn () => $this->read($import, $path, $companyId, $dryRun);

        return $companyId > 0 ? TenantContext::within($companyId, $work) : $work();
    }

    /**
     * @return array<string, mixed>
     */
    protected function read(MasterImport $import, string $path, int $companyId, bool $dryRun): array
    {
        $this->failures = [];
        $rows = 0;
        $sample = [];

        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw ValidationException::withMessages(['file' => ['No se pudo abrir el archivo.']]);
        }

        try {
            $delimiter = $this->delimiter($path);
            $header = fgetcsv($handle, 0, $delimiter);

            if ($header === false) {
                throw ValidationException::withMessages(['file' => ['El archivo esta vacio.']]);
            }

            $header = $this->normalizeHeader($header, $import);
            $this->assertHeaderIsUsable($import, $header);

            if ($import instanceof DocumentImport) {
                return $this->readDocuments($import, $handle, $delimiter, $header, $companyId, $dryRun);
            }

            $created = 0;
            $updated = 0;
            $skipped = 0;
            $errors = [];
            $line = 1;

            DB::beginTransaction();

            try {
                while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                    $line++;

                    if ($this->isBlank($row)) {
                        continue;
                    }

                    $rows++;
                    $data = $this->combine($header, $row);
                    [$action, $reason] = $this->importRow($import, $data, $companyId);

                    match ($action) {
                        'create' => $created++,
                        'update' => $updated++,
                        default => $skipped++,
                    };

                    if ($reason !== null) {
                        $this->addError($errors, $line, $reason);
                    }

                    if (count($sample) < 20) {
                        $sample[] = ['line' => $line, 'action' => $action, 'label' => $import->rowLabel($data), 'reason' => $reason];
                    }
                }

                $dryRun ? DB::rollBack() : DB::commit();
            } catch (\Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => $errors,
                'rows' => $rows,
                'documents' => null,
                'rows_success' => $created + $updated,
                'rows_failed' => $skipped,
                'failures' => $this->failures,
                'sample' => $sample,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Lee el archivo entero, junta las filas por documento y guarda cada documento en su propio
     * punto de guardado. Un documento entra completo o no entra: si una de sus filas falla, sus
     * demas filas tambien van al reporte de errores, porque hay que corregirlo y subirlo entero.
     *
     * @param  resource  $handle
     * @param  list<string>  $header
     * @return array<string, mixed>
     */
    protected function readDocuments(DocumentImport $import, $handle, string $delimiter, array $header, int $companyId, bool $dryRun): array
    {
        /** @var array<string, array<int, array<string, string|null>>> $groups */
        $groups = [];
        $rows = 0;
        $line = 1;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;

            if ($this->isBlank($row)) {
                continue;
            }

            $rows++;
            $data = $this->combine($header, $row);
            $key = trim($import->documentKey($data, $companyId));

            $groups[$key === '' ? "\0fila{$line}" : $key][$line] = $data;
        }

        $created = 0;
        $skipped = 0;
        $rowsSuccess = 0;
        $rowsFailed = 0;
        $errors = [];
        $sample = [];

        DB::beginTransaction();

        try {
            foreach ($groups as $lines) {
                [$action, $reason] = $this->importDocument($import, $lines, $companyId);
                $first = array_key_first($lines);

                if ($action === 'create') {
                    $created++;
                    $rowsSuccess += count($lines);
                } else {
                    $skipped++;
                    $rowsFailed += count($lines);
                    $this->addDocumentError($errors, array_keys($lines), (string) $reason);
                }

                if (count($sample) < 20) {
                    $sample[] = ['line' => $first, 'action' => $action, 'label' => $import->documentLabel($lines), 'reason' => $reason];
                }
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return [
            'created' => $created,
            'updated' => 0,
            'skipped' => $skipped,
            'errors' => $errors,
            'rows' => $rows,
            'documents' => count($groups),
            'rows_success' => $rowsSuccess,
            'rows_failed' => $rowsFailed,
            'failures' => $this->failures,
            'sample' => $sample,
        ];
    }

    /**
     * @param  array<int, array<string, string|null>>  $lines
     * @return array{0: string, 1: ?string}
     */
    protected function importDocument(DocumentImport $import, array $lines, int $companyId): array
    {
        // Lo del renglon, en cada fila; lo del documento (fecha, proveedor), en alguna.
        $perDocument = $import->headerColumns();

        foreach ($lines as $line => $data) {
            $missing = array_values(array_diff($this->missingRequired($import, $data), $perDocument));

            if ($missing !== []) {
                return ['skip', (count($lines) > 1 ? "la fila {$line} no trae " : 'falta ').implode(' y ', $missing)];
            }
        }

        foreach (array_intersect($import->required(), $perDocument) as $column) {
            $present = array_filter($lines, fn (array $data) => trim((string) ($data[$column] ?? '')) !== '');

            if ($present === []) {
                return ['skip', "falta {$column}"];
            }
        }

        try {
            $reason = DB::transaction(fn () => $import->storeDocument($lines, $companyId));

            return $reason === null ? ['create', null] : ['skip', $reason];
        } catch (ValidationException $exception) {
            return ['skip', (string) collect($exception->errors())->flatten()->first()];
        } catch (UniqueConstraintViolationException) {
            return ['skip', 'ya hay un registro con esos datos'];
        } catch (QueryException $exception) {
            report($exception);

            return ['skip', 'no se pudo guardar: '.mb_substr($exception->getMessage(), 0, 120)];
        } catch (\RuntimeException $exception) {
            // Los motivos que escribe la importacion para la persona.
            return ['skip', $exception->getMessage()];
        } catch (\Throwable $exception) {
            report($exception);

            return ['skip', 'no se pudo guardar: '.mb_substr($exception->getMessage(), 0, 120)];
        }
    }

    /**
     * Todas las filas del documento van al reporte; al mensaje en pantalla, uno por documento.
     *
     * @param  list<string>  $errors
     * @param  list<int>  $lines
     */
    protected function addDocumentError(array &$errors, array $lines, string $reason): void
    {
        foreach ($lines as $line) {
            $this->failures[] = ['line' => $line, 'reason' => $reason];
        }

        if (count($errors) >= self::MAX_ERRORS) {
            return;
        }

        $where = count($lines) === 1 ? "Fila {$lines[0]}" : 'Filas '.min($lines).' a '.max($lines);
        $errors[] = "{$where}: {$reason}.";
    }

    /**
     * Una fila: devuelve que paso (`create`, `update` o `skip`) y, si no entro, por que.
     *
     * @param  array<string, string|null>  $data
     * @return array{0: string, 1: ?string}
     */
    protected function importRow(MasterImport $import, array $data, int $companyId): array
    {
        $missing = $this->missingRequired($import, $data);

        if ($missing !== []) {
            return ['skip', 'falta '.implode(' y ', $missing)];
        }

        // Lo que no se puede traducir se explica con el mensaje de la maestra, tal cual.
        try {
            $payload = $import->payload($data, $companyId);
        } catch (\Throwable $exception) {
            return ['skip', $exception->getMessage()];
        }

        if ($payload === null) {
            return ['skip', 'los datos no corresponden a nada conocido'];
        }

        try {
            return DB::transaction(function () use ($import, $data, $payload, $companyId) {
                $existing = $import->existing($data, $companyId);

                if ($existing) {
                    if (! $import->allowsUpdate()) {
                        return ['skip', 'ya existe'];
                    }

                    $existing->fill($payload)->save();
                    $import->saved($existing, $data, $companyId);

                    return ['update', null];
                }

                // Los topes del plan: una fila que los pase no entra, y se dice por que.
                $import->beforeCreate($payload, $companyId);

                $record = $import->store($payload, $companyId);
                $import->created($record);
                $import->saved($record, $data, $companyId);

                return ['create', null];
            });
        } catch (ValidationException $exception) {
            return ['skip', (string) collect($exception->errors())->flatten()->first()];
        } catch (\Throwable $exception) {
            report($exception);

            return ['skip', $exception instanceof UniqueConstraintViolationException
                ? 'ya hay un registro con esos datos'
                : 'no se pudo guardar: '.mb_substr($exception->getMessage(), 0, 120)];
        }
    }

    /**
     * Excel de Colombia guarda con punto y coma, el de otras partes con coma: se mira el
     * encabezado y se usa el que mas separa.
     */
    protected function delimiter(string $path): string
    {
        $first = (string) fgets(fopen($path, 'r'));

        return substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
    }

    /**
     * «Artículo principal», «articulo principal» y «articulo_principal» son la misma columna.
     *
     * @param  list<string|null>  $header
     * @return list<string>
     */
    protected function normalizeHeader(array $header, MasterImport $import): array
    {
        $aliases = $import->aliases();

        return array_map(function ($column, $index) use ($aliases) {
            $value = (string) $column;

            // Excel antepone el BOM de UTF-8 y sin quitarlo la primera columna nunca coincide.
            if ($index === 0) {
                $value = preg_replace('/^\x{FEFF}/u', '', $value) ?? $value;
            }

            $key = preg_replace('/[\s\-]+/', '_', Str::ascii(mb_strtolower(trim($value)))) ?? '';

            return $aliases[$key] ?? $key;
        }, $header, array_keys($header));
    }

    /**
     * @param  list<string>  $header
     */
    protected function assertHeaderIsUsable(MasterImport $import, array $header): void
    {
        $missing = array_values(array_diff($import->required(), $header));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => ['Al archivo le faltan columnas obligatorias: '.implode(', ', $missing).'.'],
            ]);
        }

        foreach ($import->eitherOf() as $group) {
            if (array_intersect($group, $header) === []) {
                throw ValidationException::withMessages([
                    'file' => ['Al archivo le falta la columna '.implode(' o ', $group).'.'],
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $header
     * @param  list<string|null>  $row
     * @return array<string, string|null>
     */
    protected function combine(array $header, array $row): array
    {
        $values = array_pad(array_slice($row, 0, count($header)), count($header), null);

        return array_combine($header, $values);
    }

    /**
     * @param  list<string|null>  $row
     */
    protected function isBlank(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string|null>  $data
     * @return list<string>
     */
    protected function missingRequired(MasterImport $import, array $data): array
    {
        $empty = fn (string $column) => trim((string) ($data[$column] ?? '')) === '';
        $missing = array_values(array_filter($import->required(), $empty));

        // De un grupo basta una: falta solo si vienen todas vacias.
        foreach ($import->eitherOf() as $group) {
            if (array_filter($group, fn (string $column) => ! $empty($column)) === []) {
                $missing[] = implode(' o ', $group);
            }
        }

        return $missing;
    }

    /**
     * @param  list<string>  $errors
     */
    protected function addError(array &$errors, int $line, string $reason): void
    {
        $this->failures[] = ['line' => $line, 'reason' => $reason];

        if (count($errors) >= self::MAX_ERRORS) {
            return;
        }

        $errors[] = "Fila {$line}: {$reason}.";
    }
}
