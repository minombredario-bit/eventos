// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/data/accounting.api.ts
//
// Endpoints del panel contable (ROLE_CONTABLE).
// Estos NO existen aún en PaymentApiController — hay que añadirlos.
// El fichero incluye el código Symfony sugerido para cada uno.
// ═══════════════════════════════════════════════════════════════════

import { inject, Injectable } from '@angular/core';
import { HttpClient, HttpHeaders, HttpParams } from '@angular/common/http';
import { map, Observable } from 'rxjs';
import { environment } from '../../../../environments/environment';
import { parsePaginatedCollection } from '../../../core/utils/collection-utils';
import {
  AccountingSummary,
  AdminPaymentFilters,
  PaymentDetail,
  PaymentSummary,
  PaymentsPage,
  RetryPaymentResponse,
} from '../domain/payment.models';

@Injectable({ providedIn: 'root' })
export class AccountingPaymentService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/admin/payments`;

  // ─── Listado paginado con filtros ────────────────────────────────────────────
  //
  // Symfony sugerido:
  //   #[Route('/api/admin/payments', methods: ['GET'])]
  //   #[IsGranted('ROLE_CONTABLE')]
  //   public function list(Request $request, PaymentRepository $repo): JsonResponse
  //   {
  //       $page         = max(1, (int) $request->query->get('page', 1));
  //       $itemsPerPage = min(100, max(1, (int) $request->query->get('itemsPerPage', 30)));
  //       $filters = [
  //           'status'       => $request->query->get('status'),
  //           'type'         => $request->query->get('type'),
  //           'method'       => $request->query->get('method'),
  //           'userId'       => $request->query->get('user'),
  //           'inscripcionId'=> $request->query->get('inscripcion'),
  //           'dateFrom'     => $request->query->get('dateFrom'),
  //           'dateTo'       => $request->query->get('dateTo'),
  //           'amountMin'    => $request->query->get('amountMin'),
  //           'amountMax'    => $request->query->get('amountMax'),
  //       ];
  //       [$items, $total] = $repo->findByFilters($filters, $page, $itemsPerPage);
  //       return $this->json([
  //           'hydra:member'     => $items,
  //           'hydra:totalItems' => $total,
  //           // ... hydra:view con next/previous
  //       ]);
  //   }

  getPayments(filters: AdminPaymentFilters = {}): Observable<PaymentsPage> {
    const page         = filters.page ?? 1;
    const itemsPerPage = filters.itemsPerPage ?? 30;

    let params = new HttpParams()
      .set('page', page)
      .set('itemsPerPage', itemsPerPage);

    if (filters.status)        params = params.set('status',        filters.status);
    if (filters.type)          params = params.set('type',          filters.type);
    if (filters.method)        params = params.set('method',        filters.method);
    if (filters.userId)        params = params.set('user',          filters.userId);
    if (filters.inscripcionId) params = params.set('inscripcion',   filters.inscripcionId);
    if (filters.subscriptionId) params = params.set('subscription', filters.subscriptionId);
    if (filters.dateFrom)      params = params.set('dateFrom',      filters.dateFrom);
    if (filters.dateTo)        params = params.set('dateTo',        filters.dateTo);
    if (filters.amountMin != null) params = params.set('amountMin', filters.amountMin);
    if (filters.amountMax != null) params = params.set('amountMax', filters.amountMax);

    return this.http.get<unknown>(this.base, { params }).pipe(
      map(r => {
        const base = parsePaginatedCollection<PaymentSummary>(r);
        return {
          ...base,
          page,
          itemsPerPage,
          totalPages: Math.ceil(base.totalItems / itemsPerPage),
        };
      })
    );
  }

  // ─── Detalle de un pago ──────────────────────────────────────────────────────
  //
  // Symfony sugerido:
  //   #[Route('/api/admin/payments/{id}', methods: ['GET'])]
  //   #[IsGranted('ROLE_CONTABLE')]
  //   public function detail(Payment $payment): JsonResponse
  //   {
  //       return $this->json([
  //       'id'               => (string) $payment->getId(),
  //       'status'           => $payment->getStatus()->value,
  //       'type'             => $payment->getType()->value,
  //       'method'           => $payment->getMethod()->value,
  //       'amountCents'      => $payment->getAmountCents(),
  //       'currency'         => $payment->getCurrency(),
  //       'redsysOrder'      => $payment->getRedsysOrder(),
  //       'attempts'         => $payment->getAttempts(),
  //       'lastErrorMessage' => $payment->getLastErrorMessage(),
  //       'authorizationCode'=> $payment->getAuthorizationCode(),
  //       'cardMaskDisplay'  => $payment->getCardMaskDisplay(),
  //       'cardExpiry'       => $payment->getCardExpiry(),
  //       'createdAt'        => $payment->getCreatedAt()->format(\DateTimeInterface::ATOM),
  //       'paidAt'           => $payment->getPaidAt()?->format(\DateTimeInterface::ATOM),
  //       'failedAt'         => $payment->getFailedAt()?->format(\DateTimeInterface::ATOM),
  //       'redsysResponse'   => $payment->getRedsysResponse(),  // auditoría
  //       'usuario'          => [...],
  //       'subscription'     => [...],
  //       'inscripcion'      => [...],
  //       ]);
  //   }

  getPayment(id: string): Observable<PaymentDetail> {
    return this.http.get<PaymentDetail>(`${this.base}/${encodeURIComponent(id)}`);
  }

  // ─── Reintentar cobro MIT de suscripción fallida ─────────────────────────────
  //
  // Symfony sugerido:
  //   #[Route('/api/admin/payments/{id}/retry', methods: ['POST'])]
  //   #[IsGranted('ROLE_CONTABLE')]
  //   public function retry(Payment $payment, PaymentProcessor $processor): JsonResponse
  //   {
  //       if (!$payment->getStatus()->equals(PaymentStatus::Failed)) {
  //           return $this->json(['error' => 'Solo se pueden reintentar pagos fallidos'], 400);
  //       }
  //       if ($payment->getType() === PaymentType::ActivityPayment) {
  //           return $this->json(['error' => 'Los pagos de actividad no se reintentan por admin'], 400);
  //       }
  //       $result = $processor->chargeWithToken($payment);
  //       return $this->json([
  //           'status'    => $payment->getStatus()->value,
  //           'paymentId' => (string) $payment->getId(),
  //           'message'   => $result['success'] ? 'Cobro exitoso' : 'Cobro fallido',
  //       ]);
  //   }

  retryPayment(paymentId: string): Observable<RetryPaymentResponse> {
    return this.http.post<RetryPaymentResponse>(
      `${this.base}/${encodeURIComponent(paymentId)}/retry`,
      {}
    );
  }

  // ─── Resumen económico ───────────────────────────────────────────────────────
  //
  // Symfony sugerido:
  //   #[Route('/api/admin/payments/summary', methods: ['GET'])]
  //   #[IsGranted('ROLE_CONTABLE')]
  //   public function summary(Request $request, PaymentRepository $repo): JsonResponse
  //   {
  //       $dateFrom = $request->query->get('dateFrom');
  //       $dateTo   = $request->query->get('dateTo');
  //       $data = $repo->getSummaryByPeriod($dateFrom, $dateTo);
  //       return $this->json($data);
  //   }

  getEconomicSummary(dateFrom: string, dateTo: string): Observable<AccountingSummary> {
    const params = new HttpParams()
      .set('dateFrom', dateFrom)
      .set('dateTo',   dateTo);

    return this.http.get<AccountingSummary>(`${this.base}/summary`, { params });
  }

  // ─── Exportar a Excel ────────────────────────────────────────────────────────
  //
  // Symfony sugerido:
  //   #[Route('/api/admin/payments/export', methods: ['GET'])]
  //   #[IsGranted('ROLE_CONTABLE')]
  //   public function export(Request $request, PaymentRepository $repo): Response
  //   {
  //       $filters = [...];
  //       $payments = $repo->findByFiltersAll($filters);
  //       // Usar PhpSpreadsheet o similar para generar el xlsx
  //       $spreadsheet = $this->buildSpreadsheet($payments);
  //       $writer = new Xlsx($spreadsheet);
  //       $response = new StreamedResponse(fn() => $writer->save('php://output'));
  //       $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  //       $response->headers->set('Content-Disposition', 'attachment; filename="pagos.xlsx"');
  //       return $response;
  //   }

  exportToExcel(filters: Omit<AdminPaymentFilters, 'page' | 'itemsPerPage'>): Observable<Blob> {
    let params = new HttpParams();

    if (filters.status)   params = params.set('status',   filters.status);
    if (filters.type)     params = params.set('type',     filters.type);
    if (filters.dateFrom) params = params.set('dateFrom', filters.dateFrom);
    if (filters.dateTo)   params = params.set('dateTo',   filters.dateTo);
    if (filters.userId)   params = params.set('user',     filters.userId);

    return this.http.get(`${this.base}/export`, {
      params,
      responseType: 'blob',
      headers: new HttpHeaders({
        Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      }),
    });
  }
}
