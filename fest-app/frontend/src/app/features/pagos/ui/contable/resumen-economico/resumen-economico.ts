import { FinancePage } from '../finance-page';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/contable/resumen-economico/resumen-economico.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import {
  AccountingSummary,
  PaymentStatus,
  PaymentType,
  PAYMENT_STATUS_LABEL,
  PAYMENT_TYPE_LABEL,
} from '../../../domain/payment.models';
import { AdminPaymentService } from '../../../data/admin-payment.service';

@Component({
  selector: 'app-resumen-economico',
  standalone: true,
  imports: [FinancePage, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './resumen-economico.html',
  styleUrls: ['./resumen-economico.scss'],
})
export class ResumenEconomico {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly destroyRef          = inject(DestroyRef);

  readonly loading      = signal(false);
  readonly errorMessage = signal<string | null>(null);
  readonly summary      = signal<AccountingSummary | null>(null);

  dateFrom: string = this.firstDayOfMonth();
  dateTo:   string = this.today();

  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  readonly statusEntries = computed(() =>
    Object.entries(this.summary()?.countByStatus ?? {})
  );
  readonly typeEntries = computed(() =>
    Object.entries(this.summary()?.countByType ?? {})
  );

  constructor() {
    this.loadSummary();
  }

  loadSummary(): void {
    if (!this.dateFrom || !this.dateTo || this.dateFrom > this.dateTo) {
      this.errorMessage.set('Selecciona un intervalo de fechas válido.');
      this.summary.set(null);
      return;
    }
    this.summary.set(null);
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

  getStatusLabel(status: string): string {
    return PAYMENT_STATUS_LABEL[status as PaymentStatus] ?? status;
  }

  getTypeLabel(type: string): string {
    return PAYMENT_TYPE_LABEL[type as PaymentType] ?? type;
  }

  private firstDayOfMonth(): string {
    return this.today().slice(0, 8) + '01';
  }

  private today(): string {
    const date = new Date();
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  }
}
