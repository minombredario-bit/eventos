import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { PaymentSummary } from '../../domain/payment.models';
import { PaymentStatusBadge } from './shared-components';

const euros = new Intl.NumberFormat('es-ES', { style: 'currency', currency: 'EUR' });

@Component({
  selector: 'app-payment-list-status',
  imports: [PaymentStatusBadge],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (refund(); as amounts) {
      <span class="status-badge" [class.status-refunded]="amounts.full" [class.partial]="!amounts.full">
        {{ amounts.full ? 'Devolución total' : 'Devolución parcial' }}
      </span>
      <dl>
        <dt>Devuelto</dt><dd>{{ amounts.returned }}</dd>
        <dt>Por devolver</dt><dd>{{ amounts.remaining }}</dd>
      </dl>
    } @else {
      <app-payment-status-badge [status]="payment().status" />
    }
  `,
  styleUrl: './payment-status-badge.scss',
  styles: `
    .partial { background: #fff0d6; color: #85430a; }
    dl {
      display: grid;
      grid-template-columns: auto auto;
      gap: 0.12rem 0.55rem;
      width: fit-content;
      margin: 0.35rem 0 0;
      font-size: 0.8rem;
      line-height: 1.35;
    }
    dt { color: var(--text-secondary); }
    dd { margin: 0; text-align: right; white-space: nowrap; font-weight: 700; font-variant-numeric: tabular-nums; }
  `,
})
export class PaymentListStatus {
  readonly payment = input.required<Pick<PaymentSummary, 'amountCents' | 'refundedAmountCents' | 'status'>>();
  protected readonly refund = computed(() => {
    const { amountCents, refundedAmountCents } = this.payment();
    if (!refundedAmountCents || refundedAmountCents < 0) return null;
    const remaining = Math.max(0, amountCents - refundedAmountCents);
    return {
      full: remaining === 0,
      returned: euros.format(refundedAmountCents / 100),
      remaining: euros.format(remaining / 100),
    };
  });
}
