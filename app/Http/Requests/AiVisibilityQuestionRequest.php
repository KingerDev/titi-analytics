<?php

namespace App\Http\Requests;

use App\Services\AiVisibilityQuestions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AiVisibilityQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['tema' => trim((string) $this->tema) ?: 'Bez témy']);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'otazka' => [
                'bail', 'required', 'string', 'min:10', 'max:200',
                Rule::notIn(array_column(app(AiVisibilityQuestions::class)->stable(), 'question')),
                Rule::unique(AiVisibilityQuestions::TABLE, 'question'),
            ],
            'tema' => ['required', 'string', 'max:50'],
        ];
    }

    /** @return list<callable> */
    public function after(AiVisibilityQuestions $questions): array
    {
        return [function (Validator $validator) use ($questions): void {
            if ($questions->full()) {
                $validator->errors()->add('otazka', self::fullMessage());
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'otazka.required' => 'Napíš otázku.',
            'otazka.min' => 'Otázka je príliš krátka.',
            'otazka.max' => 'Otázka môže mať najviac 200 znakov.',
            'otazka.not_in' => 'Táto otázka je medzi stálymi, meria sa každý týždeň.',
            'otazka.unique' => 'Táto otázka už v zozname je. Ak je vypnutá, stačí ju zapnúť.',
            'tema.max' => 'Téma môže mať najviac 50 znakov.',
        ];
    }

    public static function fullMessage(): string
    {
        return 'Naraz môže byť zapnutých najviac '.config('ai_visibility.variable_limit').' variabilných otázok. Najprv niektorú vypni.';
    }
}
