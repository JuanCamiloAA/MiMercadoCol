<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Models\DaneMunicipality;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El buscador de municipios del DANE: lo usan la ficha del cliente, la sede, los datos del emisor y
 * la caja. Responde `{value, label}` como los demas `Select`.
 */
class MunicipalityController extends Controller
{
    public const LIMIT = 20;

    public function search(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code'));

        if ($code !== '') {
            $one = DaneMunicipality::query()->find($code);

            return response()->json(['data' => $one ? [$this->option($one)] : []]);
        }

        $term = trim((string) $request->query('q'));

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => [], 'empty' => ! DaneMunicipality::query()->exists()]);
        }

        $like = addcslashes($term, '%_\\');

        $items = DaneMunicipality::query()
            ->where(fn ($query) => $query
                ->where('name', 'like', $like.'%')
                ->orWhere('name', 'like', '% '.$like.'%')
                ->orWhere('department_name', 'like', $like.'%')
                ->orWhere('code', 'like', $like.'%'))
            // Primero los que empiezan por lo escrito: «Cali» antes que «Calima».
            ->orderByRaw('CASE WHEN name = ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$term, $like.'%'])
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        return response()->json(['data' => $items->map(fn (DaneMunicipality $item) => $this->option($item))->values()]);
    }

    /**
     * @return array{value: string, label: string}
     */
    protected function option(DaneMunicipality $item): array
    {
        return ['value' => $item->code, 'label' => $item->label().' ('.$item->code.')'];
    }
}
