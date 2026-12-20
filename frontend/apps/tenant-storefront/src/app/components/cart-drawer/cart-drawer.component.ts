import { Component, computed, inject, output, input, signal } from '@angular/core';
import { TenantConfigService } from '../../services/tenant-config.service';
import { CommonModule } from '@angular/common';
import { CartClientService } from '../../services/cart-client.service';
import { CartItemModel } from '../../models/cart.model';
import { NotificationService } from '@vitrina-mall/ui-notifications';

@Component({
  selector: 'app-cart-drawer',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './cart-drawer.component.html',
  styleUrls: ['./cart-drawer.component.scss']
})
export class CartDrawerComponent {
  readonly isOpen = input<boolean>(false);
  readonly close = output<void>();
  readonly proceedToCheckout = output<void>();

  protected readonly cartService = inject(CartClientService);
  protected readonly notification = inject(NotificationService);
  protected readonly tenantConfig = inject(TenantConfigService, { optional: true });
  protected readonly pricesIncludeTax = computed<boolean>(() => this.tenantConfig?.pricesIncludeTax() ?? true);

  protected readonly cartSummary = this.cartService.cartSummary;
  protected readonly totalItems = this.cartService.totalItems;
  protected readonly subtotal = this.cartService.subtotal;
  protected readonly cartItems = this.cartService.cartItems;
  protected readonly isLoading = this.cartService.isLoading;

  // Signal para feedback visual de acción de eliminación por ítem
  readonly removingVariantId = signal<number | null>(null);
  readonly updatingVariantId = signal<number | null>(null);

  onClose(): void {
    this.close.emit();
  }

  onCheckout(): void {
    this.proceedToCheckout.emit();
  }

  async onUpdateQuantity(item: CartItemModel, delta: number): Promise<void> {
    const nextQty = item.quantity + delta;
    if (nextQty <= 0) {
      await this.onRemoveItem(item.variant_id);
      return;
    }

    this.updatingVariantId.set(item.variant_id);
    try {
      await this.cartService.updateItemQuantity(item.variant_id, nextQty);
    } catch (err: any) {
      const msg = err?.error?.error || err?.error?.message || 'No hay suficiente stock disponible para esa cantidad.';
      this.notification.error('Stock insuficiente', msg);
    } finally {
      this.updatingVariantId.set(null);
    }
  }

  async onRemoveItem(variantId: number): Promise<void> {
    this.removingVariantId.set(variantId);
    try {
      await this.cartService.removeItem(variantId);
      this.notification.toast('Producto eliminado del carrito', 'info');
    } catch (error) {
      this.notification.error('Error', 'No se pudo eliminar el producto del carrito.');
    } finally {
      this.removingVariantId.set(null);
    }
  }

  async onClearCart(): Promise<void> {
    const result = await this.notification.confirm(
      '¿Vaciar carrito?',
      'Esta acción eliminará todos los artículos seleccionados de tu carrito.',
      'Sí, vaciar',
      'Cancelar',
      true
    );

    if (result.isConfirmed) {
      try {
        await this.cartService.clearCart();
        this.notification.toast('Carrito vaciado exitosamente', 'success');
      } catch (error) {
        this.notification.error('Error', 'Ocurrió un error al intentar vaciar el carrito.');
      }
    }
  }

  getItemAttributes(item: CartItemModel): string {
    if (!item.attributes || Object.keys(item.attributes).length === 0) {
      return '';
    }
    return Object.entries(item.attributes)
      .map(([k, v]) => `${k}: ${v}`)
      .join(' | ');
  }
}