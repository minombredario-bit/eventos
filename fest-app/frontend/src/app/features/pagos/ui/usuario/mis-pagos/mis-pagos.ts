// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/usuario/mis-pagos/mis-pagos.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { finalize } from 'rxjs';
import { PaymentStatusBadge } from '../../shared/shared-components';
import {
  PaymentSummary, PaymentsPage,
  PAYMENT_TYPE_LABEL, PAYMENT_STATUS_LABEL, PAYMENT_STATUS_CSS, PAYMENT_STATUS_ICON,
} from '../../../domain/payment.models';
import {PaymentService} from '../../../data/payment.api';

@Component({
  selector: 'app-mis-pagos',
  standalone: true,
  imports: [DatePipe, PaymentStatusBadge],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './mis-pagos.html',
  styleUrls: ['./mis-pagos.scss'],
})
export class MisPagos {
  private readonly paymentService = inject(PaymentService);
  private readonly destroyRef     = inject(DestroyRef);

  readonly loading      = signal(false);
  readonly errorMessage = signal<string | null>(null);

  private readonly page = signal<PaymentsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: 20, hasNext: false, hasPrevious: false,
  });

  readonly payments    = computed(() => this.page().items);
  readonly totalItems  = computed(() => this.page().totalItems);
  readonly currentPage = computed(() => this.page().page);
  readonly hasNext     = computed(() => this.page().hasNext);
  readonly hasPrev     = computed(() => this.page().hasPrevious);

  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;
  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_STATUS_CSS   = PAYMENT_STATUS_CSS;
  readonly PAYMENT_STATUS_ICON  = PAYMENT_STATUS_ICON;

  constructor() { this.loadPage(1); }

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
