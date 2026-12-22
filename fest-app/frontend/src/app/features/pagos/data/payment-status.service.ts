// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/payment-status.service.ts
//
// Servicio de polling del estado de un pago.
// Usado en: PaymentResult, DetallePago, CheckoutActividad.
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, timer, exhaustMap, take, timeout, takeWhile, catchError, of, filter } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { PaymentStatus, PaymentStatusResponse } from '../domain/payment.models';

@Injectable({ providedIn: 'root' })
export class PaymentStatusService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/payments`;

  private readonly TERMINAL_STATUSES = new Set<PaymentStatus>([
    PaymentStatus.Paid,
    PaymentStatus.Failed,
    PaymentStatus.Cancelled,
    PaymentStatus.Refunded,
  ]);

  /**
   * Consulta el estado de un pago una sola vez.
   * Usado para carga inicial de la pantalla de detalle.
   */
  getStatus(paymentId: string): Observable<PaymentStatusResponse> {
    return this.http.get<PaymentStatusResponse>(
      `${this.base}/${encodeURIComponent(paymentId)}/status`
    );
  }

  /**
   * Polling hasta que el estado sea terminal o se agoten los intentos.
   *
   * @param paymentId  UUID del pago
   * @param intervalMs Intervalo entre consultas (default: 3000ms)
   * @param maxAttempts Número máximo de consultas (default: 20 = 60s)
   *
   * Emite cada vez que el backend responde.
   * Completa cuando:
   *   - El estado es terminal (paid, failed, cancelled, refunded)
   *   - Se alcanzan maxAttempts
   * No completa con error: cada error de red consume un intento sin cambiar el estado.
   */
  pollUntilTerminal(
    paymentId:   string,
    intervalMs   = 3000,
    maxAttempts  = 20,
  ): Observable<PaymentStatusResponse> {
    return timer(0, intervalMs).pipe(
      exhaustMap(() => this.getStatus(paymentId).pipe(
        timeout(10000),
        catchError(() => of(null)),
      )),
      take(maxAttempts),
      takeWhile(payment => payment === null || !this.isTerminal(payment.status), true),
      filter((payment): payment is PaymentStatusResponse => payment !== null),
    );
  }

  isTerminal(status: PaymentStatus): boolean {
    return this.TERMINAL_STATUSES.has(status);
  }
}
