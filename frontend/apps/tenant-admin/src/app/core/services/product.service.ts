import { inject, Injectable } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import {
  ApiResponse,
  CreateProductPayload,
  ProductResponseDTO,
  ProductImageDTO,
} from '../models/catalog.model';

@Injectable({
  providedIn: 'root',
})
export class ProductService {
  private readonly http = inject(HttpClient);
  private readonly adminEndpoint = '/api/v1/admin/products';
  private readonly mediaEndpoint = '/api/v1/products';

  /**
   * Obtiene la lista paginada de productos dentro del esquema del comercio activo (Backoffice).
   */
  getProducts(page = 1, perPage = 15): Observable<ApiResponse<ProductResponseDTO[]>> {
    const params = new HttpParams()
      .set('page', page.toString())
      .set('per_page', perPage.toString());

    return this.http.get<ApiResponse<ProductResponseDTO[]>>(this.adminEndpoint, { params });
  }

  /**
   * Consulta el detalle exhaustivo de un producto maestro, sus variantes, categoría y atributos por ID.
   */
  getProductById(id: string): Observable<ApiResponse<ProductResponseDTO>> {
    return this.http.get<ApiResponse<ProductResponseDTO>>(`${this.adminEndpoint}/${id}`);
  }

  /**
   * Registra un nuevo producto maestro junto con su matriz de variantes combinatorias (CU-E04-02).
   */
  createProduct(payload: CreateProductPayload): Observable<ApiResponse<ProductResponseDTO>> {
    return this.http.post<ApiResponse<ProductResponseDTO>>(this.adminEndpoint, payload);
  }

  /**
   * Actualiza un producto maestro existente y sus variantes asociadas (CU-E04-02).
   */
  updateProduct(id: string, payload: Partial<CreateProductPayload>): Observable<ApiResponse<ProductResponseDTO>> {
    return this.http.put<ApiResponse<ProductResponseDTO>>(`${this.adminEndpoint}/${id}`, payload);
  }

  /**
   * Elimina un producto y sus variantes asociadas en el catálogo de la tienda.
   */
  deleteProduct(id: string): Observable<ApiResponse<null>> {
    return this.http.delete<ApiResponse<null>>(`${this.adminEndpoint}/${id}`);
  }

  /**
   * Sube una imagen binaria procesada y optimizada en WebP en el backend (US-E04-03).
   */
  uploadProductImage(
    productId: string,
    file: File,
    variantId?: number | null
  ): Observable<ApiResponse<ProductImageDTO>> {
    const formData = new FormData();
    formData.append('image', file);
    if (variantId !== undefined && variantId !== null) {
      formData.append('variant_id', variantId.toString());
    }

    return this.http.post<ApiResponse<ProductImageDTO>>(
      `${this.mediaEndpoint}/${productId}/images`,
      formData
    );
  }

  /**
   * Conmuta atómicamente la fotografía de portada de un producto.
   */
  setDefaultImage(productId: string, imageId: number): Observable<ApiResponse<{ image_id: number; is_default: boolean }>> {
    return this.http.patch<ApiResponse<{ image_id: number; is_default: boolean }>>(
      `${this.mediaEndpoint}/${productId}/images/${imageId}/default`,
      {}
    );
  }

  /**
   * Elimina una imagen del producto y libera el archivo físico WebP.
   */
  deleteProductImage(productId: string, imageId: number): Observable<ApiResponse<null>> {
    return this.http.delete<ApiResponse<null>>(
      `${this.mediaEndpoint}/${productId}/images/${imageId}`
    );
  }

  /**
   * Asocia o desasocia una imagen existente a una variante específica del producto.
   */
  updateImageVariant(
    productId: string,
    imageId: number,
    variantId: number | null
  ): Observable<ApiResponse<{ image_id: number; variant_id: number | null }>> {
    return this.http.patch<ApiResponse<{ image_id: number; variant_id: number | null }>>(
      `${this.mediaEndpoint}/${productId}/images/${imageId}/variant`,
      { variant_id: variantId }
    );
  }
}
