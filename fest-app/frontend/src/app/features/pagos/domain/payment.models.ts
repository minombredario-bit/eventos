// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/domain/payment.models.ts
// ═══════════════════════════════════════════════════════════════════

// ─── Enums ───────────────────────────────────────────────────────────────────

export enum PaymentStatus {
  Pending   = 'pending',
  Paid      = 'paid',
  Failed    = 'failed',
  Cancelled = 'cancelled',
  Refunded  = 'refunded',
}

export enum PaymentType {
  SubscriptionInit = 'subscription_init',
  Subscription     = 'subscription',
  ActivityPayment  = 'activity_payment',
}

export enum PaymentMethod {
  RedsysRedirect = 'redsys_redirect',
  RedsysToken    = 'redsys_token',
}

export enum SubscriptionStatus {
  PendingFirstPayment = 'pending_first_payment',
  Active              = 'active',
  Unpaid              = 'unpaid',
  Cancelled           = 'cancelled',
  Expired             = 'expired',
}

// ─── Helpers de display ──────────────────────────────────────────────────────

export const PAYMENT_STATUS_LABEL: Record<PaymentStatus, string> = {
  [PaymentStatus.Pending]:   'Pendiente',
  [PaymentStatus.Paid]:      'Pagado',
  [PaymentStatus.Failed]:    'Fallido',
  [PaymentStatus.Cancelled]: 'Cancelado',
  [PaymentStatus.Refunded]:  'Devuelto',
};

export const PAYMENT_STATUS_ICON: Record<PaymentStatus, string> = {
  [PaymentStatus.Pending]:   '🕐',
  [PaymentStatus.Paid]:      '✅',
  [PaymentStatus.Failed]:    '❌',
  [PaymentStatus.Cancelled]: '🚫',
  [PaymentStatus.Refunded]:  '↩️',
};

export const PAYMENT_STATUS_CSS: Record<PaymentStatus, string> = {
  [PaymentStatus.Pending]:   'status-pending',
  [PaymentStatus.Paid]:      'status-paid',
  [PaymentStatus.Failed]:    'status-failed',
  [PaymentStatus.Cancelled]: 'status-cancelled',
  [PaymentStatus.Refunded]:  'status-refunded',
};

export const PAYMENT_TYPE_LABEL: Record<PaymentType, string> = {
  [PaymentType.SubscriptionInit]: 'Alta de cuota',
  [PaymentType.Subscription]:     'Renovación mensual',
  [PaymentType.ActivityPayment]:  'Pago de actividad',
};

export const SUBSCRIPTION_STATUS_LABEL: Record<SubscriptionStatus, string> = {
  [SubscriptionStatus.PendingFirstPayment]: 'Pendiente de activar',
  [SubscriptionStatus.Active]:              'Activa',
  [SubscriptionStatus.Unpaid]:              'Impagada',
  [SubscriptionStatus.Cancelled]:           'Cancelada',
  [SubscriptionStatus.Expired]:             'Expirada',
};

// ─── Tarjeta enmascarada (NUNCA el token real) ────────────────────────────────

export interface CardTokenMasked {
  cardMaskDisplay: string | null;   // "454881XXXXXX0004"
  cardExpiry:      string | null;   // "MMYY"
  hasValidToken:   boolean;
}

// ─── Suscripción ─────────────────────────────────────────────────────────────

export interface Subscription extends CardTokenMasked {
  userName?:           string;
  id:                  string;
  status:              SubscriptionStatus;
  monthlyAmountCents:  number;
  nextBillingDate:     string | null;
  expiresAt:           string | null;
  failedAttempts:      number;
  maxFailedAttempts:   number;
  // Reintentos
  retryCount:          number;
  nextRetryDate:       string | null;
  definitivelyFailed:  boolean;
  // Timestamps
  createdAt:           string;
  activatedAt:         string | null;
  cancelledAt:         string | null;
}

export interface SubscriptionRetryInfo {
  retryCount:         number;
  nextRetryDate:      string | null;
  definitivelyFailed: boolean;
  hasRetriesLeft:     boolean;
}

// ─── Pago ─────────────────────────────────────────────────────────────────────

/** Respuesta del endpoint GET /api/payments/{id}/status (polling) */
export interface PaymentStatusResponse {
  id:                  string;
  status:              PaymentStatus;
  type:                PaymentType;
  method:              PaymentMethod;
  amountCents:         number;
  currency:            string;
  redsysOrder:         string;
  attempts:            number;
  lastErrorMessage:    string | null;
  authorizationCode:   string | null;
  cardMaskDisplay:     string | null;
  cardExpiry:          string | null;
  createdAt:           string;
  paidAt:              string | null;
  failedAt:            string | null;
  refundedAt:          string | null;
  refundedAmountCents: number | null;
  userMessage:         string;           // mensaje legible para el usuario final
}

