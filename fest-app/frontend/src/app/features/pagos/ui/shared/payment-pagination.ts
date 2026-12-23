import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import type { PaymentsPage, SubscriptionsPage } from '../../domain/payment.models';

@Component({
  selector: 'app-payment-pagination',
  changeDetection: ChangeDetectionStrategy.OnPush,
  styles: ':host { display: block; }',
  template: `
    <div class="pagination-row">
      <button
        type="button"
        class="action-button secondary action-button--icon action-button--pag"
        [disabled]="!page().hasPrevious"
        (click)="previous.emit()"
        aria-label="Página anterior"
      >
        <span class="button-icon" aria-hidden="true">&lt;</span>
      </button>
      <span>Página {{ page().page }} / {{ page().totalPages }}</span>
      <button
        type="button"
        class="action-button secondary action-button--icon action-button--pag"
        [disabled]="!page().hasNext"
        (click)="next.emit()"
        aria-label="Página siguiente"
      >
        <span class="button-icon" aria-hidden="true">&gt;</span>
      </button>
    </div>
  `,
})
export class PaymentPagination {
  readonly page = input.required<PaymentsPage | SubscriptionsPage>();
  readonly previous = output<void>();
  readonly next = output<void>();
}
