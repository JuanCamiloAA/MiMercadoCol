<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un municipio de la DIVIPOLA del DANE. La lista la carga `fiscal:import-municipalities` desde el
 * archivo oficial; nadie la escribe a mano.
 */
class DaneMunicipality extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $fillable = ['code', 'name', 'department_code', 'department_name'];

    /** «Medellín, Antioquia». */
    public function label(): string
    {
        return $this->name.', '.$this->department_name;
    }

    /**
     * @return array{code: string, name: string, department_code: string, department_name: string, label: string}
     */
    public function present(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'department_code' => $this->department_code,
            'department_name' => $this->department_name,
            'label' => $this->label(),
        ];
    }

    /** Si el codigo existe. Para las reglas de validacion. */
    public static function known(?string $code): bool
    {
        return $code !== null && $code !== '' && self::query()->whereKey($code)->exists();
    }
}
