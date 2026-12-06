<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Servicio de Almacenamiento y Optimización Segregada de Comprobantes Bancarios (US-E08-01 / Modalidad Single).
 * 
 * Cumplimiento de Reglas:
 * - RN-E04-03.1: Aislamiento físico de archivos bajo storage/app/tenants/{tenant_uuid}/receipts/.
 * - RN-E04-03.2: Optimización obligatoria y conversión a WebP para reducción de consumo de disco.
 */
class ReceiptStorageService
{
    private const QUALITY_WEBP = 80;

    /**
     * Procesa, optimiza a WebP y persiste el capture del comprobante bancario en el árbol del inquilino.
     *
     * @param UploadedFile $file Archivo de imagen subido desde el formulario.
     * @param string $tenantUuid Identificador UUID de la tienda activa.
     * @param string $orderId Identificador UUIDv7 de la orden de compra.
     * @return string Ruta relativa del archivo guardado para persistir en payment_receipts.receipt_image_path.
     */
    public function storeReceipt(UploadedFile $file, string $tenantUuid, string $orderId): string
    {
        $receiptUuid = (string) Str::uuid();
        $relativeDirectory = "tenants/{$tenantUuid}/receipts/{$orderId}";
        $filename = "{$receiptUuid}.webp";
        $fullRelativePath = "{$relativeDirectory}/{$filename}";

        $imageResource = $this->createImageResource($file);

        if (!$imageResource) {
            throw new RuntimeException('No fue posible decodificar la imagen del comprobante bancario.');
        }

        // Crear búfer en memoria para la compresión WebP
        ob_start();
        $success = imagewebp($imageResource, null, self::QUALITY_WEBP);
        $webpBuffer = ob_get_clean();
        imagedestroy($imageResource);

        if (!$success || $webpBuffer === false) {
            throw new RuntimeException('Falla en la compresión WebP del comprobante bancario.');
        }

        // Persistir en el disco local privado (storage/app)
        Storage::disk('local')->put($fullRelativePath, $webpBuffer);

        return $fullRelativePath;
    }

    /**
     * Crea un recurso GD a partir del archivo temporal según su tipo MIME.
     *
     * @param UploadedFile $file
     * @return \GdImage|resource|false
     */
    private function createImageResource(UploadedFile $file)
    {
        $mime = $file->getMimeType();
        $path = $file->getRealPath();

        return match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png'  => $this->createFromPngPreservingAlpha($path),
            'image/webp' => imagecreatefromwebp($path),
            default      => false,
        };
    }

    /**
     * Procesa imágenes PNG preservando la transparencia antes de convertir a WebP.
     *
     * @param string $path
     * @return \GdImage|false
     */
    private function createFromPngPreservingAlpha(string $path)
    {
        $image = imagecreatefrompng($path);
        if ($image !== false) {
            imagepalettetotruecolor($image);
            imagealphablending($image, true);
            imagesavealpha($image, true);
        }
        return $image;
    }
}