// src/app/features/pagos/ui/contable/resumen-economico/resumen-economico.ts
//
// El HTML necesita:
//   loading()            → signal
//   errorMessage()       → signal
//   dateFrom             → propiedad (two-way binding ngModel)
//   dateTo               → propiedad (two-way binding ngModel)
//   loadSummary()        → método
//   summary()            → signal<AccountingSummary | null>
//   totalCollected()     → computed (string formateado en €)
//   totalPending()       → computed
//   totalFailed()        → computed
//   totalRefunded()      → computed
//   totalCancelled()     → computed
//   objectEntries()      → propiedad (referencia a Object.entries)
//   PAYMENT_STATUS_LABEL → propiedad de clase
//   PAYMENT_TYPE_LABEL   → propiedad de clase
//   summary()!.countByStatus   → campo del modelo
//   summary()!.countByType     → campo del modelo

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { AdminPaymentService } from '../../data/admin-payment.service';
import {
  AccountingSummary,
  PaymentStatus,
  PaymentType,
  PAYMENT_STATUS_LABEL,
  PAYMENT_TYPE_LABEL,
} from '../../domain/payment.models';

@Component({
  selector: 'app-resumen-economico',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './resumen-economico.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ResumenEconomico {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly destroyRef          = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading      = signal(false);
  readonly errorMessage = signal<string | null>(null);
  readonly summary      = signal<AccountingSummary | null>(null);

  // ── Filtros de período con valores por defecto (mes actual) ───────────────
  dateFrom: string = this.firstDayOfMonth();
  dateTo:   string = this.today();

  // ── Expuestos al template ─────────────────────────────────────────────────
  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  /**
   * Referencia a Object.entries para usarlo en el template:
   *   @for (entry of objectEntries(summary()!.countByStatus); track entry[0])
   */
  readonly objectEntries = Object.entries;

  // ── Computeds de KPIs ─────────────────────────────────────────────────────

  readonly totalCollected = computed(() =>
    this.summary()?.totalCollectedFormatted ?? this.fmt(0)
  );
  readonly totalPending = computed(() =>
    this.summary()?.totalPendingFormatted ?? this.fmt(0)
  );
  readonly totalFailed = computed(() =>
    this.summary()?.totalFailedFormatted ?? this.fmt(0)
  );
  readonly totalRefunded = computed(() =>
    this.summary()?.totalRefundedFormatted ?? this.fmt(0)
  );
  readonly totalCancelled = computed(() => {
    const s = this.summary();
    if (!s) return this.fmt(0);
    // El campo puede llamarse totalCancelledCents o estar en countByStatus
    if ('totalCancelledCents' in s) {
      return this.fmt((s as any).totalCancelledCents);
    }
    return this.fmt(0);
  });

  constructor() {
    this.loadSummary();
  }

  loadSummary(): void {
    this.loading.set(true);
    this.errorMessage.set(null);

    this.adminPaymentService.getEconomicSummary(this.dateFrom, this.dateTo)
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  data => this.summary.set(data),
        error: _e   => this.errorMessage.set('⚠️ No se pudo cargar el resumen económico.'),
      });
  }

  private fmt(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }

  getStatusLabel(status: string): string {
    return PAYMENT_STATUS_LABEL[status as PaymentStatus] ?? status;
  }

  getTypeLabel(type: string): string {
    return PAYMENT_TYPE_LABEL[type as PaymentType] ?? type;
  }

  private firstDayOfMonth(): string {
    const d = new Date();
    return new Date(d.getFullYear(), d.getMonth(), 1).toISOString().slice(0, 10);
  }

  private today(): string {
    return new Date().toISOString().slice(0, 10);
  }
}
