// src/app/features/pagos/ui/payment-result/payment-result.ts
//
// El HTML necesita:
//   polling()            → signal
//   payment()            → signal<PaymentStatusResponse | null>
//     └─ .authorizationCode
//     └─ .lastErrorMessage
//   resolvedStatus       → getter que devuelve PaymentStatus | null
//   PaymentStatus        → enum expuesto como propiedad de clase
//   goHome()             → método
//   goToMyPayments()     → método

import {
  ChangeDetectionStrategy, Component, DestroyRef, inject, OnInit, signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { interval, switchMap, takeWhile, catchError, of } from 'rxjs';
import { PaymentService } from '../../data/payment.api';
import {
  PaymentStatus,
  PaymentStatusResponse,
} from '../../domain/payment.models';


@Component({
  selector: 'app-payment-result',
  standalone: true,
  templateUrl: './payment-result.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PaymentResult implements OnInit {
  private readonly paymentService = inject(PaymentService);
  private readonly route          = inject(ActivatedRoute);
  private readonly router         = inject(Router);
  private readonly destroyRef     = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly polling     = signal(false);
  readonly payment     = signal<PaymentStatusResponse | null>(null);

  /** Expuesto al template: permite usar PaymentStatus.Paid etc. directamente */
  readonly PaymentStatus = PaymentStatus;


  // Polling: cada 3s, máximo 20 intentos (60s)
  private readonly POLL_INTERVAL_MS = 3000;
  private readonly POLL_MAX_ATTEMPTS = 20;

  ngOnInit(): void {
    const snap      = this.route.snapshot.queryParamMap;
    const paymentId  = snap.get('paymentId');

    if (paymentId) {
      this.startPolling(paymentId);
    }
  }

  get resolvedStatus(): PaymentStatus | null {
    const status = this.payment()?.status;
    if (status && this.isTerminal(status)) return status;

    return this.polling() || status === PaymentStatus.Pending ? PaymentStatus.Pending : null;
  }

  private startPolling(paymentId: string): void {
    this.polling.set(true);
    let attempts = 0;

    interval(this.POLL_INTERVAL_MS).pipe(
      switchMap(() =>
        this.paymentService.getPaymentStatus(paymentId).pipe(
          catchError(() => of(null))   // error de red → no rompe el polling
        )
      ),
      takeWhile(payment => {
        attempts++;
        if (payment === null) {
          return attempts < this.POLL_MAX_ATTEMPTS;
        }
        const terminal = this.isTerminal(payment.status as PaymentStatus);
        return !terminal && attempts < this.POLL_MAX_ATTEMPTS;
      }, /* inclusive: emitir también el que rompe la condición */ true),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: payment => {
        if (payment) {
          this.payment.set(payment);
          if (this.isTerminal(payment.status as PaymentStatus)) {
            this.polling.set(false);
          }
        }
      },
      complete: () => this.polling.set(false),
      error:    () => this.polling.set(false),
    });
  }

  private isTerminal(status: PaymentStatus): boolean {
    return status === PaymentStatus.Paid
        || status === PaymentStatus.Failed
        || status === PaymentStatus.Cancelled
        || status === PaymentStatus.Refunded;
  }

  goHome(): void {
    void this.router.navigate(['/eventos/inicio']);
  }

  goToMyPayments(): void {
    void this.router.navigate(['/eventos/mis-pagos']);
  }
}
