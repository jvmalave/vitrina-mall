<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use Illuminate\Foundation\Http\FormRequest;

class AnswerProductQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Sanitiza la respuesta eliminando etiquetas HTML pero conservando saltos de línea legibles.
     */
    protected function prepareForValidation(): void
    {
        $raw = (string) $this->input('answer_text', '');
        $sanitized = strip_tags($raw);
        $sanitized = str_replace(["\r\n", "\r"], "\n", $sanitized);
        $sanitized = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $sanitized);
        $sanitized = (string) preg_replace('/[ \t]+/u', ' ', $sanitized);
        $sanitized = (string) preg_replace("/\n{3,}/", "\n\n", $sanitized);

        $this->merge([
            'answer_text' => trim($sanitized),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'answer_text' => ['required', 'string', 'min:2', 'max:1500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'answer_text.required' => 'Debes ingresar una respuesta para el cliente.',
            'answer_text.min'      => 'La respuesta debe contener al menos 2 caracteres.',
            'answer_text.max'      => 'La respuesta no puede superar los 1500 caracteres.',
        ];
    }
}
