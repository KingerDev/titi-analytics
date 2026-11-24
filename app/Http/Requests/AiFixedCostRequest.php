<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Mesačný fixný náklad AI (Pinecone, Redis, server agenta…) platný od – do mesiaca. */
class AiFixedCostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'polozka' => ['required', 'string', 'max:60'],
            'suma' => ['required', 'numeric', 'min:0', 'max:99999'],
            'mena' => ['required', 'in:EUR,USD'],
            'od' => ['required', 'date_format:Y-m'],
            'do' => ['nullable', 'date_format:Y-m', 'after_or_equal:od'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'polozka.required' => 'Zadajte názov služby.',
            'suma.required' => 'Zadajte mesačnú sumu.',
            'suma.numeric' => 'Suma musí byť číslo.',
            'od.required' => 'Zadajte mesiac, od ktorého sa platí.',
            'od.date_format' => 'Mesiac v tvare RRRR-MM.',
            'do.date_format' => 'Mesiac v tvare RRRR-MM.',
            'do.after_or_equal' => 'Koniec nemôže byť pred začiatkom.',
        ];
    }
}
