import { Injectable, inject, signal, computed, PLATFORM_ID } from '@angular/core';
import { isPlatformBrowser } from '@angular/common';
import { HttpClient, HttpHeaders } from '@angular/common/http';
import { firstValueFrom } from 'rxjs';
import { CartSummaryModel, AddCartItemPayload, ConsolidatedCartModel } from '../models/cart.model';

@Injectable({
  providedIn: 'root',
})
export class CartClientService {
  private readonly http = inject(HttpClient);
  private readonly platformId = inject(PLATFORM_ID);

  private readonly storageKey = 'cart_token';
  private readonly apiEndpoint = '/api/v1/cart';

  // Signals reactivos para el estado del carrito (US-E06-03 y US-E06-04)
  readonly cartSummary = signal<CartSummaryModel | null>(null);
  readonly isLoading = signal<boolean>(false);
  readonly stockWarnings = signal<readonly string[]>([]);

  // Computed signals reactivos en tiempo cero
  readonly totalItems = computed<number>(() => this.cartSummary()?.total_items ?? 0);
  readonly subtotal = computed<number>(() => this.cartSummary()?.subtotal ?? 0.0);
  readonly cartItems = computed(() => this.cartSummary()?.items ?? []);
  readonly hasWarnings = computed<boolean>(() => this.stockWarnings().length > 0);

  constructor() {
    if (isPlatformBrowser(this.platformId)) {
      this.loadCartSummary();
    }
  }

  /**
   * Obtiene el token de sesión anónima actual o genera un nuevo UUIDv4 canónico
   * con soporte para contextos seguros e inseguros (HTTP en dominios locales).
   */
  getOrCreateCartToken(): string {
    if (!isPlatformBrowser(this.platformId)) {
      return '';
    }

    let token = localStorage.getItem(this.storageKey);
    if (!token) {
      token = this.generateUuidV4();
      localStorage.setItem(this.storageKey, token);
    }
    return token;
  }

  /**
   * Generador de UUIDv4 compatible con navegadores en HTTP y HTTPS.
   */
  private generateUuidV4(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID();
    }

    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
      return (([1e7] as unknown as string) + -1e3 + -4e3 + -8e3 + -1e11).replace(
        /[018]/g,
        (c: string) =>
          (
            Number(c) ^
            (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(c) / 4)))
          ).toString(16)
      );
    }

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = (Math.random() * 16) | 0;
      const v = c === 'x' ? r : (r & 0x3) | 0x8;
      return v.toString(16);
    });
  }

  /**
   * Construye las cabeceras HTTP inyectando X-Cart-Session de forma determinista.
   */
  private getHeaders(): HttpHeaders {
    return new HttpHeaders({
      'Content-Type': 'application/json',
      'X-Cart-Session': this.getOrCreateCartToken(),
    });
  }

  /**
   * Carga el estado consolidado del carrito desde Redis o la sesión activa.
   */
  async loadCartSummary(): Promise<CartSummaryModel | null> {
    this.isLoading.set(true);
    try {
      const response = await firstValueFrom(
        this.http.get<{ data: CartSummaryModel }>(this.apiEndpoint, {
          headers: this.getHeaders(),
        })
      );
      this.cartSummary.set(response.data);
      return response.data;
    } catch {
      return null;
    } finally {
      this.isLoading.set(false);
    }
  }

  /**
   * Añade una variante al carrito volátil verificando previamente existencias (RN-E06-03.2).
   */
  async addItem(variantId: number, quantity = 1): Promise<boolean> {
    this.isLoading.set(true);
    const payload: AddCartItemPayload = { variant_id: variantId, quantity };

    try {
      const response = await firstValueFrom(
        this.http.post<{ message: string; data: CartSummaryModel }>(
          `${this.apiEndpoint}/items`,
          payload,
          { headers: this.getHeaders() }
        )
      );

      this.cartSummary.set(response.data);
      return true;
    } catch (error) {
      console.error('[CartClientService] Error capturado en addItem:', error);
      return false;
    } finally {
      this.isLoading.set(false);
    }
  }
  /**
   * Actualiza la cantidad exacta de una variante en el carrito validando existencias.
   */
  async updateItemQuantity(variantId: number, quantity: number): Promise<boolean> {
    this.isLoading.set(true);
    try {
      const response = await firstValueFrom(
        this.http.patch<{ message: string; data: CartSummaryModel }>(
          `${this.apiEndpoint}/items/${variantId}`,
          { quantity },
          { headers: this.getHeaders() }
        )
      );

      this.cartSummary.set(response.data);
      return true;
    } catch (error) {
      throw error;
    } finally {
      this.isLoading.set(false);
    }
  }

  /**
   * Elimina un ítem específico del carrito volátil o persistente.
   */
  async removeItem(variantId: number): Promise<boolean> {
    this.isLoading.set(true);
    try {
      const response = await firstValueFrom(
        this.http.delete<{ message: string; data: CartSummaryModel }>(
          `${this.apiEndpoint}/items/${variantId}`,
          { headers: this.getHeaders() }
        )
      );

      this.cartSummary.set(response.data);
      return true;
    } catch {
      return false;
    } finally {
      this.isLoading.set(false);
    }
  }

  /**
   * Vacía completamente el carrito en memoria liberando la clave de Redis.
   */
  async clearCart(): Promise<boolean> {
    this.isLoading.set(true);
    try {
      await firstValueFrom(
        this.http.delete(`${this.apiEndpoint}`, {
          headers: this.getHeaders(),
        })
      );

      this.cartSummary.set({
        cart_token: this.getOrCreateCartToken(),
        total_items: 0,
        subtotal: 0.0,
        items: [],
        ttl_remaining_seconds: 0,
      });
      return true;
    } catch {
      return false;
    } finally {
      this.isLoading.set(false);
    }
  }

  /**
   * Fusión Post-Autenticación (CU-E06-04 / RN-E06-04.1):
   * Descarta el token anónimo de localStorage y asume el carrito consolidado de PostgreSQL.
   */
  handlePostLoginCart(consolidatedCart: ConsolidatedCartModel): void {
    // Evitar sobrescribir un carrito activo si el merge devolvió vacío
    const currentItems = this.cartSummary()?.items ?? [];
    const incomingItems = consolidatedCart?.items ?? [];
    if (incomingItems.length === 0 && currentItems.length > 0) {
      return;
    }
    if (isPlatformBrowser(this.platformId)) {
      localStorage.removeItem(this.storageKey);
    }

    // Actualiza los Signals de estado con el carrito persistente
    this.cartSummary.set({
      cart_token: '',
      total_items: consolidatedCart.total_items,
      subtotal: consolidatedCart.subtotal,
      items: consolidatedCart.items,
      ttl_remaining_seconds: 0,
    });

    // Registra las advertencias de stock para retroalimentación visual
    this.stockWarnings.set(consolidatedCart.stock_warnings ?? []);
  }

  /**
   * Limpia las advertencias tras ser visualizadas por el usuario.
   */
  dismissWarnings(): void {
    this.stockWarnings.set([]);
  }
}