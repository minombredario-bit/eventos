import { FinancePage } from '../finance-page';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/contable/detalle-pago/detalle-pago.ts
//
// Detalle completo de un pago. Incluye:
//   - Reembolso (ROLE_CONTABLE) con modal de confirmación
//   - Reintentar cobro (ROLE_CONTABLE)
//   - Historial de intentos
//   - Polling opcional para pagos pendientes
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, OnInit, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule, DatePipe } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { finalize } from 'rxjs';
import { AuthStore } from '../../../../../core/auth/auth-store';
import { ToastService } from '../../../../shared/components/toast/toast.service';
import { PaymentStatusBadge } from '../../shared/shared-components';
import { RefundModal } from '../../shared/refund-modal/refund-modal';
import { canManagePayments, hasContableRole } from '../../../../../core/auth/contable-guard';
import {
  PaymentDetail, PaymentStatus, PaymentType, PAYMENT_TYPE_LABEL,
} from '../../../domain/payment.models';
import { AdminPaymentService } from '../../../data/admin-payment.service';

@Component({
  selector: 'app-detalle-pago',
  standalone: true,
  imports: [FinancePage, CommonModule, DatePipe, PaymentStatusBadge, RefundModal],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './detalle-pago.html',
  styleUrls: ['./detalle-pago.scss'],
})
export class DetallePago implements OnInit {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly authStore           = inject(AuthStore);
  private readonly toastService        = inject(ToastService);
  private readonly route               = inject(ActivatedRoute);
  private readonly router              = inject(Router);
  private readonly destroyRef          = inject(DestroyRef);

  readonly loading         = signal(true);
  readonly retrying        = signal(false);
  readonly errorMessage    = signal<string | null>(null);
  readonly successMessage  = signal<string | null>(null);
  readonly payment         = signal<PaymentDetail | null>(null);
  readonly showRefundModal = signal(false);

  readonly PAYMENT_TYPE_LABEL = PAYMENT_TYPE_LABEL;

  private readonly roles = computed(() => this.authStore.user()?.roles ?? []);

  readonly isContable  = computed(() => hasContableRole(this.roles()));
  readonly isAdmin     = computed(() => canManagePayments(this.roles()));

  /** Reintento: ROLE_CONTABLE, pago fallido de suscripción */
  readonly canRetry = computed(() => {
    const p = this.payment();
    return this.isContable()
        && p?.canRetry === true
        && p.status === PaymentStatus.Failed
        && (p?.type === PaymentType.Subscription || p?.type === PaymentType.SubscriptionInit);
  });

  /** Reembolso: ROLE_CONTABLE, pago reembolsable */
  readonly canRefund = computed(() => {
    const p = this.payment();
    return this.isContable() && (p?.isRefundable ?? false);
  });

  private paymentId!: string;

  ngOnInit(): void {
    this.paymentId = this.route.snapshot.paramMap.get('id') ?? '';
    this.loadPayment();
  }

  private loadPayment(): void {
    this.loading.set(true);

    this.adminPaymentService.getPayment(this.paymentId)
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  p  => this.payment.set(p),
        error: _e => this.errorMessage.set('⚠️ No se pudo cargar el pago.'),
      });
  }

  retryPayment(): void {
    if (this.retrying() || !this.canRetry() || this.loading()) return;

    this.retrying.set(true);
    this.errorMessage.set(null);
    this.successMessage.set(null);

    this.adminPaymentService.retryPayment(this.paymentId)
      .pipe(
        finalize(() => this.retrying.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: result => {
          if (result.status === PaymentStatus.Paid) {
            this.successMessage.set(`✅ ${result.message ?? 'Cobro reintentado con éxito.'}`);
            this.toastService.showSuccess('✅ Cobro reintentado con éxito.');
          } else {
            this.errorMessage.set(`⚠️ ${result.message ?? 'El reintento de cobro ha fallado.'}`);
          }
          this.loadPayment(); // Recargar para ver estado actualizado
        },
        error: _e => this.errorMessage.set(
          '⚠️ No se pudo reintentar el cobro. Verifica que la tarjeta del socio es válida.'
        ),
      });
  }

  openRefundModal(): void {
    if (this.canRefund()) this.showRefundModal.set(true);
  }

  closeRefundModal(): void {
    this.showRefundModal.set(false);
  }

  onRefunded(updatedPayment: PaymentDetail): void {
    this.payment.set(updatedPayment);
    this.showRefundModal.set(false);
    this.successMessage.set('✅ Reembolso procesado correctamente.');
    setTimeout(() => this.successMessage.set(null), 5000);
  }

  goBack(): void {
    void this.router.navigate(['/admin/pagos'], { queryParamsHandling: 'preserve' });
  }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
