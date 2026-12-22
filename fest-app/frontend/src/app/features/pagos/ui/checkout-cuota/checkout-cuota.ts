// src/app/features/pagos/ui/checkout-cuota/checkout-cuota.ts

import {
  ChangeDetectionStrategy, Component, DestroyRef, inject, signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute } from '@angular/router';
import { PaymentService } from '../../data/payment.api';
import { SubscriptionInitResponse } from '../../domain/payment.models';

@Component({
  selector: 'app-checkout-cuota',
  standalone: true,
  templateUrl: './checkout-cuota.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CheckoutCuota {
  private readonly paymentService = inject(PaymentService);
  private readonly route          = inject(ActivatedRoute);
  private readonly destroyRef     = inject(DestroyRef);

  // ── Signals usadas en el HTML ────────────────────────────────────────────
  // {{ title }}         → getter
  // paying()            → signal
  // errorMessage()      → signal
  // {{ buttonLabel }}   → getter
  // (click)="pay()"     → método

  readonly paying       = signal(false);
  readonly errorMessage = signal<string | null>(null);

  readonly action = this.route.snapshot.queryParamMap.get('action') ?? 'init';

  get title(): string {
    return this.action === 'update-card' ? 'Cambiar tarjeta' : 'Activar cuota mensual';
  }

  get buttonLabel(): string {
    return this.action === 'update-card'
      ? '💳 Actualizar tarjeta'
      : '💳 Pagar y guardar tarjeta';
  }

  pay(): void {
    if (this.paying()) return;

    this.paying.set(true);
    this.errorMessage.set(null);

    this.paymentService.initSubscription()
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next:  res  => this.submitRedsysForm(res),
        error: _err => {
          this.paying.set(false);
          this.errorMessage.set('⚠️ No se pudo iniciar el pago. Inténtalo de nuevo.');
        },
      });
  }

  private submitRedsysForm(res: SubscriptionInitResponse): void {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = res.redsysEndpointUrl;
    form.style.display = 'none';

    const fields: Record<string, string> = {
      Ds_SignatureVersion:   res.redsysParams.Ds_SignatureVersion,
      Ds_MerchantParameters: res.redsysParams.Ds_MerchantParameters,
      Ds_Signature:          res.redsysParams.Ds_Signature,
    };

    for (const [name, value] of Object.entries(fields)) {
      const input = document.createElement('input');
      input.type  = 'hidden';
      input.name  = name;
      input.value = value;
      form.appendChild(input);
    }

    document.body.appendChild(form);
    form.submit();
    // paying() permanece true: evita doble clic antes de que el navegador navegue.
  }
}
