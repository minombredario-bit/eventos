// src/app/features/pagos/ui/mis-pagos/mis-pagos.ts
//
// El HTML necesita:
//   loading()            → signal
//   errorMessage()       → signal
//   payments()           → computed desde PaymentsPage
//   totalItems()         → computed
//   PAYMENT_TYPE_LABEL   → propiedad de clase
//   formatAmount()       → método
//   PAYMENT_STATUS_CSS   → propiedad de clase
//   PAYMENT_STATUS_ICON  → propiedad de clase
//   PAYMENT_STATUS_LABEL → propiedad de clase
//   hasPrev()            → computed
//   prevPage()           → método
//   currentPage()        → computed
//   hasNext()            → computed
//   nextPage()           → método
//   p.redsysOrder        → campo del modelo PaymentSummary
//   p.amountCents        → campo del modelo PaymentSummary
//   p.attempts           → campo del modelo PaymentSummary
//   p.createdAt          → campo del modelo (con pipe date)

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { finalize } from 'rxjs';
import { PaymentService } from '../../data/payment.api';
import {
  PaymentsPage,
  PaymentSummary,
  PAYMENT_STATUS_LABEL,
  PAYMENT_STATUS_ICON,
  PAYMENT_STATUS_CSS,
  PAYMENT_TYPE_LABEL,
} from '../../domain/payment.models';

@Component({
  selector: 'app-mis-pagos',
  standalone: true,
  imports: [DatePipe],
  templateUrl: './mis-pagos.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MisPagos {
  private readonly paymentService = inject(PaymentService);
  private readonly destroyRef     = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading      = signal(false);
  readonly errorMessage = signal<string | null>(null);

  private readonly page = signal<PaymentsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: 20, hasNext: false, hasPrevious: false,
  });

  // ── Computeds ─────────────────────────────────────────────────────────────
  readonly payments    = computed(() => this.page().items);
  readonly totalItems  = computed(() => this.page().totalItems);
  readonly currentPage = computed(() => this.page().page);
  readonly hasNext     = computed(() => this.page().hasNext);
  readonly hasPrev     = computed(() => this.page().hasPrevious);

  // ── Expuestos al template ─────────────────────────────────────────────────
  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_STATUS_ICON  = PAYMENT_STATUS_ICON;
  readonly PAYMENT_STATUS_CSS   = PAYMENT_STATUS_CSS;
  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  constructor() {
    this.loadPage(1);
  }

  loadPage(p: number): void {
    this.loading.set(true);
    this.errorMessage.set(null);

    this.paymentService.getMyPayments(p)
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  data => this.page.set(data),
        error: _e   => this.errorMessage.set('⚠️ No se pudieron cargar tus pagos.'),
      });
  }

  nextPage(): void { if (this.hasNext()) this.loadPage(this.currentPage() + 1); }
  prevPage(): void { if (this.hasPrev()) this.loadPage(this.currentPage() - 1); }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
