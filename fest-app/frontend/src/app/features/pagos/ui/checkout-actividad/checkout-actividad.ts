// src/app/features/pagos/ui/checkout-actividad/checkout-actividad.ts
//
// El HTML necesita:
//   loading()            → signal
//   successMessage()     → signal
//   errorMessage()       → signal
//   activityName()       → signal
//   activityDate()       → signal  (con pipe date en el HTML)
//   amountCents()        → signal
//   formatAmount()       → método
//   subscription()       → signal<Subscription | null>
//     └─ .hasValidToken
//     └─ .cardMaskDisplay
//   paying()             → signal
//   pay()                → método

import {
  ChangeDetectionStrategy, Component, DestroyRef, inject, OnInit, signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { finalize } from 'rxjs';
import { PaymentService } from '../../data/payment.api';
import {
  ActivityPaymentResponse,
  Subscription,
  SubscriptionInitResponse,
} from '../../domain/payment.models';

@Component({
  selector: 'app-checkout-actividad',
  standalone: true,
  imports: [DatePipe],
  templateUrl: './checkout-actividad.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CheckoutActividad implements OnInit {
  private readonly paymentService = inject(PaymentService);
  private readonly route          = inject(ActivatedRoute);
  private readonly router         = inject(Router);
  private readonly destroyRef     = inject(DestroyRef);

  // ── Signals ──────────────────────────────────────────────────────────────
  readonly loading        = signal(true);
  readonly paying         = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly successMessage = signal<string | null>(null);
  readonly subscription   = signal<Subscription | null>(null);

  // Datos de display pasados por queryParams (evita una llamada extra al backend)
  readonly activityName = signal<string | null>(null);
  readonly activityDate = signal<string | null>(null);
  readonly amountCents  = signal<number | null>(null);

  private inscripcionId!: string;

  ngOnInit(): void {
    this.inscripcionId = this.route.snapshot.paramMap.get('inscripcionId') ?? '';

    const qp = this.route.snapshot.queryParamMap;
    this.activityName.set(qp.get('nombre'));
    this.activityDate.set(qp.get('fecha'));
    const amt = qp.get('importe');
    if (amt) this.amountCents.set(parseInt(amt, 10));

    // Cargar suscripción para mostrar tarjeta guardada (no bloquea el pago si falla)
    this.paymentService.getMySubscription()
      .pipe(
        finalize(() => this.loading.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next:  sub => this.subscription.set(sub),
        error: _e  => this.loading.set(false),
      });
  }

  pay(): void {
    if (this.paying()) return;

    this.paying.set(true);
    this.errorMessage.set(null);

    this.paymentService.payActivity(this.inscripcionId)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next:  res  => this.handleResponse(res),
        error: _err => {
          this.paying.set(false);
          this.errorMessage.set('⚠️ No se pudo iniciar el pago. Inténtalo de nuevo.');
        },
      });
  }

  private handleResponse(res: ActivityPaymentResponse): void {
    switch (res.status) {
      case 'paid':
        this.paying.set(false);
        this.successMessage.set('✅ Pago completado. Tu inscripción está confirmada.');
        setTimeout(() => {
          void this.router.navigate(['/eventos/pago-resultado'], {
            queryParams: { result: 'ok', paymentId: res.paymentId },
          });
        }, 1500);
        break;

      case 'redirect_required':
        // paying() permanece true hasta que el navegador salga de la SPA
        this.submitRedsysForm(res);
        break;

      case 'failed':
        this.paying.set(false);
        this.errorMessage.set(
          `⚠️ ${res.error ?? 'El pago no pudo completarse. Inténtalo de nuevo.'}`
        );
        break;
    }
  }

  private submitRedsysForm(res: ActivityPaymentResponse): void {
    if (!res.redsysEndpointUrl || !res.redsysParams) return;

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
  }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
