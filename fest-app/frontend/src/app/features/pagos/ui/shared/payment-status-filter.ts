import { ChangeDetectionStrategy, Component, model } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { PaymentStatus, PaymentStatusFilter, PAYMENT_STATUS_LABEL, PAYMENT_STATUS_ICON } from '../../domain/payment.models';

@Component({
  selector: 'app-payment-status-filter',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  styleUrl: './_payment-filters.scss',
  template: `
    <div class="filter-group">
      <label class="filter-label" for="filterStatus">Estado</label>
      <select id="filterStatus" class="filter-select" [ngModel]="value()" (ngModelChange)="value.set($event)">
        <option value="">Todos los estados</option>
        @for (s of statusOptions; track s) {
          <option [value]="s">
            {{ PAYMENT_STATUS_ICON[s] }} {{ PAYMENT_STATUS_LABEL[s] }}
          </option>
        }
        <option value="refunded_full">Devolución total</option>
        <option value="refunded_partial">Devolución parcial</option>
      </select>
    </div>
  `,
})
export class PaymentStatusFilterComponent {
  readonly value = model<PaymentStatusFilter | ''>('');
  readonly statusOptions = Object.values(PaymentStatus);
  readonly PAYMENT_STATUS_LABEL = { ...PAYMENT_STATUS_LABEL, [PaymentStatus.Refunded]: 'Todas las devoluciones' };
  readonly PAYMENT_STATUS_ICON = PAYMENT_STATUS_ICON;
}
