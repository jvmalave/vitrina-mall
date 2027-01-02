<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use Illuminate\Foundation\Http\FormRequest;

class UpdateQuickReplyTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('title') && is_string($this->input('title'))) {
            $merged['title'] = trim(preg_replace('/\s+/u', ' ', strip_tags($this->input('title'))) ?? '');
        }

        if ($this->has('body') && is_string($this->input('body'))) {
            $merged['body'] = trim(preg_replace("/\R{3,}/u", "\n\n", strip_tags($this->input('body'))) ?? '');
        }

        if ($this->has('channel_scope') && is_string($this->input('channel_scope'))) {
            $merged['channel_scope'] = strtolower(trim($this->input('channel_scope')));
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'         => ['sometimes', 'required', 'string', 'min:2', 'max:60'],
            'body'          => ['sometimes', 'required', 'string', 'min:4', 'max:1500'],
            'channel_scope' => ['sometimes', 'required', 'string', 'in:all,public_qa,private_chat'],
            'sort_order'    => ['sometimes', 'integer', 'min:0', 'max:999'],
            'is_active'     => ['sometimes', 'boolean'],
        ];
    }
}
