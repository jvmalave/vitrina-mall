import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';

export type AiReplyTone = 'friendly' | 'direct' | 'persuasive';

export interface AdminAiCreditsSnapshot {
  tenant_uuid: string;
  period: string;
  provider: string;
  monthly_quota: number;
  quota_source: string;
  plan_name: string;
  plan_level: number | null;
  plan_quota: number;
  used_credits: number;
  remaining_credits: number;
  cost_per_action: number;
}

export interface AdminAiAssistantStatus {
  allowed_by_plan: boolean;
  enabled: boolean;
  available: boolean;
  credits: AdminAiCreditsSnapshot;
}

export interface AdminAiSuggestionPayload {
  channel: 'public_qa' | 'private_chat';
  target_id: string;
  provider: string;
  suggestion: {
    suggested_reply: string;
    tone_applied: AiReplyTone;
    confidence_note: string;
  };
  credits: AdminAiCreditsSnapshot;
}

export interface AdminAiStatusResponse {
  status: string;
  data: AdminAiAssistantStatus;
}

export interface AdminAiSuggestResponse {
  status: string;
  data: AdminAiSuggestionPayload;
}

@Injectable({ providedIn: 'root' })
export class CommunicationsAiAdminService {
  private readonly http = inject(HttpClient);
  private readonly apiBase = '/api/v1/admin';

  private readonly _status = signal<AdminAiAssistantStatus | null>(null);
  public readonly status = this._status.asReadonly();

  public loadStatus(): Observable<AdminAiStatusResponse> {
    return this.http
      .get<AdminAiStatusResponse>(`${this.apiBase}/communications/ai-credits`, {
        withCredentials: true,
      })
      .pipe(
        tap((res) => {
          if (res?.data) {
            this._status.set(res.data);
          }
        })
      );
  }

  public suggestForQuestion(
    questionId: string,
    tone: AiReplyTone = 'friendly'
  ): Observable<AdminAiSuggestResponse> {
    return this.http
      .post<AdminAiSuggestResponse>(
        `${this.apiBase}/questions/${encodeURIComponent(questionId)}/ai-suggest`,
        { tone },
        { withCredentials: true }
      )
      .pipe(
        tap((res) => {
          if (res?.data?.credits) {
            this.patchCredits(res.data.credits);
          }
        })
      );
  }

  public suggestForConversation(
    conversationId: string,
    tone: AiReplyTone = 'friendly'
  ): Observable<AdminAiSuggestResponse> {
    return this.http
      .post<AdminAiSuggestResponse>(
        `${this.apiBase}/conversations/${encodeURIComponent(conversationId)}/ai-suggest`,
        { tone },
        { withCredentials: true }
      )
      .pipe(
        tap((res) => {
          if (res?.data?.credits) {
            this.patchCredits(res.data.credits);
          }
        })
      );
  }

  private patchCredits(credits: AdminAiCreditsSnapshot): void {
    const current = this._status();
    if (current) {
      this._status.set({ ...current, credits });
    }
  }
}
