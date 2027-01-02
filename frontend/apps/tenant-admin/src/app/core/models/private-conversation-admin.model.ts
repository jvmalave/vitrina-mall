import { TenantCommunicationsSettings } from './tenant-settings.model';

export type AdminConversationContextType = 'product' | 'order' | 'general';
export type AdminConversationStatus = 'open' | 'resolved' | 'archived';
export type AdminMessageSenderType = 'customer' | 'merchant' | 'system';
export type AdminQuickReplyScope = 'all' | 'public_qa' | 'private_chat';

export interface AdminConversationContextSnapshot {
  type?: AdminConversationContextType;
  title?: string;
  product_id?: string;
  slug?: string;
  base_price?: string;
  thumbnail_url?: string | null;
  order_id?: string;
  order_number?: string;
  status?: string;
  grand_total?: string;
  currency?: string;
}

export interface AdminPrivateConversationItem {
  id: string;
  context_type: AdminConversationContextType;
  product_id: string | null;
  order_id: string | null;
  context_snapshot: AdminConversationContextSnapshot;
  status: AdminConversationStatus;
  unread_merchant_count: number;
  unread_customer_count: number;
  unread_count: number;
  customer_display_name: string;
  customer_email: string | null;
  customer_phone: string | null;
  last_message_at: string | null;
  last_message_preview: string | null;
  last_sender_type: AdminMessageSenderType | null;
  closed_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminPrivateMessageItem {
  id: string;
  conversation_id: string;
  sender_type: AdminMessageSenderType;
  sender_display_name: string;
  body: string | null;
  has_attachment: boolean;
  attachment_url: string | null;
  attachment_mime: string | null;
  attachment_size_bytes: number | null;
  is_ai_assisted: boolean;
  read_at: string | null;
  created_at: string | null;
}

export interface AdminPrivateConversationCounts {
  open: number;
  unread: number;
  resolved: number;
  archived: number;
  total: number;
}

export interface AdminPrivateConversationsResponse {
  status: string;
  data: AdminPrivateConversationItem[];
  counts: AdminPrivateConversationCounts;
  communications: TenantCommunicationsSettings;
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface AdminUnreadSummary {
  pending_questions_count: number;
  unread_conversations_count: number;
  unread_messages_count: number;
  total_attention_count: number;
}

export interface AdminUnreadSummaryResponse {
  status: string;
  data: AdminUnreadSummary;
}

export interface AdminThreadMessagesResponse {
  status: string;
  data: {
    conversation: AdminPrivateConversationItem;
    messages: AdminPrivateMessageItem[];
  };
}

export interface AdminSendPrivateMessageResponse {
  status: string;
  message: string;
  data: {
    conversation: AdminPrivateConversationItem;
    message: AdminPrivateMessageItem;
  };
}

export interface AdminUpdateConversationStatusResponse {
  status: string;
  message: string;
  data: AdminPrivateConversationItem;
}

export interface AdminQuickReplyTemplate {
  id: string;
  title: string;
  body: string;
  channel_scope: AdminQuickReplyScope;
  sort_order: number;
  is_active: boolean;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminQuickReplyListResponse {
  status: string;
  data: AdminQuickReplyTemplate[];
  meta: {
    total: number;
    max_allowed: number;
  };
}

export interface AdminQuickReplyActionResponse {
  status: string;
  message: string;
  data?: AdminQuickReplyTemplate;
}

export interface UpsertQuickReplyPayload {
  title: string;
  body: string;
  channel_scope: AdminQuickReplyScope;
  sort_order?: number;
  is_active?: boolean;
}
