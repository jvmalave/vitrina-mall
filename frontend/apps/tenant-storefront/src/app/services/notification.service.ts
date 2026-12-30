import { Injectable } from '@angular/core';
import Swal, { SweetAlertResult } from 'sweetalert2';

@Injectable({
  providedIn: 'root',
})
export class NotificationService {
  private readonly defaultConfirmColor = '#0f172a';

  public success(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'success',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      confirmButtonText: 'Continuar',
      customClass: {
        popup: 'rounded-4 shadow',
      },
    });
  }

  public error(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'error',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      confirmButtonText: 'Entendido',
      customClass: {
        popup: 'rounded-4 shadow',
      },
    });
  }

  public warning(title: string, text: string): Promise<SweetAlertResult> {
    return Swal.fire({
      icon: 'warning',
      title,
      text,
      confirmButtonColor: this.defaultConfirmColor,
      confirmButtonText: 'Aceptar',
      customClass: {
        popup: 'rounded-4 shadow',
      },
    });
  }
}
