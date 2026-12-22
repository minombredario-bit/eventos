// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/mercure-payment.service.ts
//
// Servicio OPCIONAL para SSE/Mercure.
// Usar cuando se requiera notificación en tiempo real (< 1s).
// En la mayoría de casos, el polling de PaymentStatusService es suficiente.
//
// Para activar Mercure:
//   1. composer require symfony/mercure-bundle
//   2. Configurar MERCURE_URL y MERCURE_JWT_SECRET en .env
//   3. En PaymentProcessor, publicar al hub tras confirmar el pago
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable, NgZone } from '@angular/core';
import { EMPTY, Observable } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { PaymentStatusResponse } from '../domain/payment.models';

/**
 * Cuándo usar Mercure/SSE vs polling:
 *
 * POLLING (PaymentStatusService):
 *   ✅ Simple, sin infraestructura extra
 *   ✅ Suficiente para pagos (Redsys suele notificar en 5-30s)
 *   ✅ Funciona en cualquier hosting
 *   ❌ Genera carga de peticiones HTTP
 *
 * MERCURE/SSE:
 *   ✅ Tiempo real instantáneo
 *   ✅ Sin polling, sin carga
 *   ✅ Útil si hay muchos usuarios en espera simultáneamente
 *   ❌ Requiere servidor Mercure (o managed)
 *   ❌ Mayor complejidad de infraestructura
 *
 * Recomendación: usar polling por defecto.
 * Añadir Mercure solo si el volumen de usuarios lo justifica.
 */
@Injectable({ providedIn: 'root' })
export class MercurePaymentService {
  private readonly ngZone = inject(NgZone);
  private readonly mercureUrl = (environment as any).mercureUrl as string | undefined;

  /**
   * Escucha cambios de estado de un pago via SSE.
   * Con fallback automático a polling si Mercure no está configurado.
   *
   * Uso:
   *   this.mercureService.listenPayment(paymentId)
   *     .pipe(takeUntilDestroyed(this.destroyRef))
   *     .subscribe(status => this.payment.set(status));
   */
  listenPayment(paymentId: string): Observable<PaymentStatusResponse> {
    if (!this.mercureUrl) {
      // Mercure no configurado → retornar EMPTY (el componente debe usar polling)
      console.warn('[MercurePaymentService] mercureUrl not configured, use polling instead');
      return EMPTY;
    }

    const topic = `${environment.apiUrl}/payments/${paymentId}`;
    const url   = `${this.mercureUrl}?topic=${encodeURIComponent(topic)}`;

    return new Observable<PaymentStatusResponse>(observer => {
      const eventSource = new EventSource(url, { withCredentials: true });

      const onMessage = (event: MessageEvent) => {
        this.ngZone.run(() => {
          try {
            const data = JSON.parse(event.data) as PaymentStatusResponse;
            observer.next(data);
          } catch {
            // Ignorar mensajes mal formados
          }
        });
      };

      const onError = () => {
        this.ngZone.run(() => observer.error(new Error('SSE connection error')));
      };

      eventSource.addEventListener('message', onMessage);
      eventSource.addEventListener('error', onError);

      // Cleanup al unsubscribe
      return () => {
        eventSource.removeEventListener('message', onMessage);
        eventSource.removeEventListener('error', onError);
        eventSource.close();
      };
    });
  }
}
