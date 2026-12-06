<?php

declare(strict_types=1);

use App\Services\Commerce\SkuGeneratorService;

test('genera SKU híbrido jerárquico determinista con categoría y atributos', function () {
    $generator = new SkuGeneratorService();

    $sku = $generator->generate(
        categoryName: 'Calzados Deportivos',
        productId: '01a197ea-62a0-70d9-9c8c-7674c8dbba29',
        attributeValues: ['Azul', '42'],
        customEntropy: 'K9A'
    );

    expect($sku)->toBe('CAL-01A1-AZU42-K9A');
});

test('utiliza fallbacks deterministas ante ausencia de categoría y atributos', function () {
    $generator = new SkuGeneratorService();

    $sku = $generator->generate(
        categoryName: null,
        productId: 'fe2b8c11-1234-5678-90ab-cdef12345678',
        attributeValues: [],
        customEntropy: 'X3F'
    );

    expect($sku)->toBe('GEN-FE2B-UNI-X3F');
});

test('genera sufijo de entropía único ante múltiples ejecuciones inmediatas', function () {
    $generator = new SkuGeneratorService();
    $productId = '01a197ea-62a0-70d9-9c8c-7674c8dbba29';

    $sku1 = $generator->generate('Deportes', $productId, ['Rojo', 'M']);
    $sku2 = $generator->generate('Deportes', $productId, ['Rojo', 'M']);

    expect($sku1)->not->toBe($sku2)
        ->and(str_starts_with($sku1, 'DEP-01A1-ROJM-'))->toBeTrue()
        ->and(str_starts_with($sku2, 'DEP-01A1-ROJM-'))->toBeTrue();
});