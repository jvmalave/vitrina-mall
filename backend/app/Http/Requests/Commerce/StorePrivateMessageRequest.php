<?php

declare(strict_types=1);

namespace App\Http\Requests\Commerce;

use App\Services\Commerce\PrivateAttachmentStorageService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePrivateMessageRequest extends FormRequest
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

        $merge = ['body' => $cleanBody];
        if ($this->has('is_ai_assisted')) {
            $merge['is_ai_assisted'] = filter_var($this->input('is_ai_assisted'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }
        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body'           => ['nullable', 'string', 'max:1500'],
            'is_ai_assisted' => ['sometimes', 'boolean'],
            'attachment' => [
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
