import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

export interface AiCreditsStatus {
  tenant_uuid: string;
  period: string;
  provider: string;
  monthly_quota: number;
  used_credits: number;
  remaining_credits: number;
  cost_per_action: number;
}

export interface ProductCreativeCopyResult {
  suggested_title: string;
  description: string;
  whatsapp_copy: string;
  instagram_caption: string;
  seo_tags: string[];
  suggested_highlights: string[];
}

export interface BusinessAnalysisResult {
  answer: string;
  key_insights: string[];
  recommended_actions: Array<{
    title: string;
    action_type: string;
    detail: string;
  }>;
}

@Injectable({ providedIn: 'root' })
export class AiStudioClientService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/ai';

  getCreditsStatus(): Observable<{ status: string; data: AiCreditsStatus }> {
    return this.http.get<{ status: string; data: AiCreditsStatus }>(`${this.baseUrl}/credits-status`);
  }

  generateProductCopy(payload: {
    name: string;
    category_name?: string;
    attributes_summary?: string;
    price?: number;
    image_base64?: string;
    image_mime?: string;
    store_url?: string;
    product_url?: string;
    action_type?: string;
    discount_pct?: number;
    store_name?: string;
    flash_duration?: string;
  }): Observable<{
    status: string;
    message: string;
    data: { creative: ProductCreativeCopyResult; credits: AiCreditsStatus };
  }> {
    return this.http.post<{
      status: string;
      message: string;
      data: { creative: ProductCreativeCopyResult; credits: AiCreditsStatus };
    }>(`${this.baseUrl}/generate-product-copy`, payload);
  }

  analyzeBusiness(question: string): Observable<{
    status: string;
    data: {
      analysis: BusinessAnalysisResult;
      snapshot_summary: {
        sales_last_30d_usd: number;
        orders_last_30d_count: number;
        low_stock_count: number;
        accounts_payable_usd: number;
      };
      credits: AiCreditsStatus;
    };
  }> {
    return this.http.post<{
      status: string;
      data: {
        analysis: BusinessAnalysisResult;
        snapshot_summary: {
          sales_last_30d_usd: number;
          orders_last_30d_count: number;
          low_stock_count: number;
          accounts_payable_usd: number;
        };
        credits: AiCreditsStatus;
      };
    }>(`${this.baseUrl}/analyze-business`, { question });
  }
}
