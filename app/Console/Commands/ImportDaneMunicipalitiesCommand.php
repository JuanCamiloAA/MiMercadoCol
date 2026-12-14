<?php

namespace App\Console\Commands;

use App\Models\DaneMunicipality;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Carga la DIVIPOLA del DANE desde el CSV oficial que descarga la persona (geoportal.dane.gov.co).
 * Idempotente por codigo: volver a correrlo actualiza nombres y no duplica.
 *
 * El archivo cambia de forma segun de donde se baje: separado por coma o punto y coma, en UTF-8 o
 * en Latin-1, y a veces con el codigo del municipio sin el cero de la izquierda o solo con sus
 * tres ultimos digitos. Por eso las columnas se buscan por nombre y el codigo se rearma.
 */
class ImportDaneMunicipalitiesCommand extends Command
{
    protected $signature = 'fiscal:import-municipalities {archivo : Ruta del CSV de DIVIPOLA}';

    protected $description = 'Carga o actualiza los municipios del DANE desde el CSV oficial de DIVIPOLA';

    public function handle(): int
    {
        $path = (string) $this->argument('archivo');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("No se encontró el archivo {$path}.");

            return self::FAILURE;
        }

        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);

        $header = fgetcsv($handle, 0, $delimiter);
        $columns = $this->columns(is_array($header) ? $header : []);

        if ($columns === null) {
            fclose($handle);
            $this->error('No se reconocieron las columnas. Se esperan el código y el nombre del departamento y del municipio.');

            return self::FAILURE;
        }

        $rows = [];
        $skipped = 0;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $row = array_map(fn ($value) => $this->utf8(trim((string) $value)), $row);
            $department = $this->digits($row[$columns['department_code']] ?? '', 2);
            $code = preg_replace('/\D/', '', (string) ($row[$columns['code']] ?? ''));
            $name = $row[$columns['name']] ?? '';
            $departmentName = $row[$columns['department_name']] ?? '';

            // Solo los tres digitos del municipio: se les antepone el departamento.
            if ($department !== null && strlen($code) > 0 && strlen($code) <= 3) {
                $code = $department.str_pad($code, 3, '0', STR_PAD_LEFT);
            }

            $code = strlen($code) >= 4 && strlen($code) <= 5 ? str_pad($code, 5, '0', STR_PAD_LEFT) : '';

            if ($code === '' || $name === '' || $departmentName === '') {
                $skipped++;

                continue;
            }

            $rows[$code] = [
                'code' => $code,
                'name' => mb_substr($this->title($name), 0, 120),
                'department_code' => $department ?? substr($code, 0, 2),
                'department_name' => mb_substr($this->title($departmentName), 0, 80),
            ];
        }

        fclose($handle);

        if ($rows === []) {
            $this->error('El archivo no trae municipios.');

            return self::FAILURE;
        }

        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DaneMunicipality::query()->upsert($chunk, ['code'], ['name', 'department_code', 'department_name']);
        }

        $this->info('Municipios cargados: '.count($rows).($skipped > 0 ? " · Filas omitidas: {$skipped}" : ''));

        return self::SUCCESS;
    }

    /**
     * @param  list<string|null>  $header
     * @return array{code: int, name: int, department_code: int, department_name: int}|null
     */
    protected function columns(array $header): ?array
    {
        $found = [];

        foreach ($header as $index => $column) {
            $key = Str::of($this->utf8((string) $column))->replace("\u{FEFF}", '')->ascii()->lower()->replaceMatches('/[^a-z]+/', ' ')->trim()->toString();
            $isCode = str_contains($key, 'cod');
            $isName = str_contains($key, 'nom');
            $isDepartment = str_contains($key, 'dep') || str_contains($key, 'dpto');
            $isMunicipality = str_contains($key, 'mun') || str_contains($key, 'mpio');

            $slot = match (true) {
                $isCode && $isMunicipality => 'code',
                $isName && $isMunicipality => 'name',
                $isCode && $isDepartment => 'department_code',
                $isName && $isDepartment => 'department_name',
                default => null,
            };

            if ($slot && ! isset($found[$slot])) {
                $found[$slot] = $index;
            }
        }

        return count($found) === 4 ? $found : null;
    }

    protected function digits(string $value, int $length): ?string
    {
        $digits = preg_replace('/\D/', '', $value);

        return $digits === '' ? null : str_pad($digits, $length, '0', STR_PAD_LEFT);
    }

    protected function utf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
    }

    /** El DANE escribe en mayusculas: «MEDELLÍN» → «Medellín», «BOGOTÁ, D.C.» → «Bogotá, D.C.». */
    protected function title(string $value): string
    {
        $title = mb_convert_case(mb_strtolower($value), MB_CASE_TITLE, 'UTF-8');
        $title = str_replace('D.c.', 'D.C.', $title);
        $title = (string) preg_replace_callback('/(?<=\s)(De|Del|La|Las|Los|El|Y)(?=\s)/u', fn ($m) => mb_strtolower($m[1]), $title);

        return mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1);
    }
}
