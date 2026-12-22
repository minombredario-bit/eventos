import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';

import { Subject } from 'rxjs';
import { PaymentResult } from '../ui/usuario/payment-result/payment-result';
import { PaymentStatusService } from './payment-status.service';
import { PaymentStatus, PaymentStatusResponse } from '../domain/payment.models';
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

  it('uses the unpaid subscriptions endpoint and respects boolean pagination', () => {
    TestBed.inject(AdminPaymentService).getUnpaidSubscriptions(2).subscribe(page => {
      expect(page.hasPrevious).toBeTrue();
      expect(page.hasNext).toBeTrue();
      expect(page.totalPages).toBe(3);
      expect(page.items[0].monthlyAmountCents).toBe(1205);
    });
    const req = http.expectOne(r => r.url === '/api/admin/payments/subscriptions');
    expect(req.request.method).toBe('GET');
    expect(req.request.params.get('status')).toBe('unpaid');
    expect(req.request.params.get('page')).toBe('2');
    expect(req.request.params.get('itemsPerPage')).toBe('30');
    req.flush({
      'hydra:member': [{ id: 's1', monthlyAmountCents: 1205 }],
      'hydra:totalItems': 61,
      'hydra:view': { hasPrevious: true, hasNext: true },
    });
  });

  it('preserves cents and link pagination in payment history', () => {
    TestBed.inject(PaymentService).getMyPayments().subscribe(page => {
      expect(page.items[0].amountCents).toBe(1001);
      expect(page.hasNext).toBeTrue();
      expect(page.hasPrevious).toBeFalse();
    });
    http.expectOne(r => r.url === '/api/payments/my').flush({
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
