// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/refund.service.ts
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { PaymentDetail, RefundRequest } from '../domain/payment.models';

@Injectable({ providedIn: 'root' })
export class RefundService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/admin/payments`;

  /**
   * POST /api/admin/payments/{id}/refund
   * Solo ROLE_ADMIN puede ejecutar reembolsos.
   * El backend valida el rol independientemente de lo que haga el frontend.
   */
  refund(paymentId: string, request: RefundRequest): Observable<PaymentDetail> {
    return this.http.post<PaymentDetail>(
      `${this.base}/${encodeURIComponent(paymentId)}/refund`,
      request
    );
  }
}
