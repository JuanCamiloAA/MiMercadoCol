<?php

namespace App\Http\Requests\Fiscal;

use App\Models\FiscalProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Activar, apagar o retomar. La lista de requisitos la revisa `FiscalActivation::moveTo()`. */
class ChangeFiscalStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(FiscalProfile::STATUSES)],
        ];
    }
}
