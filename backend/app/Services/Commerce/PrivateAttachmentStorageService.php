<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Gestiona almacenamiento privado, limpieza de metadatos EXIF vía re-codificación WebP
 * y entrega controlada por streaming para imágenes adjuntas en mensajería privada.
 */
class PrivateAttachmentStorageService
{
    public const MAX_SIZE_KB = 3072; // 3 MB
    public const MAX_SIZE_BYTES = 3145728;
    private const MAX_DIMENSION_PX = 1600;
    private const QUALITY_WEBP = 80;

    /**
     * Valida, optimiza a WebP (eliminando EXIF) y guarda la imagen en el disco privado `local`.
     *
     * @return array{path: string, mime: string, size_bytes: int}
     */
    public function store(UploadedFile $file, string $tenantUuid, string $conversationId): array
    {
        if (! $file->isValid()) {
            throw new RuntimeException('El archivo adjunto no se cargó correctamente.');
        }

        if ((int) $file->getSize() > self::MAX_SIZE_BYTES) {
            throw new HttpException(422, 'La imagen adjunta supera el tamaño máximo permitido de 3 MB.');
        }

        $imageResource = $this->createImageResource($file);
        if ($imageResource === false) {
            throw new HttpException(422, 'El archivo adjunto no corresponde a una imagen JPG, PNG o WebP válida.');
        }

        $resizedResource = $this->resizeIfNeeded($imageResource);

        // Re-codificar a WebP garantiza la eliminación completa de metadatos EXIF (GPS/dispositivo)
        ob_start();
        $success = imagewebp($resizedResource, null, self::QUALITY_WEBP);
        $webpBuffer = ob_get_clean();

        if ($resizedResource !== $imageResource) {
            imagedestroy($resizedResource);
        }
        imagedestroy($imageResource);

        if (! $success || $webpBuffer === false || $webpBuffer === '') {
            throw new RuntimeException('No fue posible procesar y comprimir la imagen adjunta.');
        }

        $fileUuid = (string) Str::uuid7();
        $relativePath = "tenants/{$tenantUuid}/communications/{$conversationId}/{$fileUuid}.webp";

        Storage::disk('local')->put($relativePath, $webpBuffer);

        return [
            'path'       => $relativePath,
            'mime'       => 'image/webp',
            'size_bytes' => strlen($webpBuffer),
        ];
    }

    /**
     * Entrega por streaming una imagen privada validando estrictamente el prefijo del inquilino.
     */
    public function stream(string $attachmentPath, string $expectedTenantUuid): StreamedResponse
    {
        $expectedPrefix = "tenants/{$expectedTenantUuid}/communications/";

        // Prevención de path traversal o lecturas cruzadas entre comercios
        if (
            str_contains($attachmentPath, '..') ||
            ! str_starts_with($attachmentPath, $expectedPrefix) ||
            ! Storage::disk('local')->exists($attachmentPath)
        ) {
            throw new HttpException(404, 'La imagen adjunta no está disponible.');
        }

        return Storage::disk('local')->response($attachmentPath, basename($attachmentPath), [
            'Content-Type'           => 'image/webp',
            'Content-Disposition'    => 'inline; filename="' . basename($attachmentPath) . '"',
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Elimina de forma segura un archivo adjunto (usado para compensación ante fallos de transacción).
     */
    public function deleteQuietly(?string $attachmentPath): void
    {
        if (! is_string($attachmentPath) || trim($attachmentPath) === '' || str_contains($attachmentPath, '..')) {
            return;
        }

        if (Storage::disk('local')->exists($attachmentPath)) {
            Storage::disk('local')->delete($attachmentPath);
        }
    }

    /**
     * @return \GdImage|false
     */
    private function createImageResource(UploadedFile $file)
    {
        $mime = (string) $file->getMimeType();
        $realPath = (string) $file->getRealPath();

        if ($realPath === '' || ! is_file($realPath)) {
            return false;
        }

        return match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($realPath),
            'image/png'  => $this->createFromPngPreservingAlpha($realPath),
            'image/webp' => @imagecreatefromwebp($realPath),
            default      => false,
        };
    }

    /**
     * @return \GdImage|false
     */
    private function createFromPngPreservingAlpha(string $path)
    {
        $image = @imagecreatefrompng($path);
        if ($image !== false) {
            imagepalettetotruecolor($image);
            imagealphablending($image, true);
            imagesavealpha($image, true);
        }

        return $image;
    }

    /**
     * Reduce proporcionalmente fotografías de alta resolución para optimizar rendimiento en PWA móvil.
     *
     * @param \GdImage $source
     * @return \GdImage
     */
    private function resizeIfNeeded($source)
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if ($width <= self::MAX_DIMENSION_PX && $height <= self::MAX_DIMENSION_PX) {
            return $source;
        }

        $ratio = min(self::MAX_DIMENSION_PX / max(1, $width), self::MAX_DIMENSION_PX / max(1, $height));
        $targetWidth = max(1, (int) round($width * $ratio));
        $targetHeight = max(1, (int) round($height * $ratio));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);

        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }
}
