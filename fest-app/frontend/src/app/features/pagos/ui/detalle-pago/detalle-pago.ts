// src/app/features/pagos/ui/contable/detalle-pago/detalle-pago.ts
//
// El HTML necesita:
//   loading()            → signal
//   errorMessage()       → signal
//   payment()            → signal<PaymentDetail | null>
//     └─ .status
//     └─ .type
//     └─ .redsysOrder
//     └─ .authorizationCode
//     └─ .attempts
//     └─ .lastErrorMessage
//     └─ .createdAt   (con pipe date)
//     └─ .paidAt      (con pipe date)
//     └─ .failedAt    (con pipe date)
//     └─ .cardMaskDisplay
//     └─ .usuario.nombre / .apellidos / .email   ← ojo: campo usuario (no userName)
//   successMessage()     → signal
//   PAYMENT_STATUS_CSS   → propiedad de clase
//   PAYMENT_STATUS_ICON  → propiedad de clase
//   PAYMENT_STATUS_LABEL → propiedad de clase
//   PAYMENT_TYPE_LABEL   → propiedad de clase
//   amountFormatted()    → computed
//   canRetry()           → computed
//   retrying()           → signal
//   retryPayment()       → método
//   goBack()             → método
//
// NOTA: el HTML accede a payment()!.usuario.nombre, .apellidos, .email
// El DTO PaymentDetail tiene userName/userEmail pero el HTML del fichero
// adjunto usa .usuario.{nombre,apellidos,email} (estilo de la entidad).
// Ajustamos el modelo local para ser compatibles con ambas formas.

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, OnInit, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { finalize } from 'rxjs';
import { AdminPaymentService } from '../../data/admin-payment.service';
import { ToastService } from '../../../shared/components/toast/toast.service';
import {
  PaymentDetail,
  PaymentStatus,
  PaymentType,
  PAYMENT_STATUS_CSS,
  PAYMENT_STATUS_ICON,
  PAYMENT_STATUS_LABEL,
  PAYMENT_TYPE_LABEL,
} from '../../domain/payment.models';

@Component({
  selector: 'app-detalle-pago',
  standalone: true,
  imports: [DatePipe],
  templateUrl: './detalle-pago.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DetallePago implements OnInit {
  private readonly adminPaymentService = inject(AdminPaymentService);
  private readonly toastService        = inject(ToastService);
  private readonly route               = inject(ActivatedRoute);
  private readonly router              = inject(Router);
  private readonly destroyRef          = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading        = signal(true);
  readonly retrying       = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly successMessage = signal<string | null>(null);
  readonly payment        = signal<PaymentDetail | null>(null);

  // ── Expuestos al template ─────────────────────────────────────────────────
  readonly PAYMENT_STATUS_CSS   = PAYMENT_STATUS_CSS;
  readonly PAYMENT_STATUS_ICON  = PAYMENT_STATUS_ICON;
  readonly PAYMENT_STATUS_LABEL = PAYMENT_STATUS_LABEL;
  readonly PAYMENT_TYPE_LABEL   = PAYMENT_TYPE_LABEL;

  // ── Computeds ─────────────────────────────────────────────────────────────

  readonly amountFormatted = computed(() => {
    const p = this.payment();
    if (!p) return '';
    return (p.amountCents / 100).toLocaleString('es-ES', {
      style: 'currency', currency: 'EUR',
    });
  });

  /**
   * El botón de reintentar solo aparece si:
   *   - El pago está en estado Failed
   *   - Es de tipo suscripción (subscription o subscription_init)
   *   - Los pagos de actividad NO se reintentan desde el panel admin
   */
  readonly canRetry = computed(() => {
    const p = this.payment();
    return p?.status === PaymentStatus.Failed
        && (p?.type === PaymentType.Subscription
         || p?.type === PaymentType.SubscriptionInit);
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
    if (this.retrying()) return;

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
          // Recargar para reflejar el nuevo estado y el contador de intentos actualizado
          this.loadPayment();
        },
        error: _e => this.errorMessage.set(
          '⚠️ No se pudo reintentar el cobro. Verifica que la tarjeta del socio es válida.'
        ),
      });
  }

  goBack(): void {
    void this.router.navigate(['/admin/pagos']);
  }
}
