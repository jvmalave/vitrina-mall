import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import {
  Category,
  Attribute,
  CreateCategoryPayload,
  UpdateCategoryPayload,
  CreateAttributePayload,
  UpdateAttributePayload,
  ApiResponse,
} from '../models/catalog.model';

@Injectable({
  providedIn: 'root',
})
export class CategoryAttributeService {
  private readonly http = inject(HttpClient);
  private readonly apiBase = '/api/v1';

  // Estado reactivo administrado mediante Angular Signals
  readonly categoriesSignal = signal<Category[]>([]);
  readonly attributesSignal = signal<Attribute[]>([]);
  readonly loadingSignal = signal<boolean>(false);

  // ================= CATEGORÍAS =================

  /**
   * Carga el árbol de categorías del esquema transaccional del comercio
   */
  loadCategories(): Observable<ApiResponse<Category[]>> {
    this.loadingSignal.set(true);
    return this.http.get<ApiResponse<Category[]>>(`${this.apiBase}/categories`).pipe(
      tap({
        next: (response) => {
          this.categoriesSignal.set(response.data);
          this.loadingSignal.set(false);
        },
        error: () => this.loadingSignal.set(false),
      })
    );
  }

  /**
   * Registra una categoría multinivel con resolución jerárquica de slug
   */
  createCategory(payload: CreateCategoryPayload): Observable<ApiResponse<Category>> {
    return this.http.post<ApiResponse<Category>>(`${this.apiBase}/categories`, payload).pipe(
      tap((response) => {
        this.categoriesSignal.update((current) => [...current, response.data]);
      })
    );
  }

  /**
   * Actualiza una categoría existente y recarga el árbol jerárquico
   */
  updateCategory(id: number, payload: UpdateCategoryPayload): Observable<ApiResponse<Category>> {
    return this.http.put<ApiResponse<Category>>(`${this.apiBase}/categories/${id}`, payload).pipe(
      tap(() => {
        // Recarga el árbol completo para recomputar recursión y jerarquía de slugs
        this.loadCategories().subscribe();
      })
    );
  }

  /**
   * Elimina una categoría verificando que no posea subcategorías asociadas
   */
  deleteCategory(id: number): Observable<ApiResponse<{ message: string }>> {
    return this.http.delete<ApiResponse<{ message: string }>>(`${this.apiBase}/categories/${id}`).pipe(
      tap(() => {
        this.categoriesSignal.update((current) => this.removeCategoryFromTree(current, id));
      })
    );
  }

  // ================= ATRIBUTOS =================

  /**
   * Carga el diccionario de atributos globales con sus valores asociados
   */
  loadAttributes(): Observable<ApiResponse<Attribute[]>> {
    this.loadingSignal.set(true);
    return this.http.get<ApiResponse<Attribute[]>>(`${this.apiBase}/attributes`).pipe(
      tap({
        next: (response) => {
          this.attributesSignal.set(response.data);
          this.loadingSignal.set(false);
        },
        error: () => this.loadingSignal.set(false),
      })
    );
  }

  /**
   * Registra atómicamente un atributo con su conjunto de valores permitidos
   */
  createAttribute(payload: CreateAttributePayload): Observable<ApiResponse<Attribute>> {
    return this.http.post<ApiResponse<Attribute>>(`${this.apiBase}/attributes`, payload).pipe(
      tap((response) => {
        this.attributesSignal.update((current) => [...current, response.data]);
      })
    );
  }

  /**
   * Actualiza el nombre del atributo e incorpora nuevos valores dinámicos
   */
  updateAttribute(id: number, payload: UpdateAttributePayload): Observable<ApiResponse<Attribute>> {
    return this.http.put<ApiResponse<Attribute>>(`${this.apiBase}/attributes/${id}`, payload).pipe(
      tap((response) => {
        this.attributesSignal.update((current) =>
          current.map((attr) => (attr.id === id ? response.data : attr))
        );
      })
    );
  }

  /**
   * Elimina un atributo verificando la salvaguarda de inventario activo (RN-E04-01.2)
   */
  deleteAttribute(id: number): Observable<void> {
    return this.http.delete<void>(`${this.apiBase}/attributes/${id}`).pipe(
      tap(() => {
        this.attributesSignal.update((current) => current.filter((attr) => attr.id !== id));
      })
    );
  }

  /**
   * Utilidad pura para remover nodos anidados en árboles de categorías
   */
  private removeCategoryFromTree(nodes: Category[], id: number): Category[] {
    return nodes
      .filter((node) => node.id !== id)
      .map((node) => {
        if (node.children && node.children.length > 0) {
          return {
            ...node,
            children: this.removeCategoryFromTree(node.children, id),
          };
        }
        return node;
      });
  }
}