import { TenantCommunicationsSettings } from './tenant-settings.model';

export type AdminProductQuestionStatus = 'pending' | 'answered' | 'hidden';

export interface AdminProductQuestionItem {
  id: string;
  product_id: string;
  product: {
    id: string;
    name: string;
    slug: string;
  } | null;
  customer_display_name: string;
  customer_email: string | null;
  customer_phone: string | null;
  question_text: string;
  answer_text: string | null;
  answered_by: string | null;
  answered_at: string | null;
  response_time_seconds: number | null;
  status: AdminProductQuestionStatus;
  is_pinned: boolean;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminProductQuestionCounts {
  pending: number;
  answered: number;
  hidden: number;
  total: number;
}

export interface AdminProductQuestionSla {
  answered_count: number;
  min_answers_required: number;
  show_badge: boolean;
  average_seconds: number | null;
  label: string | null;
}

export interface AdminProductQuestionsResponse {
  status: string;
  data: AdminProductQuestionItem[];
  counts: AdminProductQuestionCounts;
  sla: AdminProductQuestionSla;
  communications: TenantCommunicationsSettings;
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface AdminProductQuestionActionResponse {
  status: string;
  message: string;
  data?: AdminProductQuestionItem;
}

export interface AdminPendingQuestionsCountResponse {
  status: string;
  data: {
    pending_count: number;
  };
}
