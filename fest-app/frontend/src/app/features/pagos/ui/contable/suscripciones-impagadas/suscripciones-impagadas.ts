import { PaymentPagination } from '../../shared/payment-pagination';
import { FinancePage } from '../finance-page';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/contable/suscripciones-impagadas/suscripciones-impagadas.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { finalize, Subscription as RxSubscription, timer } from 'rxjs';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { hasContableRole } from '../../../../../core/auth/contable-guard';
import { AuthStore } from '../../../../../core/auth/auth-store';
import { ToastService } from '../../../../shared/components/toast/toast.service';
import { ConfirmModal } from '../../../../shared/components/confirm-modal/confirm-modal';
import { PaymentStatusBadge } from '../../shared/shared-components';
import {
  PAYMENT_PAGE_SIZE,
  Subscription, SubscriptionsPage, PaymentStatus, SubscriptionStatus,
  SUBSCRIPTION_STATUS_LABEL,
} from '../../../domain/payment.models';
import { AdminPaymentService } from '../../../data/admin-payment.service';

@Component({
  selector: 'app-suscripciones-impagadas',
  standalone: true,
  imports: [FormsModule, PaymentPagination, FinancePage, DatePipe, ConfirmModal, PaymentStatusBadge],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './suscripciones-impagadas.html',
  styleUrls: ['./suscripciones-impagadas.scss'],
})
export class SuscripcionesImpagadas {
  private readonly router = inject(Router);
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly authStore           = inject(AuthStore);
  private readonly toastService        = inject(ToastService);
  private readonly destroyRef          = inject(DestroyRef);

  readonly loading        = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly successMessage = signal<string | null>(null);
  readonly actionLoadingId = signal<string | null>(null);
  readonly cancelTarget   = signal<Subscription | null>(null);

  protected readonly page = signal<SubscriptionsPage>({
    items: [], totalItems: 0, totalPages: 0,
    page: 1, itemsPerPage: PAYMENT_PAGE_SIZE, hasNext: false, hasPrevious: false,
  });

  readonly subscriptions = computed(() => this.page().items);
  readonly totalItems    = computed(() => this.page().totalItems);
  readonly currentPage   = computed(() => this.page().page);
  readonly hasNext       = computed(() => this.page().hasNext);
  readonly hasPrev       = computed(() => this.page().hasPrevious);

  readonly isContable = computed(() => hasContableRole(this.authStore.user()?.roles ?? []));

  constructor() {
    this.loadPage(1);
  }

  search = '';
  private pendingSearch?: RxSubscription;
  private currentRequest?: RxSubscription;

  scheduleSearch(): void {
    this.pendingSearch?.unsubscribe();
    this.pendingSearch = timer(300).pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.applySearch());
  }

  applySearch(): void {
    this.loadPage(1);
  }

  private loadPage(p: number): void {
    this.pendingSearch?.unsubscribe();
    this.currentRequest?.unsubscribe();
    this.loading.set(true);
    this.errorMessage.set(null);

    this.currentRequest = this.adminPaymentService.getUnpaidSubscriptions(p, this.search)
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  data => this.page.set(data),
        error: _e   => this.errorMessage.set('⚠️ No se pudieron cargar las suscripciones.'),
      });
  }

  canRetrySubscription(sub: Subscription): boolean {
    return sub.hasValidToken && !sub.definitivelyFailed && sub.status === SubscriptionStatus.Unpaid;
  }

  retrySubscription(sub: Subscription): void {
    if (this.actionLoadingId()) return;

    void this.router.navigate(['/admin/pagos'], { queryParams: { subscription: sub.id } });
  }

  confirmCancel(sub: Subscription): void {
    if (this.isContable() && !this.actionLoadingId()) this.cancelTarget.set(sub);
  }

  executeCancel(): void {
    const sub = this.cancelTarget();
    if (!sub || !this.isContable() || this.actionLoadingId()) return;

    this.actionLoadingId.set(sub.id);
    this.cancelTarget.set(null);

    this.adminPaymentService.cancelSubscription(sub.id, { reason: 'admin' })
      .pipe(
        finalize(() => this.actionLoadingId.set(null)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: result => {
          this.successMessage.set(`✅ ${result.message}`);
          this.toastService.showSuccess('✅ Suscripción cancelada.');
          this.loadPage(this.subscriptions().length === 1 && this.hasPrev() ? this.currentPage() - 1 : this.currentPage());
          setTimeout(() => this.successMessage.set(null), 5000);
        },
        error: _e => this.errorMessage.set('⚠️ No se pudo cancelar la suscripción.'),
      });
  }

  nextPage(): void { if (this.hasNext()) this.loadPage(this.currentPage() + 1); }
  prevPage(): void { if (this.hasPrev()) this.loadPage(this.currentPage() - 1); }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
