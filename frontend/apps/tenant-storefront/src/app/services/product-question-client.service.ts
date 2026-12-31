import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import {
  CreateProductQuestionResponse,
  CustomerAuthSessionResponse,
  ProductQuestionsListResponse,
} from '../models/product-question.model';

/**
 * Cliente HTTP del Storefront para Preguntas y Respuestas Públicas (Etapa 1).
 * Por qué: encapsula las llamadas del dominio Q&A asegurando envío de cookie HttpOnly
 * `vitrina_customer_jwt` (withCredentials: true) sin acoplar HttpClient a los componentes.
 */
@Injectable({
  providedIn: 'root',
})
export class ProductQuestionClientService {
  private readonly http = inject(HttpClient);

  public getQuestions(
    productIdOrSlug: string,
    page = 1,
    perPage = 15
  ): Observable<ProductQuestionsListResponse> {
    const params = new HttpParams()
      .set('page', String(page))
      .set('per_page', String(perPage));

    return this.http.get<ProductQuestionsListResponse>(
      `/api/v1/products/${encodeURIComponent(productIdOrSlug)}/questions`,
      { params, withCredentials: true }
    );
  }

  public createQuestion(
    productIdOrSlug: string,
    questionText: string
  ): Observable<CreateProductQuestionResponse> {
    return this.http.post<CreateProductQuestionResponse>(
      `/api/v1/products/${encodeURIComponent(productIdOrSlug)}/questions`,
      { question_text: questionText },
      { withCredentials: true }
    );
  }

  public checkCustomerSession(): Observable<CustomerAuthSessionResponse> {
    return this.http.get<CustomerAuthSessionResponse>('/api/v1/auth/me', {
      withCredentials: true,
    });
  }
}
