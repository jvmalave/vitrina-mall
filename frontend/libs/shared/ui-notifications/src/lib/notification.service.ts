import { Injectable } from '@angular/core';
import Swal, { SweetAlertResult } from 'sweetalert2';

@Injectable({
  providedIn: 'root'
})
export class NotificationService {
  private readonly defaultConfirmColor = '#1E3A8A'; // Color corporativo primario por defecto
  private readonly defaultCancelColor = '#6B7280';
  private readonly dangerConfirmColor = '#EF4444';

  /**
   * Despliega una alerta modal de confirmación con diseño estilizado SweetAlert2.
   *
   * @param title Título principal de la alerta.
   * @param text Texto descriptivo del diálogo.
   * @param confirmButtonText Etiqueta del botón de confirmación.
   * @param cancelButtonText Etiqueta del botón de cancelación.
   * @param isDanger Determina si la acción es destructiva para aplicar color rojo de alerta.
   */
  confirm(
    title: string,
    text: string,
    confirmButtonText: string = 'Confirmar',
    cancelButtonText: string = 'Cancelar',
    isDanger: boolean = false
  ): Promise<SweetAlertResult> {
    return Swal.fire({
      title,
      text,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText,
      cancelButtonText,
      confirmButtonColor: isDanger ? this.dangerConfirmColor : this.defaultConfirmColor,
      cancelButtonColor: this.defaultCancelColor,
      reverseButtons: true,
      customClass: {
        popup: 'rounded-4 shadow',
        confirmButton: 'btn px-4',
        cancelButton: 'btn px-4'
      }
    });
  }

  /**
   * Despliega una notificación flotante (Toast) no intrusiva en la esquina superior derecha.
   *
   * @param title Mensaje conciso a mostrar.
   * @param icon Tipo de icono (success, info, warning, error).
   */
  toast(title: string, icon: 'success' | 'info' | 'warning' | 'error' = 'success'): Promise<SweetAlertResult> {
    const Toast = Swal.mixin({
      toast: true,
      position: 'top-end',
      showConfirmButton: false,
      timer: 2500,
      timerProgressBar: true,
      didOpen: (toast) => {
        toast.addEventListener('mouseenter', Swal.stopTimer);
        toast.addEventListener('mouseleave', Swal.resumeTimer);
      }
    });

    return Toast.fire({
      icon,
      title
    });
  }

  /**
   * Despliega una alerta modal de éxito.
   */
  success(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'success',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow'
      }
    });
  }

  warning(title: string, text: string): Promise<SweetAlertResult> {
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
   * Despliega una alerta modal de error o restricción.
   */
  error(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'error',
      title,
      text,
      confirmButtonColor: this.dangerConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow'
      }
    });
  }

  info(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'info',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      customClass: {
        popup: 'rounded-4 shadow'
      }
    });
  }
}