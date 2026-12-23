import { MobileHeader } from '../../../../shared/components/mobile-header/mobile-header';
import { AuthService } from '../../../../../core/auth/auth';
// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/usuario/mi-cuota/mi-cuota.ts
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, OnInit, signal, computed,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { Router, RouterLink } from '@angular/router';
import { finalize } from 'rxjs';
import { PaymentStatusBadge } from '../../shared/shared-components';
import {
  Subscription, SubscriptionStatus,
  SUBSCRIPTION_STATUS_LABEL,
} from '../../../domain/payment.models';
import {PaymentService} from '../../../data/payment.api';

@Component({
  selector: 'app-mi-cuota',
  standalone: true,
  imports: [MobileHeader, DatePipe, RouterLink, PaymentStatusBadge],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './mi-cuota.html',
  styleUrls: ['./mi-cuota.scss'],
})
export class MiCuota implements OnInit {
  private readonly auth = inject(AuthService);

  protected goToProfile(): void {
    void this.router.navigateByUrl('/eventos/perfil?tab=pago');
  }

  protected logout(): void {
    this.auth.logout();
    void this.router.navigateByUrl('/auth/login');
  }

  private readonly paymentService = inject(PaymentService);
  private readonly router         = inject(Router);
  private readonly destroyRef     = inject(DestroyRef);

  readonly loading      = signal(true);
  readonly subscription = signal<Subscription | null>(null);
  readonly errorMessage = signal<string | null>(null);

  readonly SubscriptionStatus        = SubscriptionStatus;
  readonly SUBSCRIPTION_STATUS_LABEL = SUBSCRIPTION_STATUS_LABEL;

  readonly isActive  = computed(() => this.subscription()?.status === SubscriptionStatus.Active);
  readonly needsInit = computed(() =>
    this.subscription()?.status === SubscriptionStatus.PendingFirstPayment ||
    this.subscription()?.status === SubscriptionStatus.Unpaid
  );
  readonly monthlyAmount = computed(() => {
    const s = this.subscription();
    return s
      ? (s.monthlyAmountCents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' })
      : '';
  });

  ngOnInit(): void {
    this.paymentService.getMySubscription()
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  sub => this.subscription.set(sub),
        error: err => {
          if (err.status !== 404) this.errorMessage.set('⚠️ No se pudo cargar la información de tu cuota.');
        },
      });
  }

  goToCheckout():    void { void this.router.navigate(['/eventos/checkout-cuota']); }
  goToUpdateCard():  void { void this.router.navigate(['/eventos/checkout-cuota'], { queryParams: { action: 'update-card' } }); }
}
