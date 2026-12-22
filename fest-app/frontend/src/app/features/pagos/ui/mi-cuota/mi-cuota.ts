// src/app/features/pagos/ui/mi-cuota/mi-cuota.ts
//
// El HTML necesita:
//   loading()            → signal
//   errorMessage()       → signal
//   subscription()       → signal<Subscription | null>
//     └─ .status
//     └─ .hasValidToken
//     └─ .cardMaskDisplay
//     └─ .cardExpiry
//     └─ .nextBillingDate  (con pipe date)
//     └─ .failedAttempts
//     └─ .maxFailedAttempts
//   statusLabel()        → computed
//   monthlyAmount()      → computed
//   needsInit()          → computed
//   isActive()           → computed
//   goToCheckout()       → método
//   goToUpdateCard()     → método
//   goToMyPayments()     → método

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, OnInit, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { Router } from '@angular/router';
import { finalize } from 'rxjs';
import { PaymentService } from '../../data/payment.api';
import {
  Subscription,
  SubscriptionStatus,
  SUBSCRIPTION_STATUS_LABEL,
} from '../../domain/payment.models';

@Component({
  selector: 'app-mi-cuota',
  standalone: true,
  imports: [DatePipe],
  templateUrl: './mi-cuota.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MiCuota implements OnInit {
  private readonly paymentService = inject(PaymentService);
  private readonly router         = inject(Router);
  private readonly destroyRef     = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading      = signal(true);
  readonly subscription = signal<Subscription | null>(null);
  readonly errorMessage = signal<string | null>(null);

  // ── Computeds ─────────────────────────────────────────────────────────────

  readonly statusLabel = computed(() => {
    const s = this.subscription();
    if (!s) return '';
    return SUBSCRIPTION_STATUS_LABEL[s.status] ?? s.status;
  });

  readonly monthlyAmount = computed(() => {
    const s = this.subscription();
    if (!s) return '';
    return (s.monthlyAmountCents / 100).toLocaleString('es-ES', {
      style: 'currency', currency: 'EUR',
    });
  });

  readonly isActive = computed(() =>
    this.subscription()?.status === SubscriptionStatus.Active
  );

  readonly needsInit = computed(() => {
    const status = this.subscription()?.status;
    return status === SubscriptionStatus.PendingFirstPayment
        || status === SubscriptionStatus.Unpaid;
  });

  ngOnInit(): void {
    this.paymentService.getMySubscription()
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  sub => this.subscription.set(sub),
        error: _e  => this.errorMessage.set('⚠️ No se pudo cargar la información de tu cuota.'),
      });
  }

  goToCheckout(): void {
    void this.router.navigate(['/eventos/checkout-cuota']);
  }

  goToUpdateCard(): void {
    void this.router.navigate(['/eventos/checkout-cuota'], {
      queryParams: { action: 'update-card' },
    });
  }

  goToMyPayments(): void {
    void this.router.navigate(['/eventos/mis-pagos']);
  }
}
