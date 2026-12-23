import { PaymentStatusFilterComponent } from '../../shared/payment-status-filter';
import { PaymentPagination } from '../../shared/payment-pagination';
import { MobileHeader } from '../../../../shared/components/mobile-header/mobile-header';
import { AuthService } from '../../../../../core/auth/auth';
import { Router } from '@angular/router';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/usuario/mis-pagos/mis-pagos.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { finalize, Subscription } from 'rxjs';
import { PaymentListStatus } from '../../shared/payment-list-status';
import {
  PAYMENT_PAGE_SIZE,
  PaymentStatusFilter, PaymentsPage, PaymentType,
  PAYMENT_TYPE_LABEL,
} from '../../../domain/payment.models';
import {PaymentService} from '../../../data/payment.api';

@Component({
  selector: 'app-mis-pagos',
  standalone: true,
  imports: [FormsModule, PaymentStatusFilterComponent, PaymentPagination, MobileHeader, DatePipe, PaymentListStatus],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './mis-pagos.html',
  styleUrls: ['./mis-pagos.scss'],
})
export class MisPagos {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);

  protected goToProfile(): void {
    void this.router.navigateByUrl('/eventos/perfil?tab=pago');
  }

  protected logout(): void {
    this.auth.logout();
    void this.router.navigateByUrl('/auth/login');
  }

  private readonly paymentService = inject(PaymentService);
  private readonly destroyRef     = inject(DestroyRef);

  readonly loading      = signal(false);
  readonly errorMessage = signal<string | null>(null);

  protected readonly page = signal<PaymentsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: PAYMENT_PAGE_SIZE, hasNext: false, hasPrevious: false,
  });

  readonly payments    = computed(() => this.page().items);
  readonly totalItems  = computed(() => this.page().totalItems);
  readonly currentPage = computed(() => this.page().page);
  readonly hasNext     = computed(() => this.page().hasNext);
  readonly hasPrev     = computed(() => this.page().hasPrevious);

  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  filterStatus: PaymentStatusFilter | '' = '';
  readonly typeOptions = Object.values(PaymentType);
  filterType: PaymentType | '' = '';
  filterDateFrom = '';
  filterDateTo = '';

  get hasFilters(): boolean {
    return !!(this.filterStatus || this.filterType || this.filterDateFrom || this.filterDateTo);
  }

  resetFilters(): void {
    this.filterStatus = this.filterType = this.filterDateFrom = this.filterDateTo = '';
    this.loadPage(1);
  }

  private currentRequest?: Subscription;

  constructor() { this.loadPage(1); }

  loadPage(p: number): void {
    this.currentRequest?.unsubscribe();
    if (this.filterDateFrom && this.filterDateTo && this.filterDateFrom > this.filterDateTo) {
      this.errorMessage.set('La fecha inicial debe ser anterior o igual a la fecha final.');
      return;
    }
    this.loading.set(true);
    this.errorMessage.set(null);

    this.currentRequest = this.paymentService.getMyPayments(p, PAYMENT_PAGE_SIZE, {
      status: this.filterStatus || undefined,
      type: this.filterType || undefined,
      dateFrom: this.filterDateFrom || undefined,
      dateTo: this.filterDateTo || undefined,
    })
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
