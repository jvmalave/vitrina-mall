export type ConversationContextType = 'product' | 'order' | 'general';
export type ConversationStatus = 'open' | 'resolved' | 'archived';
export type MessageSenderType = 'customer' | 'merchant' | 'system';

export interface ConversationContextSnapshot {
  type?: ConversationContextType;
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

export interface PrivateConversationItem {
  id: string;
  context_type: ConversationContextType;
  product_id: string | null;
  order_id: string | null;
  context_snapshot: ConversationContextSnapshot;
  status: ConversationStatus;
  unread_merchant_count: number;
  unread_customer_count: number;
  unread_count: number;
  last_message_at: string | null;
  last_message_preview: string | null;
  last_sender_type: MessageSenderType | null;
  closed_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PrivateMessageItem {
  id: string;
  conversation_id: string;
  sender_type: MessageSenderType;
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

export interface CustomerConversationsListResponse {
  status: 'success';
  data: PrivateConversationItem[];
  unread_total: number;
  capabilities: {
    private_messaging_enabled: boolean;
    max_attachment_mb: number;
  };
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface StartConversationResponse {
  status: 'success';
  message: string;
  data: {
    is_new_conversation: boolean;
    conversation: PrivateConversationItem;
    message: PrivateMessageItem;
  };
}

export interface ThreadMessagesResponse {
  status: 'success';
  data: {
    conversation: PrivateConversationItem;
    messages: PrivateMessageItem[];
    capabilities: {
      can_reply: boolean;
      max_attachment_mb: number;
    };
  };
}

export interface SendMessageResponse {
  status: 'success';
  message: string;
  data: {
    conversation: PrivateConversationItem;
    message: PrivateMessageItem;
  };
}

export interface CustomerUnreadCountResponse {
  status: 'success';
  data: {
    unread_count: number;
  };
}
