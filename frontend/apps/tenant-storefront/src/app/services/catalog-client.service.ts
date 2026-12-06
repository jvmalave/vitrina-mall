import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, map } from 'rxjs';
import { ProductAggregate } from '../models/product-aggregate.model';

export interface ProductListResponse {
  success?: boolean;
  data: ProductAggregate[];
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

@Injectable({
  providedIn: 'root',
})
export class CatalogClientService {
  private readonly http = inject(HttpClient);
  // Endpoint canónico del catálogo del Storefront
  private readonly apiEndpoint = '/api/v1/products';

  /**
   * Obtiene la colección paginada de productos del catálogo del tenant.
   * El TenantResolverMiddleware fija automáticamente el search_path en PostgreSQL.
   */
  public getProducts(page: number = 1, perPage: number = 12): Observable<ProductListResponse> {
    const params = new HttpParams()
      .set('page', page.toString())
      .set('per_page', perPage.toString());

    return this.http.get<ProductListResponse>(this.apiEndpoint, { params });
  }

  /**
   * Obtiene la ficha técnica completa de un producto por su slug o ID.
   * Desempaqueta automáticamente la envoltura { data: ProductAggregate } entregando el agregado directo.
   */
  public getProductBySlug(slug: string): Observable<ProductAggregate> {
    return this.http.get<any>(`${this.apiEndpoint}/${slug}`).pipe(
      map((response) => (response?.data ? response.data : response) as ProductAggregate)
    );
  }
}