import { PaymentStatusFilterComponent } from '../../shared/payment-status-filter';
import { PaymentPagination } from '../../shared/payment-pagination';
import { FinancePage } from '../finance-page';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/contable/listado-pagos/listado-pagos.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { finalize, Subscription, timer } from 'rxjs';
import { ToastService } from '../../../../shared/components/toast/toast.service';
import { PaymentListStatus } from '../../shared/payment-list-status';
import {
  PAYMENT_PAGE_SIZE,
  AdminPaymentFilters,
  PaymentMethod,
  PaymentStatusFilter,
  PaymentSummary,
  PaymentsPage,
  PaymentType,
  PAYMENT_TYPE_LABEL,
} from '../../../domain/payment.models';
import { AdminPaymentService } from '../../../data/admin-payment.service';

@Component({
  selector: 'app-listado-pagos',
  standalone: true,
  imports: [PaymentStatusFilterComponent, RouterLink, PaymentPagination, FinancePage, FormsModule, DatePipe, PaymentListStatus],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './listado-pagos.html',
  styleUrl: './listado-pagos.scss',
})
export class ListadoPagos {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly toastService        = inject(ToastService);
  private readonly router              = inject(Router);
  private readonly destroyRef          = inject(DestroyRef);

  // ── Estado ────────────────────────────────────────────────────────────────
  readonly loading        = signal(false);
  readonly exporting      = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly successMessage = signal<string | null>(null);

  readonly paymentsPage = signal<PaymentsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: PAYMENT_PAGE_SIZE, hasNext: false, hasPrevious: false,
  });

  readonly payments    = computed(() => this.paymentsPage().items);
  readonly totalItems  = computed(() => this.paymentsPage().totalItems);
  readonly currentPage = computed(() => this.paymentsPage().page);
  readonly hasNext     = computed(() => this.paymentsPage().hasNext);
  readonly hasPrev     = computed(() => this.paymentsPage().hasPrevious);

  // ── Filtros (two-way binding) ─────────────────────────────────────────────
  filterStatus: PaymentStatusFilter | '' = '';
  filterType:     string = '';
  filterMethod:   string = '';
  filterDateFrom: string = '';
  filterDateTo:   string = '';
  filterSearch:   string = '';

  // ── Opciones de selects ───────────────────────────────────────────────────
  readonly typeOptions   = Object.values(PaymentType);
  readonly methodOptions = Object.values(PaymentMethod);

  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  private readonly route = inject(ActivatedRoute);
  private currentRequest?: Subscription;
  subscriptionId = '';

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(params => {
      this.subscriptionId = params.get('subscription') ?? '';
      this.loadPage(1);
    });
  }

  private validFilters(): boolean {
    if (this.filterDateFrom && this.filterDateTo && this.filterDateTo < this.filterDateFrom) {
      this.errorMessage.set('La fecha final no puede ser anterior a la inicial.');
      return false;
    }
    return true;
  }

  private pendingSearch?: Subscription;

  scheduleSearch(): void {
    this.pendingSearch?.unsubscribe();
    this.pendingSearch = timer(300).pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.applyFilters());
  }

  applyFilters(): void { this.loadPage(1); }

  resetFilters(): void {
    this.filterStatus = this.filterType = this.filterMethod =
    this.filterDateFrom = this.filterDateTo = this.filterSearch = '';
    if (this.subscriptionId) {
      void this.router.navigate([], { relativeTo: this.route, queryParams: { subscription: null }, queryParamsHandling: 'merge' });
      return;
    }
    this.loadPage(1);
  }

  loadPage(page: number): void {
    this.pendingSearch?.unsubscribe();
    this.currentRequest?.unsubscribe();
    if (!this.validFilters()) return;
    this.loading.set(true);
    this.errorMessage.set(null);

    const filters: AdminPaymentFilters = {
      page,
      status:   this.filterStatus || undefined,
      type:     (this.filterType    as PaymentType)    || undefined,
      method:   (this.filterMethod  as PaymentMethod)  || undefined,
      dateFrom: this.filterDateFrom || undefined,
      dateTo:   this.filterDateTo   || undefined,
      search: this.filterSearch.trim() || undefined,
      subscriptionId: this.subscriptionId || undefined,
    };

    this.currentRequest = this.adminPaymentService.getPayments(filters)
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
    void this.router.navigate(['/admin/pagos', id], { queryParamsHandling: 'preserve' });
  }

  nextPage(): void { if (this.hasNext()) this.loadPage(this.currentPage() + 1); }
  prevPage(): void { if (this.hasPrev()) this.loadPage(this.currentPage() - 1); }

  exportExcel(): void {
    if (this.exporting() || !this.validFilters()) return;

    this.exporting.set(true);
    this.errorMessage.set(null);

    const filters: Omit<AdminPaymentFilters, 'page' | 'itemsPerPage'> = {
      status:   this.filterStatus || undefined,
      type:     (this.filterType   as PaymentType)   || undefined,
      dateFrom: this.filterDateFrom || undefined,
      dateTo:   this.filterDateTo   || undefined,
      search: this.filterSearch.trim() || undefined,
      subscriptionId: this.subscriptionId || undefined,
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
