<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UploadProductImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'image' => [
                'required',
                'file',
                'mimes:jpeg,png,webp,jpg',
                'max:2048', // Límite estricto de 2 MB (CU-E04-03)
            ],
            'variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'Debe adjuntar un archivo de imagen.',
            'image.file' => 'El archivo adjunto no es válido.',
            'image.mimes' => 'El formato de imagen debe ser JPEG, PNG o WebP.',
            'image.max' => 'El tamaño del archivo no puede superar los 2048 KB (2 MB).',
            'variant_id.exists' => 'La variante asociada especificada no existe en la tienda.',
        ];
    }
}