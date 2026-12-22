// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/usuario/payment-result/payment-result.ts
//
// Pantalla de retorno de Redsys. Polling real via PaymentStatusService.
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, OnInit, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { DatePipe } from '@angular/common';

import {AlertType, PaymentAlert} from '../../shared/shared-components';
import { PaymentStatusBadge } from '../../shared/shared-components';
import {
  PaymentStatus, PaymentStatusResponse,
} from '../../../domain/payment.models';
import { PaymentStatusService } from '../../../data/payment-status.service';


@Component({
  selector: 'app-payment-result',
  standalone: true,
  imports: [DatePipe, RouterLink, PaymentAlert, PaymentStatusBadge],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './payment-result.html',
  styleUrls: ['./payment-result.scss'],
})
export class PaymentResult implements OnInit {
  private readonly statusService = inject(PaymentStatusService);
  private readonly route         = inject(ActivatedRoute);
  private readonly router        = inject(Router);
  private readonly destroyRef    = inject(DestroyRef);

  readonly polling    = signal(false);
  readonly timedOut   = signal(false);
  readonly payment    = signal<PaymentStatusResponse | null>(null);

  // Progreso visual del polling (0-100)
  private readonly pollAttempts = signal(0);
  private readonly MAX_ATTEMPTS = 20;
  readonly progressPercent = computed(() =>
    Math.min(100, (this.pollAttempts() / this.MAX_ATTEMPTS) * 100)
  );

  readonly isTerminal = computed(() => {
    const p = this.payment();
    if (!p) return false;
    return this.statusService.isTerminal(p.status as PaymentStatus);
  });

  readonly alertData = computed((): { type: AlertType; title: string; message: string | null } => {
    const p = this.payment();

    if (!p) {
      return { type: 'pending', title: '🕐 Pago en proceso', message: null };
    }

    return PaymentAlert.fromPaymentStatus(p);
  });

  ngOnInit(): void {
    const snap      = this.route.snapshot.queryParamMap;
    const paymentId = snap.get('paymentId');


    if (paymentId) {
      this.startPolling(paymentId);
    } else {
      this.timedOut.set(true);
    }
  }

  private startPolling(paymentId: string): void {
    this.polling.set(true);
    this.pollAttempts.set(0);

    this.statusService.pollUntilTerminal(paymentId, 3000, this.MAX_ATTEMPTS)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: payment => {
          if (payment) {
            this.pollAttempts.update(count => count + 1);
            this.payment.set(payment);
            if (this.statusService.isTerminal(payment.status as PaymentStatus)) {
              this.polling.set(false);
            }
          }
        },
        complete: () => {
          this.polling.set(false);
          // Si completó sin estado terminal → timeout
          if (!this.isTerminal()) {
            this.timedOut.set(true);
          }
        },
        error: () => {
          this.polling.set(false);
          this.timedOut.set(true);
        },
      });
  }

  goToMyPayments(): void {
    void this.router.navigate(['/eventos/mis-pagos']);
  }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
