<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ImageOptimizationService
{
    private const QUALITY_WEBP = 85;
    private const STANDARD_MAX_DIM = 1200;
    private const THUMB_MAX_DIM = 300;

    /**
     * Procesa, redimensiona y almacena físicamente una imagen en formato WebP,
     * persistiendo el registro en product_images bajo el esquema activo del inquilino.
     *
     * @param UploadedFile $file Archivo binario validado.
     * @param string $tenantUuid Identificador UUID del inquilino.
     * @param string $productId UUIDv7 del producto maestro.
     * @param int|null $variantId Identificador opcional de la variante asociada.
     * @return ProductImage
     */
    public function processAndStore(
        UploadedFile $file,
        string $tenantUuid,
        string $productId,
        ?int $variantId = null
    ): ProductImage {
        // Validación de existencia de la ficha maestra del producto en el esquema activo
        Product::findOrFail($productId);

        // Generación de UUID único para el archivo físico (RN-E04-03.1)
        $imageUuid = (string) Str::uuid();
        $relativeDir = "tenants/{$tenantUuid}/products/{$productId}";
        $standardRelPath = "{$relativeDir}/{$imageUuid}.webp";
        $thumbRelPath = "{$relativeDir}/{$imageUuid}_thumb.webp";

        // Instanciación del recurso gráfico desde el archivo temporal
        $sourceImage = $this->createImageResource($file);

        // Generación de versiones estándar (1200x1200) y miniatura (300x300) (RN-E04-03.2)
        $standardResource = $this->resizeImage($sourceImage, self::STANDARD_MAX_DIM);
        $thumbResource = $this->resizeImage($sourceImage, self::THUMB_MAX_DIM);

        $standardBuffer = $this->encodeToWebpBuffer($standardResource);
        $thumbBuffer = $this->encodeToWebpBuffer($thumbResource);

        unset($standardResource, $thumbResource, $sourceImage);

        // Escritura en el disco público configurado
        $disk = Storage::disk('public');
        $disk->put($standardRelPath, $standardBuffer);
        $disk->put($thumbRelPath, $thumbBuffer);

        // Persistencia atómica en la tabla product_images del esquema tenant activo
        return DB::transaction(function () use ($productId, $variantId, $standardRelPath, $thumbRelPath) {
            $hasExistingImages = ProductImage::where('product_id', $productId)->exists();
            $isDefault = !$hasExistingImages;
            $maxSort = (int) ProductImage::where('product_id', $productId)->max('sort_order');

            return ProductImage::create([
                'product_id' => $productId,
                'variant_id' => $variantId,
                'image_path' => $standardRelPath,
                'thumbnail_path' => $thumbRelPath,
                'is_default' => $isDefault,
                'sort_order' => $maxSort + 1,
            ]);
        });
    }

    /**
     * Elimina los archivos físicos del disco y suprime el registro de la base de datos.
     *
     * @param string $productId UUID del producto.
     * @param int $imageId Identificador primario de la imagen.
     */
    public function deleteImage(string $productId, int $imageId): void
    {
        // Se valida existencia contextual del producto
        Product::findOrFail($productId);

        $image = ProductImage::where('product_id', $productId)->findOrFail($imageId);

        $disk = Storage::disk('public');
        if ($disk->exists($image->image_path)) {
            $disk->delete($image->image_path);
        }
        if ($disk->exists($image->thumbnail_path)) {
            $disk->delete($image->thumbnail_path);
        }

        $wasDefault = $image->is_default;

        $image->delete();

        // Si se eliminó la portada, reasignar a la siguiente imagen disponible
        if ($wasDefault) {
            $nextImage = ProductImage::where('product_id', $productId)
                ->orderBy('sort_order', 'asc')
                ->first();

            if ($nextImage) {
                $nextImage->update(['is_default' => true]);
            }
        }
    }

    private function createImageResource(UploadedFile $file): \GdImage
    {
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw new RuntimeException('No fue posible leer el archivo de imagen temporal.');
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            throw new RuntimeException('El archivo suministrado no contiene una estructura gráfica binaria válida.');
        }

        return $image;
    }

    private function resizeImage(\GdImage $source, int $maxDimension): \GdImage
    {
        $origWidth = imagesx($source);
        $origHeight = imagesy($source);

        if ($origWidth <= $maxDimension && $origHeight <= $maxDimension) {
            $targetWidth = $origWidth;
            $targetHeight = $origHeight;
        } elseif ($origWidth > $origHeight) {
            $targetWidth = $maxDimension;
            $targetHeight = (int) round(($origHeight / $origWidth) * $maxDimension);
        } else {
            $targetHeight = $maxDimension;
            $targetWidth = (int) round(($origWidth / $origHeight) * $maxDimension);
        }

        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        imagealphablending($target, false);
        imagesavealpha($target, true);

        imagecopyresampled(
            $target,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $origWidth,
            $origHeight
        );

        return $target;
    }

    private function encodeToWebpBuffer(\GdImage $resource): string
    {
        ob_start();
        imagewebp($resource, null, self::QUALITY_WEBP);
        $buffer = ob_get_clean();

        if ($buffer === false) {
            throw new RuntimeException('Falla en la compresión WebP del motor GD.');
        }

        return $buffer;
    }

    /**
     * Conmuta la imagen predeterminada (portada) de un producto de forma atómica.
     */
    public function setDefaultImage(string $productId, int $imageId): ProductImage
    {
        return DB::transaction(function () use ($productId, $imageId) {
            $targetImage = ProductImage::where('product_id', $productId)
                ->where('id', $imageId)
                ->first();

            if (!$targetImage) {
                throw new NotFoundHttpException('La fotografía especificada no pertenece al producto o no existe.');
            }

            // Desmarcar cualquier portada previa del producto
            ProductImage::where('product_id', $productId)->update(['is_default' => false]);

            // Asignar como portada principal la imagen indicada
            $targetImage->update(['is_default' => true]);

            return $targetImage;
        });
    }

    /**
     * Asocia o desasocia una fotografía existente a una variante específica del producto.
     */
    public function updateImageVariant(string $productId, int $imageId, ?int $variantId): ProductImage
    {
        $targetImage = ProductImage::where('product_id', $productId)
            ->where('id', $imageId)
            ->first();

        if (!$targetImage) {
            throw new NotFoundHttpException('La fotografía especificada no pertenece al producto o no existe.');
        }

        if ($variantId !== null) {
            $exists = DB::table('product_variants')
                ->where('id', $variantId)
                ->where('product_id', $productId)
                ->exists();

            if (!$exists) {
                throw new NotFoundHttpException('La variante especificada no pertenece a este producto.');
            }
        }

        $targetImage->update(['variant_id' => $variantId]);

        return $targetImage->fresh();
    }
}
