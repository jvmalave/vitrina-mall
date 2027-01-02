<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SuggestAiReplyRequest extends FormRequest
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
            'tone' => ['sometimes', 'string', Rule::in(['friendly', 'direct', 'persuasive'])],
        ];
    }

    public function resolvedTone(): string
    {
        return (string) $this->validated('tone', 'friendly');
    }
}
