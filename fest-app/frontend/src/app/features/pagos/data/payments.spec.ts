import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';

import { Subject } from 'rxjs';
import { PaymentResult } from '../ui/usuario/payment-result/payment-result';
import { PaymentStatusService } from './payment-status.service';
import { PaymentStatus, PaymentStatusResponse, PaymentType } from '../domain/payment.models';
import { AdminPaymentService } from './admin-payment.service';
import { PaymentService } from './payment.api';
import { CheckoutActividad } from '../ui/usuario/checkout-actividad/checkout-actividad';
import { MiCuota } from '../ui/usuario/mi-cuota/mi-cuota';

describe('Payments API', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]),
        { provide: ActivatedRoute, useValue: { snapshot: {
          paramMap: convertToParamMap({ inscripcionId: 'registration-1' }),
          queryParamMap: convertToParamMap({}),
        } } },
      ],
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('combines type and both dates with the personal refund filter', () => {
    const filters = {
      type: PaymentType.ActivityPayment, status: 'refunded_partial' as const,
      dateFrom: '2026-12-01', dateTo: '2026-12-23',
    };
    TestBed.inject(PaymentService).getMyPayments(1, 10, filters).subscribe();
    const req = http.expectOne(r => r.url === '/api/payments/my');
    for (const [key, value] of Object.entries(filters)) {
      expect(req.request.params.get(key)).toBe(value);
    }
    expect(req.request.params.has('user')).toBeFalse();
    req.flush({ 'hydra:member': [], 'hydra:totalItems': 0 });
  });

  for (const status of ['refunded_full', 'refunded_partial'] as const) {
    it(`keeps ${status} when paging through personal payments`, () => {
      TestBed.inject(PaymentService).getMyPayments(2, 10, { status }).subscribe();
      const req = http.expectOne(r => r.url === '/api/payments/my');
      expect(req.request.params.get('status')).toBe(status);
      expect(req.request.params.get('page')).toBe('2');
      req.flush({ 'hydra:member': [], 'hydra:totalItems': 0 });
    });

    it(`filters both the payment list and export by ${status}`, () => {
      const service = TestBed.inject(AdminPaymentService);
      service.getPayments({ status }).subscribe();
      service.exportToExcel({ status }).subscribe();
      const list = http.expectOne(r => r.url === '/api/admin/payments');
      const excel = http.expectOne(r => r.url === '/api/admin/payments/export');
      expect(list.request.params.get('status')).toBe(status);
      expect(excel.request.params.get('status')).toBe(status);
      list.flush({ 'hydra:member': [], 'hydra:totalItems': 0 });
      excel.flush(new Blob());
    });
  }

  it('uses the same member search for the paginated list and Excel export', () => {
    const service = TestBed.inject(AdminPaymentService);
    const search = 'ana+demo@example.org';
    service.getPayments({ search, page: 2 }).subscribe(page => {
      expect(page.itemsPerPage).toBe(10);
      expect(page.totalPages).toBe(3);
      expect(page.hasPrevious).toBeTrue();
      expect(page.hasNext).toBeTrue();
    });
    service.exportToExcel({ search }).subscribe();
    const list = http.expectOne(r => r.url === '/api/admin/payments');
    const excel = http.expectOne(r => r.url === '/api/admin/payments/export');
    for (const { request } of [list, excel]) {
      expect(request.params.get('search')).toBe(search);
      expect(request.params.has('user')).toBeFalse();
    }
    expect(list.request.params.get('page')).toBe('2');
    expect(list.request.params.get('itemsPerPage')).toBe('10');
    expect(excel.request.params.has('itemsPerPage')).toBeFalse();
    list.flush({
      'hydra:member': [], 'hydra:totalItems': 21,
      'hydra:view': { hasPrevious: true, hasNext: true },
    });
    excel.flush(new Blob());
  });

  it('uses the unpaid subscriptions endpoint and respects boolean pagination', () => {
    TestBed.inject(AdminPaymentService).getUnpaidSubscriptions(2, '  Ana  ').subscribe(page => {
      expect(page.hasPrevious).toBeTrue();
      expect(page.hasNext).toBeTrue();
      expect(page.itemsPerPage).toBe(10);
      expect(page.totalPages).toBe(4);
      expect(page.items[0].userName).toBe('Ana Pérez');
      expect(page.items[0].monthlyAmountCents).toBe(1205);
    });
    const req = http.expectOne(r => r.url === '/api/admin/payments/subscriptions');
    expect(req.request.method).toBe('GET');
    expect(req.request.params.get('search')).toBe('Ana');
    expect(req.request.params.get('status')).toBe('unpaid');
    expect(req.request.params.get('page')).toBe('2');
    expect(req.request.params.get('itemsPerPage')).toBe('10');
    req.flush({
      'hydra:member': [{ id: 's1', userName: 'Ana Pérez', monthlyAmountCents: 1205 }],
      'hydra:totalItems': 35,
      'hydra:view': { hasPrevious: true, hasNext: true },
    });
  });

  it('preserves cents and link pagination in payment history', () => {
    TestBed.inject(PaymentService).getMyPayments().subscribe(page => {
      expect(page.itemsPerPage).toBe(10);
      expect(page.totalPages).toBe(3);
      expect(page.items[0].amountCents).toBe(1001);
      expect(page.hasNext).toBeTrue();
      expect(page.hasPrevious).toBeFalse();
    });
    const req = http.expectOne(r => r.url === '/api/payments/my');
    expect(req.request.params.get('itemsPerPage')).toBe('10');
    req.flush({
      member: [{ id: 'p1', amountCents: 1001 }], totalItems: 21, view: { next: '?page=2' },
    });
  });

  for (const result of ['ok', 'ko']) {
    it('ignores result=' + result + ' until the API confirms the payment', () => {
      Object.assign(TestBed.inject(ActivatedRoute).snapshot, { queryParamMap: convertToParamMap({ result, paymentId: 'p1' }) });
      const statuses = new Subject<PaymentStatusResponse>();
      spyOn(TestBed.inject(PaymentStatusService), 'pollUntilTerminal').and.returnValue(statuses);
      const fixture = TestBed.createComponent(PaymentResult);
      fixture.detectChanges();
      const page = fixture.componentInstance;
      expect(page.alertData().type).toBe('pending');
      statuses.next({ status: PaymentStatus.Pending } as PaymentStatusResponse);
      expect(page.alertData().type).toBe('pending');
      statuses.next({ status: PaymentStatus.Paid } as PaymentStatusResponse);
      statuses.complete();
      expect(page.alertData().type).toBe('success');
      expect(page.timedOut()).toBeFalse();
    });
  }

  for (const status of [404, 503]) {
    it('offers activation only for a missing subscription, response ' + status, () => {
      const fixture = TestBed.createComponent(MiCuota);
      fixture.detectChanges();
      http.expectOne('/api/payments/subscription/my').flush(null, { status, statusText: 'Test' });
      fixture.detectChanges();
      expect(fixture.nativeElement.textContent.includes('Activar mi cuota')).toBe(status === 404);
      expect(!!fixture.nativeElement.querySelector('[role=alert]')).toBe(status !== 404);
    });
  }

  it('sends one activity payment and polls a 202 without announcing success', () => {
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    const fixture = TestBed.createComponent(CheckoutActividad);
    fixture.detectChanges();
    http.expectOne('/api/payments/subscription/my').flush({ hasValidToken: true });
    const checkout = fixture.componentInstance;
    checkout.pay();
    checkout.pay();
    const req = http.expectOne('/api/payments/activity/registration-1');
    expect(req.request.method).toBe('POST');
    req.flush({ status: 'pending', paymentId: 'p1' }, { status: 202, statusText: 'Accepted' });
    expect(checkout.successMessage()).toBeNull();
    expect(navigate).toHaveBeenCalledOnceWith(['/eventos/pago-resultado'], {
      queryParams: { paymentId: 'p1' },
    });
  });
});
