export type ProductQuestionStatus = 'pending' | 'answered' | 'hidden';

export interface ProductQuestionItem {
  id: string;
  product_id: string;
  customer_display_name: string;
  question_text: string;
  answer_text: string | null;
  status: ProductQuestionStatus;
  is_pinned: boolean;
  is_mine: boolean;
  answered_at: string | null;
  created_at: string | null;
}

export interface ProductQuestionSla {
  answered_count: number;
  min_answers_required: number;
  show_badge: boolean;
  average_seconds: number | null;
  label: string | null;
}

export interface ProductQuestionCapabilities {
  public_qa_enabled: boolean;
  private_messaging_enabled: boolean;
}

export interface ProductQuestionsPaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface ProductQuestionsListResponse {
  status: string;
  data: {
    product: {
      id: string;
      name: string;
      slug: string;
    };
    capabilities: ProductQuestionCapabilities;
    sla: ProductQuestionSla;
    questions: ProductQuestionItem[];
    meta: ProductQuestionsPaginationMeta;
  };
}

export interface CreateProductQuestionResponse {
  status: string;
  message: string;
  data: ProductQuestionItem;
}

export interface CustomerAuthSessionResponse {
  authenticated: boolean;
  user: {
    id: string;
    name?: string;
    email: string;
    role: string;
  } | null;
}
