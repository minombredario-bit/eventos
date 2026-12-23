// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/admin-payment.service.ts
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable } from '@angular/core';
import { HttpClient, HttpHeaders, HttpParams } from '@angular/common/http';
import { map, Observable } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { parsePaginatedCollection } from '../../../core/utils/collection-utils';
import {
  PAYMENT_PAGE_SIZE,
  AccountingSummary,
  AdminPaymentFilters,
  CancelSubscriptionRequest,
  CancelSubscriptionResponse,
  PaymentDetail,
  PaymentMethod,
  PaymentStatus,
  PaymentSummary,
  PaymentsPage,
  PaymentType,
  RetryPaymentResponse,
  Subscription,
  SubscriptionsPage,
} from '../domain/payment.models';

@Injectable({ providedIn: 'root' })
export class AdminPaymentService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/admin/payments`;

  // ─── Pagos ────────────────────────────────────────────────────────────────

  getPayments(filters: AdminPaymentFilters = {}): Observable<PaymentsPage> {
    const page         = filters.page ?? 1;
    const itemsPerPage = filters.itemsPerPage ?? PAYMENT_PAGE_SIZE;

    let params = new HttpParams()
      .set('page', page)
      .set('itemsPerPage', itemsPerPage);

    if (filters.status)        params = params.set('status',       filters.status);
    if (filters.type)          params = params.set('type',         filters.type);
    if (filters.method)        params = params.set('method',       filters.method);
    if (filters.search) params = params.set('search', filters.search);
    if (filters.userId)        params = params.set('user',         filters.userId);
    if (filters.inscripcionId) params = params.set('inscripcion',  filters.inscripcionId);
    if (filters.subscriptionId) params = params.set('subscription', filters.subscriptionId);
    if (filters.dateFrom)      params = params.set('dateFrom',     filters.dateFrom);
    if (filters.dateTo)        params = params.set('dateTo',       filters.dateTo);
    if (filters.amountMin != null) params = params.set('amountMin', filters.amountMin);
    if (filters.amountMax != null) params = params.set('amountMax', filters.amountMax);

    return this.http.get<unknown>(this.base, { params }).pipe(
      map(r => {
        const base = parsePaginatedCollection<PaymentSummary>(r);
        const obj  = (r ?? {}) as Record<string, unknown>;
        const view = (obj['hydra:view'] ?? {}) as Record<string, unknown>;
        return {
          ...base,
          page,
          itemsPerPage,
          totalPages:  Math.ceil(base.totalItems / itemsPerPage),
          hasNext:     Boolean(view['hasNext']     ?? base.hasNext),
          hasPrevious: Boolean(view['hasPrevious'] ?? base.hasPrevious),
        };
      })
    );
  }

  getPayment(id: string): Observable<PaymentDetail> {
    return this.http.get<PaymentDetail>(`${this.base}/${encodeURIComponent(id)}`);
  }

  retryPayment(paymentId: string): Observable<RetryPaymentResponse> {
    return this.http.post<RetryPaymentResponse>(
      `${this.base}/${encodeURIComponent(paymentId)}/retry`, {}
    );
  }

  getEconomicSummary(dateFrom: string, dateTo: string): Observable<AccountingSummary> {
    const params = new HttpParams().set('dateFrom', dateFrom).set('dateTo', dateTo);
    return this.http.get<AccountingSummary>(`${this.base}/summary`, { params });
  }

  exportToExcel(filters: Omit<AdminPaymentFilters, 'page' | 'itemsPerPage'>): Observable<Blob> {
    let params = new HttpParams();
    if (filters.status)   params = params.set('status',   filters.status);
    if (filters.type)     params = params.set('type',     filters.type);
    if (filters.dateFrom) params = params.set('dateFrom', filters.dateFrom);
    if (filters.dateTo)   params = params.set('dateTo',   filters.dateTo);
    if (filters.search) params = params.set('search', filters.search);
    if (filters.userId)   params = params.set('user',     filters.userId);

    if (filters.subscriptionId) params = params.set('subscription', filters.subscriptionId);
    return this.http.get(`${this.base}/export`, {
      params,
      responseType: 'blob',
      headers: new HttpHeaders({
        Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      }),
    });
  }

  // ─── Suscripciones ────────────────────────────────────────────────────────

  getUnpaidSubscriptions(page = 1, search = ''): Observable<SubscriptionsPage> {
    const itemsPerPage = PAYMENT_PAGE_SIZE;
    let params = new HttpParams()
      .set('status', 'unpaid')
      .set('page', page)
      .set('itemsPerPage', itemsPerPage);

    if (search.trim()) params = params.set('search', search.trim());
    return this.http.get<unknown>(`${this.base}/subscriptions`, { params }).pipe(
      map(r => {
        const base = parsePaginatedCollection<Subscription>(r);
        return {
          ...base,
          page,
          itemsPerPage,
          totalPages: Math.ceil(base.totalItems / itemsPerPage),
        };
      })
    );
  }

  cancelSubscription(
    subscriptionId: string,
    request:        CancelSubscriptionRequest,
  ): Observable<CancelSubscriptionResponse> {
    return this.http.post<CancelSubscriptionResponse>(
      `${environment.apiUrl}/admin/payments/subscription/${encodeURIComponent(subscriptionId)}/cancel`,
      request
    );
  }
}
