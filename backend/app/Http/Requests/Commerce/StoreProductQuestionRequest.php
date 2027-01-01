<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // La autenticación del comprador es garantizada previamente por EnsureCustomerAuthenticated
        return true;
    }

    /**
     * Sanitiza la consulta contra XSS eliminando etiquetas HTML y espacios excesivos antes de validar.
     */
    protected function prepareForValidation(): void
    {
        $raw = (string) $this->input('question_text', '');
        $sanitized = strip_tags($raw);
        $sanitized = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $sanitized);
        $sanitized = (string) preg_replace('/\s+/u', ' ', $sanitized);

        $this->merge([
            'question_text' => trim($sanitized),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question_text' => ['required', 'string', 'min:10', 'max:600'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question_text.required' => 'Escribe tu pregunta sobre el producto antes de enviarla.',
            'question_text.min'      => 'Tu pregunta debe tener al menos 10 caracteres para que el comercio pueda ayudarte mejor.',
            'question_text.max'      => 'La pregunta no puede superar los 600 caracteres.',
        ];
    }
}
