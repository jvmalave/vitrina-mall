import { Injectable } from '@angular/core';
import Swal, { SweetAlertResult, SweetAlertOptions } from 'sweetalert2';

/**
 * Servicio Centralizado de Notificaciones Institucionales (SweetAlert2)
 * Homologado con tenant-admin para cumplir SRP y DRY en apps/superadmin-portal.
 */
@Injectable({
  providedIn: 'root',
})
export class NotificationService {
  private readonly defaultConfirmColor = '#0f172a';
  private readonly successConfirmColor = '#10b981';
  private readonly dangerConfirmColor = '#ef4444';
  private readonly defaultCancelColor = '#64748b';

  /**
   * Despliega una alerta modal de éxito institucional.
   */
  public success(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'success',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-primary px-4',
      },
      buttonsStyling: false,
    });
  }

  /**
   * Despliega una alerta modal de éxito con resumen técnico en HTML (ej. alta de esquema tenant_{uuid}).
   */
  public successHtml(title: string, html: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'success',
      title,
      html,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-primary px-4',
      },
      buttonsStyling: false,
    });
  }

  /**
   * Despliega una alerta modal de error o restricción.
   */
  public error(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'error',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-dark px-4',
      },
      buttonsStyling: false,
    });
  }

  /**
   * Despliega una alerta modal de advertencia.
   */
  public warning(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'warning',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-primary px-4',
      },
      buttonsStyling: false,
    });
  }

  /**
   * Diálogo modal de confirmación con acciones reversibles o advertencias.
   * Admite texto plano o contenido HTML formateado sin romper llamadas previas.
   */
  public confirm(
    title: string,
    text: string,
    confirmText = 'Sí, continuar',
    isDanger = false,
    html?: string
  ): Promise<SweetAlertResult> {
    const options: SweetAlertOptions = {
      icon: isDanger ? 'warning' : 'question',
      title,
      showCancelButton: true,
      confirmButtonText: confirmText,
      cancelButtonText: 'Cancelar',
      reverseButtons: true,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: isDanger
          ? 'btn btn-danger px-4 me-2'
          : 'btn btn-success px-4 me-2 text-white',
        cancelButton: 'btn btn-secondary px-4 me-2',
      },
      buttonsStyling: false,
    };

    if (html) {
      options.html = html;
    } else {
      options.text = text;
    }

    return Swal.fire(options);
  }

  /**
   * Diálogo interactivo para solicitar un texto de observación o motivo (ej. suspensión de tienda).
   */
  public prompt(
    title: string,
    text: string,
    placeholder = 'Ingrese una observación...',
    confirmText = 'Confirmar',
    cancelText = 'Cancelar'
  ): Promise<SweetAlertResult<string>> {
    return Swal.fire({
      title,
      text,
      icon: 'warning',
      input: 'text',
      inputPlaceholder: placeholder,
      showCancelButton: true,
      confirmButtonText: confirmText,
      cancelButtonText: cancelText,
      confirmButtonColor: this.dangerConfirmColor,
      cancelButtonColor: this.defaultCancelColor,
      reverseButtons: true,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-danger px-4 me-2',
        cancelButton: 'btn btn-secondary px-4 me-2',
      },
      buttonsStyling: true,
      inputValidator: (value) => {
        if (!value || !value.trim()) {
          return 'Debe ingresar un motivo para continuar.';
        }
        return null;
      },
    });
  }

  /**
   * Diálogo interactivo con selector desplegable (ej. selección de plan SaaS al reactivar tienda).
   */
  public selectPrompt(
    title: string,
    html: string,
    inputOptions: Record<string, string>,
    inputLabel = 'Seleccione una opción',
    confirmText = 'Confirmar'
  ): Promise<SweetAlertResult<string>> {
    const hasOptions = Object.keys(inputOptions).length > 0;
    return Swal.fire({
      title,
      html,
      icon: 'question',
      input: hasOptions ? 'select' : undefined,
      inputOptions: hasOptions ? inputOptions : undefined,
      inputLabel: hasOptions ? inputLabel : undefined,
      showCancelButton: true,
      confirmButtonText: confirmText,
      cancelButtonText: 'Cancelar',
      confirmButtonColor: this.successConfirmColor,
      cancelButtonColor: this.defaultCancelColor,
      reverseButtons: true,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn btn-success px-4 me-2 text-white',
        cancelButton: 'btn btn-secondary px-4 me-2',
      },
      buttonsStyling: false,
    });
  }

  /**
   * Notificación flotante de confirmación (Toast no intrusivo).
   */
  public toast(
    title: string,
    icon: 'success' | 'info' | 'warning' | 'error' = 'success'
  ): void {
    const Toast = Swal.mixin({
      toast: true,
      position: 'top-end',
      showConfirmButton: false,
      timer: 3000,
      timerProgressBar: true,
    });

    Toast.fire({
      icon,
      title,
    });
  }
}