/** Resumen en listado */
export interface PaymentSummary {
  id:                  string;
  status:              PaymentStatus;
  statusLabel:         string;
  type:                PaymentType;
  typeLabel:           string;
  method:              PaymentMethod;
  amountCents:         number;
  amountFormatted:     string;
  currency:            string;
  redsysOrder:         string;
  attempts:            number;
  cardMaskDisplay:     string | null;
  createdAt:           string;
  paidAt:              string | null;
  failedAt:            string | null;
  refundedAt:          string | null;
  refundedAmountCents: number | null;
  userName:            string | null;
  userEmail:           string | null;
}

/** Detalle completo (panel contable) */
export interface PaymentDetail extends PaymentStatusResponse {
  statusLabel:         string;
  typeLabel:           string;
  amountFormatted:     string;
  canRetry: boolean;
  isRefundable:        boolean;
  refundableAmountCents: number;
  refundAuthCode:      string | null;
  refundRedsysOrder:   string | null;
  userId:              string;
  userName:            string;
  userEmail:           string;
  subscriptionId:      string | null;
  subscriptionStatus:  SubscriptionStatus | null;
  inscripcionId:       string | null;
  redsysResponse:      Record<string, unknown> | null;  // solo ROLE_ADMIN
}

// ─── Reembolso ────────────────────────────────────────────────────────────────

export interface RefundRequest {
  expectedRefundedCents: number;
  amountCents: number;
  reason:      string;
}

export interface RefundResponse {
  id:                  string;
  status:              PaymentStatus;
  refundedAmountCents: number;
  refundedAt:          string;
  refundAuthCode:      string | null;
  message:             string;
}

// ─── Reintentar cobro ────────────────────────────────────────────────────────

export interface RetryPaymentResponse {
  status:    PaymentStatus;
  paymentId: string;
  message:   string | null;
}

// ─── Cancelar suscripción ────────────────────────────────────────────────────

export interface CancelSubscriptionRequest {
  reason: string;
}

export interface CancelSubscriptionResponse {
  subscriptionId: string;
  status:         SubscriptionStatus;
  message:        string;
}

// ─── Paginación ───────────────────────────────────────────────────────────────

export const PAYMENT_PAGE_SIZE = 10;

export interface PaymentsPage {
  items:        PaymentSummary[];
  totalItems:   number;
  totalPages:   number;
  page:         number;
  itemsPerPage: number;
  hasNext:      boolean;
  hasPrevious:  boolean;
}

export interface SubscriptionsPage {
  items:        Subscription[];
  totalItems:   number;
  totalPages:   number;
  page:         number;
  itemsPerPage: number;
  hasNext:      boolean;
  hasPrevious:  boolean;
}

// ─── Filtros panel contable ──────────────────────────────────────────────────

export type PaymentStatusFilter = PaymentStatus | 'refunded_full' | 'refunded_partial';

export interface PaymentFilters {
  status?:        PaymentStatusFilter;
  type?:          PaymentType;
  dateFrom?:      string;
  dateTo?:        string;
}

export interface AdminPaymentFilters extends PaymentFilters {
  search?:        string;
  userId?:        string;
  inscripcionId?: string;
  subscriptionId?: string;
  method?:        PaymentMethod;
  amountMin?:     number;
  amountMax?:     number;
  page?:          number;
  itemsPerPage?:  number;
}

// ─── Resumen económico ───────────────────────────────────────────────────────

export interface AccountingSummary {
  totalCollectedCents:     number;
  totalPendingCents:       number;
  totalFailedCents:        number;
  totalRefundedCents:      number;
  totalCancelledCents:     number;
  totalCollectedFormatted: string;
  totalPendingFormatted:   string;
  totalFailedFormatted:    string;
  totalRefundedFormatted:  string;
  countByStatus:           Record<string, number>;
  countByType:             Record<string, number>;
  periodStart:             string;
  periodEnd:               string;
}

// ─── Checkout ────────────────────────────────────────────────────────────────

export interface RedsysParams {
  Ds_SignatureVersion:    string;
  Ds_MerchantParameters:  string;
  Ds_Signature:           string;
}

export interface SubscriptionInitResponse {
  paymentId:         string;
  redsysEndpointUrl: string;
  redsysParams:      RedsysParams;
}

export type ActivityPaymentStatus = 'pending' | 'paid' | 'redirect_required' | 'failed';

export interface ActivityPaymentResponse {
  status:             ActivityPaymentStatus;
  paymentId:          string;
  redsysEndpointUrl?: string;
  redsysParams?:      RedsysParams;
  error?:             string;
}
