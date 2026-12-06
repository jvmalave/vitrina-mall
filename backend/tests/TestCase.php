<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

#[\AllowDynamicProperties]
abstract class TestCase extends BaseTestCase
{
    /**
     * Propiedades compartidas de infraestructura de pruebas multi-tenant.
     */
    public string $tenantUuid;
    public string $schemaName;
    public string $domain;
    public string $jwtSecret;
    public string $userUuid;
    public string $validToken;
    public array $headers;

    /**
     * Modelos de catálogo comúnmente utilizados en pruebas de Commerce.
     */
    public Category $category;
    public Attribute $colorAttr;
    public AttributeValue $valRojo;
    public AttributeValue $valAzul;
    public Attribute $sizeAttr;
    public AttributeValue $val42;
    public AttributeValue $val43;

    public string $productId;
    public Product $product;
}