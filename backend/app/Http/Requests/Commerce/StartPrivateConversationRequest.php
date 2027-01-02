<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use App\Models\PrivateConversation;
use App\Services\Commerce\PrivateAttachmentStorageService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StartPrivateConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $rawBody = $this->input('body');
        $cleanBody = null;

        if (is_string($rawBody)) {
            $stripped = strip_tags($rawBody);
            $normalized = preg_replace('/[^\S\r\n]+/u', ' ', $stripped) ?? $stripped;
            $normalized = preg_replace("/\R{3,}/u", "\n\n", $normalized) ?? $normalized;
            $trimmed = trim($normalized);
            $cleanBody = $trimmed !== '' ? $trimmed : null;
        }

        $this->merge([
            'context_type' => is_string($this->input('context_type'))
                ? strtolower(trim($this->input('context_type')))
                : PrivateConversation::CONTEXT_GENERAL,
            'body' => $cleanBody,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'context_type' => ['required', 'string', 'in:product,order,general'],
            'product_id'   => ['nullable', 'string', 'max:160', 'required_if:context_type,product'],
            'order_id'     => ['nullable', 'string', 'max:64', 'required_if:context_type,order'],
            'body'         => ['nullable', 'string', 'max:1500'],
            'attachment'   => [
                'nullable',
                'file',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:' . PrivateAttachmentStorageService::MAX_SIZE_KB,
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = $this->input('body');
                $hasBody = is_string($body) && mb_strlen($body, 'UTF-8') > 0;
                $hasAttachment = $this->hasFile('attachment');

                if (! $hasBody && ! $hasAttachment) {
                    $validator->errors()->add('body', 'Debes escribir un mensaje o adjuntar una imagen.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attachment.mimetypes' => 'Solo se permiten imágenes en formato JPG, PNG o WebP.',
            'attachment.max'       => 'La imagen adjunta no puede superar los 3 MB.',
            'body.max'             => 'El mensaje no puede superar los 1500 caracteres.',
        ];
    }
}
