// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/payment.api.ts — usuario
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { map, Observable } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { parsePaginatedCollection } from '../../../core/utils/collection-utils';
import {
  PAYMENT_PAGE_SIZE, PaymentFilters,
  ActivityPaymentResponse,
  PaymentsPage,
  PaymentSummary,
  PaymentStatusResponse,
  Subscription,
  SubscriptionInitResponse,
} from '../domain/payment.models';

@Injectable({ providedIn: 'root' })
export class PaymentService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/payments`;

  getMySubscription(): Observable<Subscription> {
    return this.http.get<Subscription>(`${this.base}/subscription/my`);
  }

  initSubscription(): Observable<SubscriptionInitResponse> {
    return this.http.post<SubscriptionInitResponse>(`${this.base}/subscription/init`, {});
  }

  payActivity(inscripcionId: string): Observable<ActivityPaymentResponse> {
    return this.http.post<ActivityPaymentResponse>(
      `${this.base}/activity/${encodeURIComponent(inscripcionId)}`,
      {},
    );
  }

  getPaymentStatus(paymentId: string): Observable<PaymentStatusResponse> {
    return this.http.get<PaymentStatusResponse>(
      `${this.base}/${encodeURIComponent(paymentId)}/status`,
    );
  }

  getMyPayments(page = 1, itemsPerPage = PAYMENT_PAGE_SIZE, filters: PaymentFilters = {}): Observable<PaymentsPage> {
    let params = new HttpParams()
      .set('page', page)
      .set('itemsPerPage', itemsPerPage);
    if (filters.status) params = params.set('status', filters.status);
    if (filters.type) params = params.set('type', filters.type);
    if (filters.dateFrom) params = params.set('dateFrom', filters.dateFrom);
    if (filters.dateTo) params = params.set('dateTo', filters.dateTo);

    return this.http.get<unknown>(`${this.base}/my`, { params }).pipe(
      map(response => {
        const parsed = parsePaginatedCollection<PaymentSummary>(response);
        const obj = (response ?? {}) as Record<string, unknown>;
        const view = (obj['hydra:view'] ?? {}) as Record<string, unknown>;

        return {
          ...parsed,
          page,
          itemsPerPage,
          totalPages: Math.ceil(parsed.totalItems / itemsPerPage),
          hasNext: Boolean(view['hasNext'] ?? parsed.hasNext),
          hasPrevious: Boolean(view['hasPrevious'] ?? parsed.hasPrevious),
        };
      }),
    );
  }
}
