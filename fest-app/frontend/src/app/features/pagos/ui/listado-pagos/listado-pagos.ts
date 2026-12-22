// src/app/features/pagos/ui/contable/listado-pagos/listado-pagos.ts
//
// El HTML necesita:
//   exporting()          → signal
//   exportExcel()        → método
//   errorMessage()       → signal
//   successMessage()     → signal
//   filterStatus         → propiedad (two-way binding ngModel)
//   filterType           → propiedad
//   filterDateFrom       → propiedad
//   filterDateTo         → propiedad
//   filterUserId         → propiedad
//   statusOptions        → propiedad (array de PaymentStatus)
//   PAYMENT_STATUS_LABEL → propiedad de clase
//   typeOptions          → propiedad (array de PaymentType)
//   PAYMENT_TYPE_LABEL   → propiedad de clase
//   applyFilters()       → método
//   loading()            → signal
//   payments()           → computed
//   totalItems()         → computed
//   PAYMENT_STATUS_CSS   → propiedad de clase
//   formatAmount()       → método
//   goToDetail()         → método
//   hasPrev()            → computed
//   prevPage()           → método
//   currentPage()        → computed
//   hasNext()            → computed
//   nextPage()           → método
//   resetFilters()       → método
//   p.amountCents        → campo del modelo
//   p.redsysOrder        → campo del modelo
//   p.attempts           → campo del modelo
//   p.createdAt          → campo del modelo (con pipe date)

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { Router } from '@angular/router';
import { finalize } from 'rxjs';
import { AdminPaymentService } from '../../data/admin-payment.service';
import { ToastService } from '../../../shared/components/toast/toast.service';
import {
  AdminPaymentFilters,
  PaymentMethod,
  PaymentStatus,
  PaymentSummary,
  PaymentsPage,
  PaymentType,
  PAYMENT_STATUS_CSS,
  PAYMENT_STATUS_LABEL,
  PAYMENT_TYPE_LABEL,
} from '../../domain/payment.models';

@Component({
  selector: 'app-listado-pagos',
  standalone: true,
  imports: [FormsModule, DatePipe],
  templateUrl: './listado-pagos.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ListadoPagos {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly toastService        = inject(ToastService);
  private readonly router              = inject(Router);
  private readonly destroyRef          = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading        = signal(false);
  readonly exporting      = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly successMessage = signal<string | null>(null);

  private readonly paymentsPage = signal<PaymentsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: 30, hasNext: false, hasPrevious: false,
  });

  // ── Computeds ─────────────────────────────────────────────────────────────
  readonly payments    = computed(() => this.paymentsPage().items);
  readonly totalItems  = computed(() => this.paymentsPage().totalItems);
  readonly currentPage = computed(() => this.paymentsPage().page);
  readonly hasNext     = computed(() => this.paymentsPage().hasNext);
  readonly hasPrev     = computed(() => this.paymentsPage().hasPrevious);

  // ── Filtros (two-way binding con ngModel) ─────────────────────────────────
  filterStatus:   string = '';
  filterType:     string = '';
  filterMethod:   string = '';
  filterDateFrom: string = '';
  filterDateTo:   string = '';
  filterUserId:   string = '';

  // ── Opciones para los <select> ────────────────────────────────────────────
  readonly statusOptions = Object.values(PaymentStatus);
  readonly typeOptions   = Object.values(PaymentType);
  readonly methodOptions = Object.values(PaymentMethod);

  // ── Expuestos al template ─────────────────────────────────────────────────
  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_STATUS_CSS   = PAYMENT_STATUS_CSS;
  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  constructor() {
    this.loadPage(1);
  }

  applyFilters(): void { this.loadPage(1); }

  resetFilters(): void {
    this.filterStatus = this.filterType = this.filterMethod =
    this.filterDateFrom = this.filterDateTo = this.filterUserId = '';
    this.loadPage(1);
  }

  loadPage(page: number): void {
    this.loading.set(true);
    this.errorMessage.set(null);

    const filters: AdminPaymentFilters = {
      page,
      itemsPerPage: 30,
      status:   (this.filterStatus  as PaymentStatus)  || undefined,
      type:     (this.filterType    as PaymentType)    || undefined,
      method:   (this.filterMethod  as PaymentMethod)  || undefined,
      dateFrom: this.filterDateFrom || undefined,
      dateTo:   this.filterDateTo   || undefined,
      userId:   this.filterUserId   || undefined,
    };

    this.adminPaymentService.getPayments(filters)
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  data => this.paymentsPage.set(data),
        error: _e   => this.errorMessage.set('⚠️ No se pudo cargar el listado de pagos.'),
      });
  }

  goToDetail(id: string): void {
    void this.router.navigate(['/admin/pagos', id]);
  }

  nextPage(): void { if (this.hasNext()) this.loadPage(this.currentPage() + 1); }
  prevPage(): void { if (this.hasPrev()) this.loadPage(this.currentPage() - 1); }

  exportExcel(): void {
    if (this.exporting()) return;

    this.exporting.set(true);
    this.errorMessage.set(null);

    const filters: Omit<AdminPaymentFilters, 'page' | 'itemsPerPage'> = {
      status:   (this.filterStatus as PaymentStatus) || undefined,
      type:     (this.filterType   as PaymentType)   || undefined,
      dateFrom: this.filterDateFrom || undefined,
      dateTo:   this.filterDateTo   || undefined,
      userId:   this.filterUserId   || undefined,
    };

    this.adminPaymentService.exportToExcel(filters)
      .pipe(
        finalize(() => this.exporting.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: blob => {
          const url  = URL.createObjectURL(blob);
          const a    = document.createElement('a');
          a.href     = url;
          a.download = `pagos-${new Date().toISOString().slice(0, 10)}.xlsx`;
          a.click();
          URL.revokeObjectURL(url);
          this.toastService.showSuccess('✅ Exportación completada.');
        },
        error: _e => this.errorMessage.set('⚠️ No se pudo exportar el fichero.'),
      });
  }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }

  trackById(_: number, p: PaymentSummary): string { return p.id; }
}
