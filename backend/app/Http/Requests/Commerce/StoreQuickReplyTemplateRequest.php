<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use App\Models\QuickReplyTemplate;
use Illuminate\Foundation\Http\FormRequest;

class StoreQuickReplyTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $title = is_string($this->input('title'))
            ? trim(preg_replace('/\s+/u', ' ', strip_tags($this->input('title'))) ?? '')
            : '';

        $body = is_string($this->input('body'))
            ? trim(preg_replace("/\R{3,}/u", "\n\n", strip_tags($this->input('body'))) ?? '')
            : '';

        $scope = is_string($this->input('channel_scope'))
            ? strtolower(trim($this->input('channel_scope')))
            : QuickReplyTemplate::SCOPE_ALL;

        $this->merge([
            'title'         => $title,
            'body'          => $body,
            'channel_scope' => $scope !== '' ? $scope : QuickReplyTemplate::SCOPE_ALL,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'         => ['required', 'string', 'min:2', 'max:60'],
            'body'          => ['required', 'string', 'min:4', 'max:1500'],
            'channel_scope' => ['nullable', 'string', 'in:all,public_qa,private_chat'],
            'sort_order'    => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active'     => ['nullable', 'boolean'],
        ];
    }
}
