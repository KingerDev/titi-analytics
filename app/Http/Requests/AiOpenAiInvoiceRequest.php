<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Suma z mesačnej faktúry OpenAI na zladenie so zapísanými nákladmi. */
class AiOpenAiInvoiceRequest extends FormRequest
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
            'mesiac' => ['required', 'date_format:Y-m'],
            'suma_usd' => ['required', 'numeric', 'min:0', 'max:999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mesiac.required' => 'Zadajte mesiac faktúry.',
            'mesiac.date_format' => 'Mesiac v tvare RRRR-MM.',
            'suma_usd.required' => 'Zadajte sumu z faktúry v USD.',
            'suma_usd.numeric' => 'Suma musí byť číslo.',
        ];
    }
}
