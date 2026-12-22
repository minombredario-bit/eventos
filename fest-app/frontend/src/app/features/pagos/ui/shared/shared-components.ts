// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/shared/payment-status-badge/payment-status-badge.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, input, output, computed,
} from '@angular/core';
import {
  PaymentStatusResponse,
  PAYMENT_STATUS_LABEL,
  PAYMENT_STATUS_ICON,
  PAYMENT_STATUS_CSS,
  SubscriptionStatus,
  SUBSCRIPTION_STATUS_LABEL,
  PaymentStatus,
} from '../../domain/payment.models';

@Component({
  selector: 'app-payment-status-badge',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './payment-status-badge.html',
  styleUrls: ['./payment-status-badge.scss'],
})
export class PaymentStatusBadge {
  readonly status = input.required<PaymentStatus | SubscriptionStatus>();

  readonly label = computed(() => {
    const s = this.status();
    return PAYMENT_STATUS_LABEL[s as PaymentStatus]
        ?? SUBSCRIPTION_STATUS_LABEL[s as SubscriptionStatus]
        ?? s;
  });

  readonly icon = computed(() => {
    const s = this.status();
    const icons: Record<string, string> = {
      ...PAYMENT_STATUS_ICON,
      [SubscriptionStatus.Active]:              '✅',
      [SubscriptionStatus.Unpaid]:              '⚠️',
      [SubscriptionStatus.Cancelled]:           '🚫',
      [SubscriptionStatus.PendingFirstPayment]: '🕐',
      [SubscriptionStatus.Expired]:             '⌛',
    };
    return icons[s] ?? '';
  });

  readonly cssClass = computed(() => {
    const s = this.status();
    return PAYMENT_STATUS_CSS[s as PaymentStatus] ?? `status-${s}`;
  });
}


// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/shared/payment-alert/payment-alert.ts
//
// Componente de alerta contextual para estados de pago.
// Usado en la pantalla de usuario y en el resultado de retorno de Redsys.
// ═══════════════════════════════════════════════════════════════════

export type AlertType = 'success' | 'error' | 'warning' | 'info' | 'pending';

@Component({
  selector: 'app-payment-alert',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './payment-alert.html',
  styleUrls: ['./payment-alert.scss'],
})
export class PaymentAlert {
  readonly type         = input<AlertType>('info');
  readonly title        = input<string>('');
  readonly message      = input<string | null>(null);
  readonly dismissible  = input<boolean>(false);
  readonly showAction   = input<boolean>(false);
  readonly actionLabel  = input<string>('Ver detalles');

  readonly action  = output<void>();
  readonly dismiss = output<void>();

  readonly icon = computed(() => {
    const icons: Record<AlertType, string> = {
      success: '✅',
      error:   '❌',
      warning: '⚠️',
      info:    'ℹ️',
      pending: '🕐',
    };
    return icons[this.type()] ?? 'ℹ️';
  });

  /**
   * Factory: crea los inputs correctos desde un PaymentStatusResponse.
   * Uso: <app-payment-alert [type]="alertType()" [title]="alertTitle()" ... />
   */
  static fromPaymentStatus(payment: PaymentStatusResponse): {
    type: AlertType; title: string; message: string | null;
  } {
    switch (payment.status) {
      case PaymentStatus.Paid:
        return { type: 'success', title: '✅ Pago confirmado', message: payment.userMessage };
      case PaymentStatus.Failed:
        return { type: 'error', title: '❌ El pago no se completó', message: payment.userMessage };
      case PaymentStatus.Refunded:
        return { type: 'info', title: '↩️ Pago devuelto', message: payment.userMessage };
      case PaymentStatus.Cancelled:
        return { type: 'warning', title: '🚫 Pago cancelado', message: payment.userMessage };
      default:
        return { type: 'pending', title: '🕐 Pago en proceso', message: payment.userMessage };
    }
  }
}
