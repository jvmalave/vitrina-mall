import {
  ChangeDetectionStrategy,
  Component,
  inject,
  OnInit,
  signal,
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import Swal from 'sweetalert2';
import { NotificationService } from '../../core/services/notification.service';
import { OrderAdminService } from '../../core/services/order-admin.service';
import { OrderAdmin } from '../../core/models/order-admin.model';

@Component({
  selector: 'app-orders-admin',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './orders-admin.component.html',
  styleUrls: ['./orders-admin.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OrdersAdminComponent implements OnInit {
  public readonly orderService = inject(OrderAdminService);
  private readonly notification = inject(NotificationService);

  public readonly filterStatus = signal<string>('');
  public readonly previewReceiptUrl = signal<string | null>(null);
  public readonly loadingReceipt = signal<boolean>(false);

  public readonly selectedOrderDetail = signal<OrderAdmin | null>(null);
  public readonly loadingDetail = signal<boolean>(false);

  ngOnInit(): void {
    this.loadOrders();
  }

  public loadOrders(): void {
    this.orderService.fetchOrders(this.filterStatus()).subscribe({
      error: () => {
        this.notification.error('Error', 'No fue posible sincronizar el listado de pedidos.');
      },
    });
  }

  public onFilterChange(status: string): void {
    this.filterStatus.set(status);
    this.loadOrders();
  }

  /**
   * Abre inmediatamente el modal de detalle con la orden local y enriquece los ítems en segundo plano.
   */
  public openOrderDetail(order: OrderAdmin): void {
    this.selectedOrderDetail.set({
      ...order,
      items: order.items || [],
    });

    this.orderService.getOrderDetail(order.id).subscribe({
      next: (res) => {
        if (res?.data) {
          this.selectedOrderDetail.set(res.data);
        }
      },
      error: () => {
        // Mantiene la orden local si falla la llamada
      },
    });
  }

  public closeOrderDetail(): void {
    this.selectedOrderDetail.set(null);
  }

  /**
   * Carga el comprobante en memoria como un Blob autenticado y abre el visor de imagen.
   */
  public openReceiptModal(url: string | undefined): void {
    if (!url) return;

    this.loadingReceipt.set(true);
    this.orderService.getReceiptBlob(url).subscribe({
      next: (blob: Blob) => {
        const objectUrl = URL.createObjectURL(blob);
        this.previewReceiptUrl.set(objectUrl);
        this.loadingReceipt.set(false);
      },
      error: () => {
        this.loadingReceipt.set(false);
        this.notification.error('Error de Acceso', 'No fue posible cargar el comprobante bancario protegido.');
      },
    });
  }

  public closeReceiptModal(): void {
    const currentUrl = this.previewReceiptUrl();
    if (currentUrl && currentUrl.startsWith('blob:')) {
      URL.revokeObjectURL(currentUrl);
    }
    this.previewReceiptUrl.set(null);
  }

  public readonly processingOrderId = signal<string | null>(null);

  public formatNotificationChannel(channel: string): string {
    const c = (channel || '').toLowerCase();
    if (c === 'email') return 'Correo + Factura PDF';
    if (c === 'email_credit_approved') return 'Correo (Crédito Aprobado)';
    if (c === 'email_credit_granted') return 'Correo (Comprobante Crédito)';
    if (c === 'email_credit_rejected') return 'Correo (Crédito Rechazado)';
    if (c.startsWith('email')) return 'Correo Electrónico';
    if (c === 'whatsapp_credit_approved') return 'WhatsApp (Enlace Aprobación)';
    if (c === 'whatsapp_credit_granted') return 'WhatsApp (Comprobante Crédito)';
    if (c === 'whatsapp_credit_rejected') return 'WhatsApp (Crédito Rechazado)';
    if (c.startsWith('whatsapp')) return 'WhatsApp Cloud API';
    return channel || 'Notificación';
  }

  public onApprovePayment(order: OrderAdmin): void {
    this.notification
      .confirm(
        `¿Aprobar Pago de Orden #${order.order_number || order.id}?`,
        order.status === 'down_payment_pending_verification' ? 'Se verificará la inicial bancaria, el pedido pasará a CRÉDITO ACTIVO, se cargará el saldo financiado al cliente y se deducirá el inventario.' : 'Se verificará el comprobante bancario, el pedido pasará a PAGADO y se deducirá automáticamente el inventario físico en bodega.',
        'Sí, aprobar y liquidar',
        false
      )
      .then((result) => {
        if (result.isConfirmed) {
          this.processingOrderId.set(String(order.id));
          const isDownPayment = order.status === 'down_payment_pending_verification';
          this.notification.loading(
            isDownPayment ? 'Verificando inicial...' : 'Verificando comprobante...',
            isDownPayment
              ? 'Activando el crédito, cargando el saldo al cliente y enviando notificaciones...'
              : 'Liquidando la orden, descontando inventario y enviando comprobantes...'
          );

          this.orderService.verifyPayment(order.id, 'approve').subscribe({
            next: (res) => {
              this.processingOrderId.set(null);
              this.notification.close();
              const orderLabel = order.order_number || order.id;
              this.notification.toast(
                res.message || `La orden #${orderLabel} ha sido liquidada con éxito.`,
                'success'
              );
              this.loadOrders();
            },
            error: (err) => {
              this.processingOrderId.set(null);
              this.notification.close();
              const errorMsg = err?.error?.message || 'Error al aprobar el pago de la orden.';
              this.notification.error('Error de Liquidación', errorMsg);
            },
          });
        }
      });
  }

  public onRejectPayment(order: OrderAdmin): void {
    Swal.fire({
      title: `¿Rechazar Orden #${order.id}?`,
      text: 'Indique el motivo por el cual no se valida el comprobante de pago.',
      input: 'text',
      inputPlaceholder: 'Ej: Referencia no coincide con el estado de cuenta bancario',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Rechazar Pedido',
      cancelButtonText: 'Cancelar',
      reverseButtons: true,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-danger px-4 me-2',
        cancelButton: 'btn btn-secondary px-4 me-2',
      },
      buttonsStyling: false,
      inputValidator: (value) => {
        if (!value || !value.trim()) {
          return 'Debe ingresar una observación para rechazar el pago.';
        }
        return null;
      },
    }).then((result) => {
      if (result.isConfirmed && result.value) {
        this.orderService.verifyPayment(order.id, 'reject', result.value).subscribe({
          next: () => {
            this.notification.toast(`La orden #${order.id} ha sido rechazada.`, 'success');
            this.loadOrders();
          },
          error: (err) => {
            const errorMsg = err?.error?.message || 'No se pudo rechazar la orden.';
            this.notification.error('Error', errorMsg);
          },
        });
      }
    });
  }
}